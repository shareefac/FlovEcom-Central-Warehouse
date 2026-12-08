<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Clock;
use CW\Profit\CostEngine;
use CW\Profit\ProfitDays;
use CW\Profit\OrderSnapshots;
use CW\Reports\ReportRefresh;
use CW\Tests\Integration\Arrivals\ArrivalsTestCase;
use CW\Tests\Support\TestDb;

/**
 * RCF1-RCF6 (builder G1, 8 Dec 2026; tools/grn_price_fix/DESIGN.md): under-priced Goods In lines get their order line's price for the
 * buying prices (the owner: "The order prices"), through CW's own cost engine, run as the lead runs the tools (their own php process,
 * --db --admin, GRNFIX_ROOT = this tree), on made-up items ordered alike (3 packs of 5 at £13.75: 15 at £2.75 an item):
 *  - X keyed with the slip (a pack of 5 at "£2.75 a pack": 55p an item), its twin Y keyed right (a pack of 5 at £13.75): sales before and
 *    after, a later delivery of both at £3.00; the fix makes X's whole price history, its price now and (after bin/recost_sales.php) its
 *    sales exactly Y's; the dry run writes nothing; the forecast is what the re-cost writes; a later rebuild of X keeps the fix (the reason
 *    the correction is a row the engine reads); a reversal of both receipts afterwards keeps them twins;
 *  - every refusal (stale, unknown, not the order's price, not the slip, a receipt with a supplier invoice, every strict-parse problem)
 *    refuses the WHOLE list and writes nothing; busy: exit 4, nothing written;
 *  - the undo puts the posted price back (the history before the fix, every later event kept) and refuses a second undo.
 */
final class GrnPriceFixTest extends ArrivalsTestCase
{
    /** The made-up items' shop variants (the snapshot contract: digits). */
    private const VARIANT = ['X' => '611', 'Y' => '612'];
    private const TABLES = ['item_cost', 'item_cost_event', 'item_cost_document', 'receipt_cost_fix', 'audit_log', 'sale_line', 'sale_order', 'profit_day',
        'profit_item_day', 'profit_job', 'stock_ledger', 'document_line', 'grn_line', 'grn_posting'];

