<?php
// Under-priced Goods In lines -> their order price (builder G1, 8 Dec 2026; DESIGN.md; docs/decisions.md RCF1-RCF6): the shared helpers of
// fix_grn_prices.php and undo_grn_prices.php (a one-off kit run from a folder outside the release, like CW-1191's). Loaded AFTER CW's own
// vendor/autoload.php ($GRNFIX_ROOT, default /opt/cw-prod).
//
//  - GrnFix::parse()     the lead's list read STRICTLY ("GRN number<TAB>CW code<TAB>posted unit cost<TAB>order unit cost", GBP per CW unit, at
//                        most 6 decimals as CW stores them); the whole file is refused when one line is not understood; a refusal names the
//                        line and the column, never the cell.
//  - GrnFixLog           a tool's own log ON THE BOX, one line at a time, flushed (the run id, the schema, the list's sha256).
//  - GrnFix::forecast()  what bin/recost_sales.php --items --source --from --to would give each sale line NOW, with CW's own rules
//                        (CW-1191's Cw1191::forecast without its start-price check): read only, in batches of orders, streamed line by line.
declare(strict_types=1);

use CW\Db;
use CW\Items\ItemOwners;
use CW\Profit\ItemCosts;
use CW\Profit\ProfitMath;
use CW\Profit\ProfitSettings;
use CW\Profit\RecostSales;

final class GrnFix
{
    public const ACTION = 'receipt_cost.fixed';
    public const UNDO_ACTION = 'receipt_cost.fix_undone';
    /** Caller::system() job name of both writers (audit_log.actor and receipt_cost_fix.actor = system:grn_price_fix). */
    public const JOB_NAME = 'grn_price_fix';
    public const MAX_LINES = 2000;
    public const MAX_BYTES = 1_000_000;
    /** A penny in GBP x 1,000,000 (the slip check: posted unit cost x units per pack = the order's unit cost, within a penny). */
    public const PENNY_E6 = 10_000;
    /** Orders read per statement (the forecast). */
    public const BATCH = 300;

    /**
     * GBP as CW stores a unit cost (DECIMAL(14,6)) => GBP x 1,000,000. Exactly: "0", "2.75", "0.550000", "13.750000"; never a sign, an
     * exponent, a space, a leading zero ("02.75"), a bare point (".5", "5."), more than 6 decimals or 100,000,000 and more. Null when not one.
     */
    public static function e6(string $s): ?int
    {
        if (preg_match('/^(0|[1-9][0-9]{0,7})(?:\.([0-9]{1,6}))?$/D', $s, $m) !== 1) {
            return null;
        }
        return (int) $m[1] * 1_000_000 + (int) str_pad($m[2] ?? '', 6, '0');
    }