    private string $gTmp = '';
    private int $gLine = 9200000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gTmp = sys_get_temp_dir() . '/grnfix_' . bin2hex(random_bytes(5));
        mkdir($this->gTmp, 0700);
    }

    protected function tearDown(): void
    {
        if (str_starts_with(basename($this->gTmp), 'grnfix_')) {
            exec('rm -rf ' . escapeshellarg($this->gTmp));
        }
        parent::tearDown();
    }

    /** @return array{0: int, 1: string} the exit code and output of one run of a kit tool (tools/grn_price_fix) or a CW bin/ tool */
    private function gCli(string $script, array $args): array
    {
        $root = dirname(__DIR__, 3);
        $path = str_starts_with($script, 'bin/') ? $root . '/' . $script : $root . '/tools/grn_price_fix/' . $script;
        $cmd = 'cd ' . escapeshellarg($root) . ' && GRNFIX_ROOT=' . escapeshellarg($root) . ' timeout 300 php -d memory_limit=512M ' . escapeshellarg($path) . ' --db='
            . TestDb::name() . ' --admin ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
        $out = [];
        exec($cmd, $out, $rc);
        return [$rc, implode("\n", $out)];
    }

    private function gFile(string $name, string $text): string
    {
        file_put_contents($this->gTmp . '/' . $name, $text);
        return $this->gTmp . '/' . $name;
    }

    private function gEngine(): CostEngine
    {
        // Ahead of the clock (as CostEngineTest): what was just booked is past the job's lag.
        return new CostEngine(self::$db, static fn (): \DateTimeImmutable => Clock::now()->modify('+' . (CostEngine::LAG_SECONDS + 60) . ' seconds'));
    }

    /** @return array<string, string> table => CHECKSUM TABLE */
    private static function gSums(): array
    {
        $out = [];
        foreach (self::$db->all('CHECKSUM TABLE ' . implode(', ', self::TABLES)) as $r) {
            $out[(string) $r['Table']] = (string) $r['Checksum'];
        }
        return $out;
    }

    private static function gCode(int $sku): string
    {
        return (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$sku]);
    }

    /** @return list<list<int|string|null>> the item's history in force: kind, units, on hand, price, booked, old and new price (no ids, no documents) */
    private static function gHistory(int $sku): array
    {
        return array_map(static fn (array $e): array => [(string) $e['kind'], (int) $e['units'], $e['on_hand'] === null ? null : (int) $e['on_hand'],
            $e['price_e4'] === null ? null : (int) $e['price_e4'], $e['booked_e4'] === null ? null : (int) $e['booked_e4'],
            $e['old_cost_e4'] === null ? null : (int) $e['old_cost_e4'], $e['new_cost_e4'] === null ? null : (int) $e['new_cost_e4']],
            self::$db->all('SELECT e.* FROM item_cost_event e JOIN item_cost c ON c.sku_id = e.sku_id AND c.timeline = e.timeline WHERE e.sku_id = ? ORDER BY e.source_at, e.id', [$sku]));
    }

    private static function gNow(int $sku): ?int
    {
        $v = self::$db->value('SELECT unit_cost_e4 FROM item_cost WHERE sku_id = ?', [$sku]);
        return $v === null ? null : (int) $v;
    }

    /** @return array{0: ?string, 1: ?string, 2: string} a sale line's unit price, source and cost (pence) */
    private static function gSl(string $lineId): array
    {
        $r = (array) self::$db->one('SELECT unit_cost_e4, cost_source, cost FROM sale_line WHERE line_id = ?', [$lineId]);
        return [$r['unit_cost_e4'] === null ? null : (string) $r['unit_cost_e4'], $r['cost_source'], (string) $r['cost']];
    }

    /** One paid order (its lines: X, Y => units), stored through CW's own snapshot service; returns its line ids by key. */
    private function gOrder(int $channelId, string $ref, string $paidAt, array $lines): array
    {
        $body = [];
        $ids = [];
        foreach ($lines as $k => $qty) {
            $ids[$k] = (string) ++$this->gLine;
            $body[] = ['line_id' => $ids[$k], 'variant_id' => self::VARIANT[$k], 'qty' => $qty, 'price_inc' => 1200 * $qty, 'discount_inc' => 0, 'cancelled' => false,
                'refund_inc' => 0, 'free' => false];
        }
        $placed = Clock::db(Clock::fromDb($paidAt)->modify('-1 minute'));
        (new OrderSnapshots(self::$db))->store($channelId, $ref, ['v' => 1, 'version' => 1000, 'order_no' => 'T' . $ref, 'status' => 'completed',
            'placed_at' => str_replace(' ', 'T', substr($placed, 0, 19)) . 'Z', 'paid_at' => str_replace(' ', 'T', substr($paidAt, 0, 19)) . 'Z', 'gateway' => 'pp',
            'currency' => 'GBP', 'parent_ref' => null, 'lines' => $body, 'delivery' => ['method_id' => '3', 'method' => 'DPD', 'charged_inc' => 0, 'refund_inc' => 0],
            'order_refund_inc' => 0, 'grand_inc' => 1200 * array_sum($lines), 'parcels' => []], 'api');
        return $ids;
    }

    /**
     * The made-up world: X, Y, Z and W each ordered 3 packs of 5 at £13.75 a pack (15 at £2.75 an item), started at £2.00 with 10 on hand. X received 3 packs of 5 keyed with
     * the slip ("£2.75 a pack": 55p an item), Y the same keyed right (£13.75 a pack); Z 3 packs of 5 at £2.00 a pack (another mistake: 40p,
     * x 5 is not the order's £2.75); W keyed with the slip. Sales of X and Y on 20 Nov, after the receipts and after a later delivery of both
     * (2 packs of 5 at £15.00: 10 at £3.00, no order).
     *
     * @return array<string, mixed>
     */
    private function gWorld(): array
    {
        $site = $this->site('vapeandgo', 'live');
        ['desk' => $desk, 'buyer' => $buyer, 'supplier' => $s] = $this->people('Made Up Wholesale');
        $sid = (int) $s['id'];
        $o = [];
        foreach (['X', 'Y', 'Z', 'W'] as $k) {
            $o[$k] = $this->approvedPoFor($buyer, $sid, 3, 5, '13.7500'); // 3 packs of 5 at £13.75 a pack: £2.75 an item
        }
        $sku = array_map(static fn (array $a): int => (int) $a['sku'], $o);
        $this->listing($site, self::VARIANT['X'], $sku['X']);
        $this->listing($site, self::VARIANT['Y'], $sku['Y']);
        $this->gEngine()->seed(array_fill_keys(array_values($sku), ['e4' => 20000, 'source' => 'erp_bin']), '2026-11-16 00:00:00.000000');
        foreach ($sku as $id) {
            $this->book('goods_in', $id, 10);
        }
        $this->gEngine()->run();
        $ch = (int) $site->channelId;
        $a = $this->gOrder($ch, '9101', '2026-11-20 10:00:00', ['X' => 1, 'Y' => 1]);
        $g = [];
        foreach (['X' => '2.75', 'Y' => '13.75', 'Z' => '2.00', 'W' => '2.75'] as $k => $packPrice) {
            $g[$k] = $this->delivered($desk, $sid, [['sku_id' => $sku[$k], 'supplier_item_id' => (int) $o[$k]['si']['id'], 'packs' => 3, 'units_per_pack' => 5,
                'pack_price' => $packPrice, 'po_line_no' => 1]], $o[$k]['doc']->id);
        }
        usleep(1_100_000); // the paid time is sent to the second: after the receipts' own second
        $this->gEngine()->run();
        $b = $this->gOrder($ch, '9102', Clock::db(Clock::now()), ['X' => 1, 'Y' => 1]);
        foreach (['X', 'Y'] as $k) {
            $this->delivered($desk, $sid, [['sku_id' => $sku[$k], 'supplier_item_id' => (int) $o[$k]['si']['id'], 'packs' => 2, 'units_per_pack' => 5, 'pack_price' => '15.00']]);
        }
        usleep(1_100_000);
        $this->gEngine()->run();
        $paid = Clock::db(Clock::now());
        $c = $this->gOrder($ch, '9103', $paid, ['X' => 1, 'Y' => 1]);
        $today = ReportRefresh::ukDay($paid);
        $line = static fn (string $k, string $old, string $new): string => $g[$k]->number . "\t" . self::gCode($sku[$k]) . "\t{$old}\t{$new}\n";
        return ['ch' => $ch, 'desk' => $desk, 'sku' => $sku, 'grn' => $g, 'po' => $o, 'a' => $a, 'b' => $b, 'c' => $c, 'today' => $today,
            'list' => $this->gFile('list.tsv', $line('X', '0.550000', '2.750000')), 'line' => $line,
            'items' => $this->gFile('items.txt', self::gCode($sku['X']) . "\n"), 'days' => ['2026-11-20', $today]];
    }

    /** @return list<string> the fix tool's arguments */
    private function gFix(array $w, bool $apply, ?string $list = null, ?string $forecast = null, int $wait = 5): array
    {
        if ($apply && $forecast === null) {
            $forecast = $this->gTmp . '/f_' . bin2hex(random_bytes(4)) . '.jsonl';
        }
        return ['--file=' . ($list ?? $w['list']), '--reason=RCF test: the order prices', '--lock-wait=' . $wait, '--run-id=test_fix_' . bin2hex(random_bytes(4)),
            ...($forecast === null ? [] : ['--forecast=' . $forecast, '--from=' . $w['today'], '--to=' . $w['today'], '--source=cw_cost']), ...($apply ? ['--apply'] : [])];
    }

    /** @return string the run id an apply's output names */
    private static function gRunOf(string $out): string
    {
        self::assertSame(1, preg_match('/APPLIED: [0-9]+ lines, run (test_fix_[0-9a-f]{8})/', $out, $m), $out);
        return $m[1];
    }

    private function gRecost(array $w): array
    {
        return $this->gCli('bin/recost_sales.php', ['--items=' . $w['items'], '--source=cw_cost', '--from=' . $w['today'], '--to=' . $w['today'], '--apply', '--fail-deferred']);
    }

    public function testTheFixGivesTheCostOfATwinKeyedRightAndTheSalesFollow(): void
    {
        $w = $this->gWorld();
        ['X' => $x, 'Y' => $y] = $w['sku'];
        // Before: X took 15 at 55p onto 10 at £2.00 (£1.13), then 10 at £3.00 (£1.6643); Y, keyed right, 15 at £2.75 (£2.45), then £2.6071.
        self::assertSame(5500, (int) self::$db->value("SELECT price_e4 FROM item_cost_event e JOIN item_cost c ON c.sku_id = e.sku_id AND c.timeline = e.timeline "
            . "WHERE e.sku_id = ? AND e.kind = 'receipt' AND e.document_id = ?", [$x, $w['grn']['X']->id]));
        self::assertSame([11300, 16643], [(int) self::$db->value("SELECT new_cost_e4 FROM item_cost_event WHERE sku_id = ? AND document_id = ?", [$x, $w['grn']['X']->id]),
            self::gNow($x)]);
        self::assertSame(26071, self::gNow($y));
        self::assertNotSame(self::gHistory($y), self::gHistory($x));
        self::assertSame(['11300', 'cw_cost', '113'], self::gSl($w['b']['X']));
        self::assertSame(['24500', 'cw_cost', '245'], self::gSl($w['b']['Y']));
        $before1 = self::gSl($w['a']['X']);

        // The dry run: what it would do, nothing written (the touched tables byte-identical).
        $sums = self::gSums();
        [$rc, $out] = $this->gCli('fix_grn_prices.php', $this->gFix($w, false));
        self::assertSame(0, $rc, $out);
        self::assertStringContainsString('FIXED ' . $w['grn']['X']->number . ' line 1 ' . self::gCode($x), $out);
        self::assertStringContainsString('unit cost 0.550000 -> 2.750000', $out);
        self::assertStringContainsString('price now 1.6643 -> 2.6071', $out);
        self::assertStringContainsString('DRY RUN', $out);
        self::assertSame($sums, self::gSums(), 'the dry run wrote nothing');

        // The apply: X's whole history, step by step, and its price now are Y's.
        $fc = $this->gTmp . '/forecast.jsonl';
        $itemsOut = $this->gTmp . '/items_out.txt';
        [$rc, $out] = $this->gCli('fix_grn_prices.php', [...$this->gFix($w, true, null, $fc), '--items-out=' . $itemsOut]);
        self::assertSame(0, $rc, $out);
        $run = self::gRunOf($out);
        self::assertSame(self::gCode($x) . "\n", (string) file_get_contents($itemsOut));
        self::assertSame(self::gHistory($y), self::gHistory($x), 'X\'s history in force is its twin\'s keyed right');
        self::assertSame(26071, self::gNow($x));
        // Nothing posted changed: the receipt's line and stock rows still say 55p; no supplier invoice; one correction row and one audit row.
        self::assertSame('0.550000', (string) self::$db->value('SELECT unit_cost FROM document_line WHERE document_id = ? AND line_no = 1', [$w['grn']['X']->id]));
        self::assertSame(['0.550000'], array_map('strval', self::$db->column("SELECT DISTINCT unit_cost FROM stock_ledger WHERE document_id = ?", [$w['grn']['X']->id])));
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM document WHERE doc_type IN ('SINV', 'SCN')"));
        self::assertSame([['fix', '0.550000', '2.750000', $run]], array_map(static fn (array $r): array => [(string) $r['kind'], (string) $r['booked_unit_cost'],
            (string) $r['unit_cost'], (string) $r['run_id']], self::$db->all('SELECT * FROM receipt_cost_fix')));
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'receipt_cost.fixed' AND entity_id = ?", [(string) $w['grn']['X']->id]));
        // The sales: unchanged until the re-cost; then X's are Y's; the 20 Nov sale (before the receipt) is untouched.
        self::assertSame(['11300', 'cw_cost', '113'], self::gSl($w['b']['X']));
        [$rc, $out] = $this->gRecost($w);
        self::assertSame(0, $rc, $out);
        foreach (['b', 'c'] as $o) {
            self::assertSame(self::gSl($w[$o]['Y']), self::gSl($w[$o]['X']), "order {$o}: X costs what its twin costs");
        }
        self::assertSame(['24500', 'cw_cost', '245'], self::gSl($w['b']['X']));
        self::assertSame($before1, self::gSl($w['a']['X']));
        // The forecast said exactly what the re-cost wrote.
        $lines = array_values(array_filter(array_map(static fn (string $r): array => json_decode($r, true, 64, JSON_THROW_ON_ERROR), explode("\n", trim((string) file_get_contents($fc)))),
            static fn (array $d): bool => isset($d['l'])));
        self::assertCount(2, $lines);
        foreach ($lines as $d) {
            $now = self::gSl((string) $d['l']['line']);
            self::assertSame([(string) $d['l']['new_e4'], (string) $d['l']['new_source'], (string) $d['l']['new_cost']], $now);
        }
        foreach ($w['days'] as $d) {
            self::assertSame([], ProfitDays::differences(self::$db, $w['ch'], $d), "the day summaries of {$d} agree with their orders");
        }
        // The cost job meets it again (a late event writes X's history again from its sources; its next run): the fix holds.
        $this->gEngine()->rebuild($x);
        $this->gEngine()->rebuild($y);
        $this->gEngine()->run();
        self::assertSame(self::gHistory($y), self::gHistory($x), 'a later rebuild keeps the correction');
        // Both receipts taken back afterwards: their units leave at the price they came in at (the order's for X too): twins still.
        $this->docs->reverse($w['desk'], $w['grn']['X']->id, 'entered_in_error', null);
        $this->docs->reverse($w['desk'], $w['grn']['Y']->id, 'entered_in_error', null);
        usleep(1_100_000);
        $this->gEngine()->run();
        self::assertSame(self::gHistory($y), self::gHistory($x), 'a reversal of the corrected receipt takes its units out at the order price');
        self::assertSame(self::gNow($y), self::gNow($x));
    }

    public function testEveryRefusalRefusesTheWholeListAndWritesNothing(): void
    {
        $w = $this->gWorld();
        $line = $w['line'];
        $good = $line('X', '0.550000', '2.750000');
        // W: a supplier invoice of its receipt in CW (invoice price wins there).
        $this->invoiceDelivery($w['desk'], $w['grn']['W']->id);
        $this->gEngine()->run();
        $codeX = self::gCode($w['sku']['X']);
        $cases = [
            'stale' => [$good . $line('Y', '0.550000', '2.750000'), 'stale'],
            'stale X' => [$w['grn']['X']->number . "\t{$codeX}\t0.500000\t2.750000\n", 'stale'],
            'unknown receipt' => [$good . "GRN-999999\t{$codeX}\t0.550000\t2.750000\n", 'no goods receipt has this number'],
            'unknown item' => [$good . $w['grn']['Z']->number . "\tCW-999999999\t0.400000\t2.750000\n", 'no CW item has this code'],
            'item not on the receipt' => [$good . $w['grn']['Z']->number . "\t{$codeX}\t0.550000\t2.750000\n", 'lines of the receipt, not exactly one'],
            'not the order price' => [$w['grn']['X']->number . "\t{$codeX}\t0.550000\t2.800000\n", 'not the 2.800000 the list says'],
            'not the slip' => [$good . $line('Z', '0.400000', '2.750000'), 'not the slip this list corrects'],
            'invoiced' => [$good . $line('W', '0.550000', '2.750000'), 'has a supplier invoice or credit note in CW'],
            'no lf only' => [$w['grn']['X']->number . "\t{$codeX}\t0.550000\t2.750000\r\n", 'carriage return'],
            'three columns' => [$w['grn']['X']->number . "\t{$codeX}\t2.750000\n", 'has 3 columns, not 4'],
            'a header' => ["grn\tcode\told\tnew\n" . $good, 'not a receipt number'],
            'twice' => [$good . $good, 'on line 1 too'],
            'not above' => [$w['grn']['X']->number . "\t{$codeX}\t2.750000\t0.550000\n", 'not above the posted one'],
            'a blank line' => [$good . "\n" . $good, 'is blank'],
            'seven decimals' => [$w['grn']['X']->number . "\t{$codeX}\t0.5500000\t2.750000\n", 'column 3: not a unit cost'],
            'a sign' => [$w['grn']['X']->number . "\t{$codeX}\t0.550000\t+2.750000\n", 'column 4: not a unit cost'],
            'empty' => ['', 'no line'],
        ];
        $sums = self::gSums();
        foreach ($cases as $name => [$text, $named]) {
            [$rc, $out] = $this->gCli('fix_grn_prices.php', $this->gFix($w, true, $this->gFile('bad_' . md5($name) . '.tsv', $text)));
            self::assertSame(2, $rc, "{$name}: {$out}");
            self::assertStringContainsString('refused whole, nothing written', $out, $name);
            self::assertStringContainsString($named, $out, $name);
            self::assertSame($sums, self::gSums(), "{$name}: nothing written");
        }
        // The good line alone goes through.
        [$rc, $out] = $this->gCli('fix_grn_prices.php', $this->gFix($w, true, $this->gFile('good.tsv', $good)));
        self::assertSame(0, $rc, $out);
        // ... and once only: its correction is in force.
        [$rc, $out] = $this->gCli('fix_grn_prices.php', $this->gFix($w, true, $this->gFile('again.tsv', $good)));
        self::assertSame(2, $rc, $out);
        self::assertStringContainsString('in force already', $out);
    }

    public function testBusyMeansNothingDoneAndExit4(): void
    {
        $w = $this->gWorld();
        $other = TestDb::connect();
        $lock = 'cw_job:' . CostEngine::JOB . ':' . TestDb::name();
        self::assertSame(1, (int) $other->value('SELECT GET_LOCK(?, 0)', [$lock]), 'the cost job holds its lock');
        try {
            $sums = self::gSums();
            [$rc, $out] = $this->gCli('fix_grn_prices.php', $this->gFix($w, true, null, null, 1));
            self::assertSame(4, $rc, $out);
            self::assertStringContainsString('busy', $out);
            [$rc, $out] = $this->gCli('undo_grn_prices.php', ['--of-run=test_fix_00000000', '--expect-n=1', '--reason=RCF test undo', '--run-id=test_undo_busy0001',
                '--lock-wait=1', '--apply']);
            self::assertSame(4, $rc, $out);
            self::assertSame($sums, self::gSums());
        } finally {
            $other->value('SELECT RELEASE_LOCK(?)', [$lock]);
        }
        [$rc, $out] = $this->gCli('fix_grn_prices.php', $this->gFix($w, true));
        self::assertSame(0, $rc, $out);
    }

    public function testTheUndoPutsThePostedPriceBackAndRefusesASecondUndo(): void
    {
        $w = $this->gWorld();
        $x = $w['sku']['X'];
        $before = self::gHistory($x);
        $nowBefore = self::gNow($x);
        [$rc, $out] = $this->gCli('fix_grn_prices.php', $this->gFix($w, true));
        self::assertSame(0, $rc, $out);
        $run = self::gRunOf($out);
        self::assertNotSame($before, self::gHistory($x));
        $undo = static fn (string $id, int $n, bool $apply): array => ['--of-run=' . $run, '--expect-n=' . $n, '--reason=RCF test: the way back', '--run-id=' . $id,
            '--lock-wait=5', ...($apply ? ['--apply'] : [])];
        // The lead's record must match the run.
        [$rc, $out] = $this->gCli('undo_grn_prices.php', $undo('test_undo_' . bin2hex(random_bytes(4)), 2, true));
        self::assertSame(2, $rc, $out);
        self::assertStringContainsString('not the 2 the lead\'s record says', $out);
        // The dry run writes nothing.
        $sums = self::gSums();
        [$rc, $out] = $this->gCli('undo_grn_prices.php', $undo('test_undo_' . bin2hex(random_bytes(4)), 1, false));
        self::assertSame(0, $rc, $out);
        self::assertStringContainsString('unit cost 2.750000 -> 0.550000 (posted)', $out);
        self::assertSame($sums, self::gSums());
        // The undo: the history before the fix again, every later event kept.
        [$rc, $out] = $this->gCli('undo_grn_prices.php', $undo('test_undo_' . bin2hex(random_bytes(4)), 1, true));
        self::assertSame(0, $rc, $out);
        self::assertSame($before, self::gHistory($x));
        self::assertSame($nowBefore, self::gNow($x));
        self::assertSame(['fix', 'undo'], array_map('strval', self::$db->column('SELECT kind FROM receipt_cost_fix ORDER BY id')));
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'receipt_cost.fix_undone'"));
        // A later rebuild keeps the posted price.
        $this->gEngine()->rebuild($x);
        self::assertSame($before, self::gHistory($x));
        // Once only.
        $sums = self::gSums();
        [$rc, $out] = $this->gCli('undo_grn_prices.php', $undo('test_undo_' . bin2hex(random_bytes(4)), 1, true));
        self::assertSame(2, $rc, $out);
        self::assertStringContainsString('undone already or corrected again since', $out);
        self::assertSame($sums, self::gSums());
        // ... and the line can be corrected again.
        [$rc, $out] = $this->gCli('fix_grn_prices.php', $this->gFix($w, true));
        self::assertSame(0, $rc, $out);
        self::assertSame(self::gHistory($w['sku']['Y']), self::gHistory($x));
    }
}