    /** GBP x 1,000,000 as "2.750000" (the shape the database returns). */
    public static function gbp6(int $e6): string
    {
        return intdiv($e6, 1_000_000) . '.' . str_pad((string) ($e6 % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    /** GBP x 10,000 as "2.7500"; null as "-" (no price). */
    public static function gbp(?int $e4): string
    {
        if ($e4 === null) {
            return '-';
        }
        return ($e4 < 0 ? '-' : '') . intdiv(abs($e4), 10000) . '.' . str_pad((string) (abs($e4) % 10000), 4, '0', STR_PAD_LEFT);
    }

    /** A DECIMAL value read from the database (or null) => GBP x 1,000,000 (null when it is not one). */
    public static function dbE6(mixed $v): ?int
    {
        return $v === null ? null : self::e6((string) $v);
    }

    /** A run id the lead gives every tool run: letters, digits, _ . -; 8 to 100 characters. */
    public static function runId(mixed $v, string $name = 'run-id'): string
    {
        if (!is_string($v) || preg_match('/^[A-Za-z0-9_.-]{8,100}$/D', $v) !== 1) {
            throw new \InvalidArgumentException("give --{$name}=<8 to 100 letters, digits, _ . ->");
        }
        return $v;
    }

    /** --reason: 3 to 300 plain characters. */
    public static function reason(mixed $v): string
    {
        if (!is_string($v) || preg_match('/^[\x20-\x7E]{3,300}$/D', $v) !== 1) {
            throw new \InvalidArgumentException('give --reason=<3 to 300 plain characters>');
        }
        return $v;
    }

    /**
     * The list read whole. Every line: exactly four columns split by one TAB: a receipt number (GRN- and 6 to 9 digits), a CW code (CW- and 6
     * to 9 digits), the unit cost the line was posted with and the order's unit cost (e6() shapes), the second above the first (this corrects
     * under-priced lines only), each receipt and code once. Line ends are LF; a CR anywhere, a byte order mark, a blank line (but one final
     * LF), more than MAX_LINES lines: refused. Nothing is trimmed; no header line.
     *
     * @return array{lines: list<array{line: int, grn: string, code: string, old: int, new: int}>, bad: list<string>}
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
            array_pop($rows); // the one LF that ends the last line
        }
        if (count($rows) > self::MAX_LINES) {
            return ['lines' => [], 'bad' => ['the file has more than ' . self::MAX_LINES . ' lines']];
        }
        $lines = [];
        $seen = [];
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
            if (count($f) !== 4) {
                $bad[] = "line {$n}: has " . count($f) . ' columns, not 4';
                continue;
            }
            $ok = true;
            if (preg_match('/^GRN-[0-9]{6,9}$/D', $f[0]) !== 1) {
                $bad[] = "line {$n} column 1: not a receipt number (GRN-000123)";
                $ok = false;
            }
            if (preg_match('/^CW-[0-9]{6,9}$/D', $f[1]) !== 1) {
                $bad[] = "line {$n} column 2: not a CW code";
                $ok = false;
            }
            $old = self::e6($f[2]);
            if ($old === null) {
                $bad[] = "line {$n} column 3: not a unit cost (GBP, at most 6 decimals, no sign)";
                $ok = false;
            }
            $new = self::e6($f[3]);
            if ($new === null) {
                $bad[] = "line {$n} column 4: not a unit cost (GBP, at most 6 decimals, no sign)";
                $ok = false;
            }
            if (!$ok) {
                continue;
            }
            if ($new <= $old) {
                $bad[] = "line {$n}: the order's unit cost is not above the posted one (this tool corrects under-priced lines only)";
                continue;
            }
            $key = $f[0] . "\t" . $f[1];
            if (isset($seen[$key])) {
                $bad[] = "line {$n}: its receipt and CW code are on line {$seen[$key]} too";
                continue;
            }
            $seen[$key] = $n;
            $lines[] = ['line' => $n, 'grn' => $f[0], 'code' => $f[1], 'old' => (int) $old, 'new' => (int) $new];
        }
        if ($bad === [] && $lines === []) {
            $bad[] = 'the file has no line';
        }
        return ['lines' => $lines, 'bad' => $bad];
    }

    /** A UK day option (YYYY-MM-DD, a real date). */
    public static function day(mixed $v, string $name): string
    {
        if (!is_string($v) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $v, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new \InvalidArgumentException("give --{$name}=YYYY-MM-DD");
        }
        return $v;
    }

    /**
     * The sources a --source argument names (RecostSales::sources: "all" = none, estimate, cw_cost; erp_at_sale only when named), each
     * checked; refused when one is unknown or none is given.
     *
     * @return list<string>
     */
    public static function sources(string $arg): array
    {
        $s = RecostSales::sources($arg);
        if ($s === [] || in_array('', $s, true)) {
            throw new \InvalidArgumentException('give --source=<none,estimate,cw_cost,erp_at_sale | all>');
        }
        foreach ($s as $x) {
            if (!in_array($x, RecostSales::SOURCES, true)) {
                throw new \InvalidArgumentException('unknown cost source in --source');
            }
        }
        return $s;
    }

    /** The profit settings the re-cost reads, as the tools print them. */
    public static function settingsLine(Db $db): string
    {
        $s = new ProfitSettings($db);
        return sprintf('settings: profit.cost_start %s (from %s UTC)', $s->costStartDay(), $s->costStartAt());
    }

    /**
     * Round 2 (the final review of 6739287c, H1): each output file a NEW file in a folder that can be written, and no two of the run's files
     * (the list, the log, the forecast and its .part) on one path (the forecast's rename would replace the log). Refused before anything.
     *
     * @param array<string, ?string> $outputs option name => path (null: not given)
     */
    public static function distinctFiles(string $list, array $outputs): void
    {
        $norm = static function (string $p): string {
            $dir = realpath(dirname($p));
            return ($dir === false ? dirname($p) : $dir) . '/' . basename($p);
        };
        $seen = [$norm($list) => '--file'];
        foreach ($outputs as $name => $p) {
            if ($p === null) {
                continue;
            }
            if ($p === '' || file_exists($p) || file_exists($p . '.part') || !is_dir(dirname($p)) || !is_writable(dirname($p))) {
                throw new \InvalidArgumentException("--{$name} must be a new file in a folder that can be written");
            }
            foreach ([$norm($p), $norm($p . '.part')] as $k) {
                if (isset($seen[$k])) {
                    throw new \InvalidArgumentException("--{$name} and {$seen[$k]} name the same file: give each its own");
                }
                $seen[$k] = "--{$name}";
            }
        }
    }

    /** The run's header line (the log binds to it). */
    public static function header(string $runId, string $schema, string $sha, int $lines, string $mode, string $extra = ''): string
    {
        return "RUN {$runId} schema={$schema} list_sha256={$sha} lines={$lines} mode={$mode}" . ($extra === '' ? '' : " {$extra}");
    }

    /**
     * The (channel, order) pairs with a line of these items on these days, of these sources, not removed: RecostSales::run()'s choice.
     *
     * @param list<int> $skuIds
     * @param list<string> $sources
     * @return list<array{0: int, 1: string}>
     */
    private static function orders(Db $db, array $skuIds, string $from, string $to, array $sources): array
    {
        $in = implode(', ', array_fill(0, count($sources), '?'));
        $orders = [];
        foreach (array_chunk($skuIds, 500) as $chunk) {
            $items = implode(', ', array_fill(0, count($chunk), '?'));
            foreach ($db->all("SELECT DISTINCT channel_id, order_ref FROM sale_line WHERE day BETWEEN ? AND ? AND cost_source IN ({$in}) AND removed_at IS NULL "
                . "AND sku_id IN ({$items})", [$from, $to, ...$sources, ...$chunk]) as $o) {
                $orders[(int) $o['channel_id'] . "\t" . strtolower((string) $o['order_ref'])] = [(int) $o['channel_id'], (string) $o['order_ref']];
            }
        }
        ksort($orders, SORT_STRING);
        return array_values($orders);
    }

    /**
     * What bin/recost_sales.php --items=<these items> --source=<these> --from --to would write on each line NOW (read only, no lock):
     * RecostSales::run()'s choice of orders, RecostSales::plan()'s lines and costs (the order paid and on one of the days; the item's price
     * at the paid time, ItemCosts::at; a line the cost job has not reached is left, `pending`; a line re-costed to that very cost before is
     * left), OrderSnapshots::apply()'s scoped re-cost (ProfitMath::lineCost of the stored units, its owner from the periods at the paid time).
     * Each line is given to $emit as it is worked out (nothing kept). The copy of CW-1191's Cw1191::forecast, without its start-price check.
     * Round 2 (the final review of 6739287c, M3): an order the re-cost would leave (`deferred`: a newer snapshot of it waits in the queue for the
     * money job, or it has no snapshot to work from: OrderSnapshots::recompute) is counted apart, its lines emitted with deferred = true and
     * never in `lines` or the costs: run the re-cost again after the money job.
     *
     * @param list<int> $skuIds
     * @param list<string> $sources
     * @param callable(array<string, mixed>): void $emit
     * @return array{orders: int, moves: array<string, int>, pending: int, lines: int, cost_before: int, cost_after: int, deferred: int,
     *         deferred_lines: int, ms: int}
     */
    public static function forecast(Db $db, array $skuIds, string $from, string $to, array $sources, callable $emit): array
    {
        $t = hrtime(true);
        $skuIds = array_values(array_unique(array_map('intval', $skuIds)));
        sort($skuIds);
        $costs = new ItemCosts($db, new ProfitSettings($db));
        $owners = ItemOwners::periods($db, $skuIds);
        $skuIn = implode(', ', array_fill(0, count($skuIds), '?'));
        $out = ['orders' => 0, 'moves' => [], 'pending' => 0, 'lines' => 0, 'cost_before' => 0, 'cost_after' => 0, 'deferred' => 0, 'deferred_lines' => 0, 'ms' => 0];
        $in = implode(', ', array_fill(0, count($sources), '?'));
        foreach (array_chunk(self::orders($db, $skuIds, $from, $to, $sources), self::BATCH) as $batch) {
            $pairs = implode(', ', array_fill(0, count($batch), '(?, ?)'));
            $params = [];
            foreach ($batch as [$ch, $ref]) {
                array_push($params, $ch, $ref);
            }
            $os = [];
            foreach ($db->all("SELECT channel_id, order_ref, paid_at, day FROM sale_order WHERE (channel_id, order_ref) IN ({$pairs})", $params) as $o) {
                $os[(int) $o['channel_id'] . "\t" . strtolower((string) $o['order_ref'])] = ['ch' => (int) $o['channel_id'], 'ref' => (string) $o['order_ref'],
                    'paid' => $o['paid_at'] === null ? null : (string) $o['paid_at'], 'day' => $o['day'] === null ? null : (string) $o['day'], 'lines' => [],
                    'snapshot' => false, 'queued' => false];
            }
            foreach ($db->all("SELECT channel_id, order_ref FROM order_snapshot WHERE (channel_id, order_ref) IN ({$pairs})", $params) as $o) {
                $k = (int) $o['channel_id'] . "\t" . strtolower((string) $o['order_ref']);
                if (isset($os[$k])) {
                    $os[$k]['snapshot'] = true;
                }
            }
            foreach ($db->all("SELECT channel_id, order_ref FROM order_snapshot_queue WHERE failed = 0 AND (channel_id, order_ref) IN ({$pairs})", $params) as $o) {
                $k = (int) $o['channel_id'] . "\t" . strtolower((string) $o['order_ref']);
                if (isset($os[$k])) {
                    $os[$k]['queued'] = true;
                }
            }
            foreach ($db->all('SELECT channel_id, order_ref, line_id, sku_id, units, cancelled, restocked, unit_cost_e4, cost_source, costed_by, cost FROM sale_line '
                . "WHERE (channel_id, order_ref) IN ({$pairs}) AND removed_at IS NULL AND cost_source IN ({$in}) AND sku_id IN ({$skuIn}) "
                . 'ORDER BY channel_id, order_ref, line_id', [...$params, ...$sources, ...$skuIds]) as $l) {
                $k = (int) $l['channel_id'] . "\t" . strtolower((string) $l['order_ref']);
                if (isset($os[$k])) {
                    $os[$k]['lines'][] = $l;
                }
            }
            foreach ($os as $o) {
                if ($o['paid'] === null || $o['day'] === null || $o['day'] < $from || $o['day'] > $to || $o['lines'] === []) {
                    continue;
                }
                $paid = $o['paid'];
                $at = $costs->at(array_values(array_unique(array_map(static fn (array $l): int => (int) $l['sku_id'], $o['lines']))), $paid);
                $moved = false;
                $deferred = $o['queued'] || !$o['snapshot'];
                $out['deferred'] += $deferred ? 1 : 0;
                foreach ($o['lines'] as $l) {
                    $sku = (int) $l['sku_id'];
                    $c = $at[$sku] ?? ['e4' => null, 'source' => 'none'];
                    $oldE4 = $l['unit_cost_e4'] === null ? null : (int) $l['unit_cost_e4'];
                    $row = ['ch' => $o['ch'], 'ref' => $o['ref'], 'line' => (string) $l['line_id'], 'sku' => $sku, 'day' => $o['day'], 'paid' => $paid,
                        'units' => (int) $l['units'], 'old_e4' => $oldE4, 'old_source' => (string) $l['cost_source'], 'old_cost' => (int) $l['cost']];
                    if ($c['source'] === ItemCosts::PENDING) {
                        $out['pending']++;
                        $emit($row + ['pending' => true]);
                        continue;
                    }
                    $source = $c['e4'] === null ? 'none' : (string) $c['source'];
                    if ($l['costed_by'] === 'recost' && (string) $l['cost_source'] === $source && $oldE4 === $c['e4']) {
                        continue; // re-costed to this very cost before: recost_sales leaves it (RecostSales::plan)
                    }
                    $e4 = $source === 'none' ? null : $c['e4'];
                    $cost = ProfitMath::lineCost((int) $l['cancelled'] === 0, (int) $l['units'], $e4, (int) $l['restocked'] === 1);
                    $owner = ItemOwners::ownerAt($owners, $sku, $paid) === $o['ch'] ? $o['ch'] : null;
                    if ($deferred) {
                        // the re-cost leaves the whole order for now (a newer snapshot waits, or none to work from): apart, never counted as done
                        $out['deferred_lines']++;
                        $emit($row + ['pending' => false, 'deferred' => true, 'queued' => $o['queued'], 'new_e4' => $e4, 'new_source' => $source, 'new_cost' => $cost]);
                        continue;
                    }
                    $emit($row + ['pending' => false, 'deferred' => false, 'new_e4' => $e4, 'new_source' => $source, 'new_cost' => $cost, 'new_owner' => $owner]);
                    $out['lines']++;
                    $out['cost_before'] += (int) $l['cost'];
                    $out['cost_after'] += $cost;
                    $k = $row['old_source'] . ' > ' . $source;
                    $out['moves'][$k] = ($out['moves'][$k] ?? 0) + 1;
                    $moved = true;
                }
                $out['orders'] += $moved ? 1 : 0;
            }
        }
        ksort($out['moves']);
        $out['ms'] = intdiv(hrtime(true) - $t, 1_000_000);
        return $out;
    }
}

/**
 * A tool's own log on the box: a NEW file (0600), one line at a time, flushed. Round 2 (H1): a line that cannot be written whole THROWS
 * (before the commit the run is rolled back; after it the tool says so and exits 5). $failOn (tests only, a cw_test_ schema): the first line
 * holding it fails.
 */
final class GrnFixLog
{
    /** @var resource|null */
    private $fh = null;

    public function __construct(?string $path, private ?string $failOn = null)
    {
        if ($path === null) {
            return;
        }
        if ($path === '' || file_exists($path) || !is_dir(dirname($path)) || !is_writable(dirname($path))) {
            throw new \InvalidArgumentException('--log must be a new file in a folder that can be written');
        }
        $fh = @fopen($path, 'x');
        if ($fh === false) {
            throw new \InvalidArgumentException('--log cannot be made');
        }
        @chmod($path, 0600);
        $this->fh = $fh;
    }

    public function line(string $s): void
    {
        if ($this->fh === null) {
            return;
        }
        $row = gmdate('Y-m-d\TH:i:s\Z') . ' ' . $s . "\n";
        if ($this->failOn !== null && $this->failOn !== '' && str_contains($s, $this->failOn)) {
            $this->failOn = null;
            throw new \RuntimeException('the log could not be written [test]');
        }
        if (@fwrite($this->fh, $row) !== strlen($row) || !@fflush($this->fh)) {
            throw new \RuntimeException('the log could not be written');
        }
    }

    /** The test hook's value from the environment, only on a test schema. */
    public static function testFailOn(string $schema): ?string
    {
        $v = getenv('GRNFIX_TEST_LOG_FAIL');
        return str_starts_with($schema, 'cw_test_') && is_string($v) && $v !== '' ? $v : null;
    }
}

/** The forecast streamed to its file: JSON lines (a head, one line per sale line, an end), written as "<path>.part", made whole by finish(). */
final class GrnFixForecastFile
{
    /** @var resource */
    private $fh;
    private string $part;

    public function __construct(private readonly string $path)
    {
        $this->part = $path . '.part';
        $fh = @fopen($this->part, 'x');
        if ($fh === false) {
            throw new \RuntimeException('the forecast file cannot be made');
        }
        @chmod($this->part, 0600);
        $this->fh = $fh;
    }

    /** @param array<string, mixed> $row */
    public function put(string $kind, array $row): void
    {
        $json = json_encode([$kind => $row], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
        if (@fwrite($this->fh, $json) !== strlen($json)) {
            throw new \RuntimeException('the forecast file could not be written (nothing committed)');
        }
    }

    /** The end line, then the file made whole (renamed): inside the tool's transaction, before its commit. @param array<string, mixed> $end */
    public function finish(array $end): void
    {
        $this->put('end', $end);
        if (!@fflush($this->fh) || !@fclose($this->fh) || !@rename($this->part, $this->path)) {
            throw new \RuntimeException('the forecast file could not be made whole (nothing committed)');
        }
    }

    /** A run that did not get to its commit leaves no forecast behind. */
    public function discard(): void
    {
        if (is_resource($this->fh)) {
            @fclose($this->fh);
        }
        @unlink($this->part);
        @unlink($this->path);
    }
}
