<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Clock;
use CW\Documents\Document;
use CW\Profit\CostEngine;
use CW\Profit\OrderSnapshots;
use CW\Profit\ProfitDays;
use CW\Reports\ReportRefresh;
use CW\Tests\Integration\Arrivals\ArrivalsTestCase;
use CW\Tests\Integration\Arrivals\RestFixtures;
use CW\Tests\Support\TestDb;

/**
 * CW-1267 (docs/decisions.md RCF8; migration 0103; tools/grn_price_fix/DESIGN.md "Invoice mode"): a Goods In unit-price correction that wins
 * over its supplier invoice's price, for receipt lines whose invoice (final before the goods) and delivery were keyed wrong the same way. The
 * owner, CW chat 14 Dec 2026 ~23:3x UK: "Fix them", then "Yes, build it". The real case: SINV-000616 / GRN-000008 lines 32 and 38, 10 packs x 5 at
 * £2.90 (50 units at 58p) for 2 boxes of 5 (10 pods at £2.90); the money right, the unit price 1/5; a count took the phantom pods out later.
 * Made up here (run as the lead runs the tools: their own php process, --db --admin, GRNFIX_ROOT = this tree):
 *  - X keyed with the slip on its invoice AND its receipt (made from the invoice), its twin Y keyed with the right unit price and the same
 *    count (10 packs x 5 at £14.50: 50 at £2.90), both started at £2.835 with 10 on hand; sales before the receipts, after them, and after a
 *    count that took 45 out; the fix (kind fix_invoice) makes X's price history, its price now and (after the re-cost) its sales Y's, the
 *    invoice's money and every posted record unchanged; a later rebuild keeps it;
 *  - a credit note of the line after the fix still comes off, on top of the fixed price; the invoice reversed after the fix keeps the
 *    units at the fixed price (as they keep the invoice's price today);
 *  - the undo puts every figure back exactly (the history, the price, the sales after their re-cost);
 *  - the old `fix` rows are unchanged, an invoice that came later still wins on top of them;
 *  - an invoice made after the goods (documentEvents): the engine takes a fix_invoice row there too; the tool refuses such a line;
 *  - every refusal of the invoice mode refuses the whole list and writes nothing.
 */
final class GrnInvoiceFixTest extends ArrivalsTestCase
{
    use RestFixtures;

    private const VARIANT = ['X' => '671', 'Y' => '672'];
    /** What the fix writes (and nothing else). */
    private const TABLES = ['item_cost', 'item_cost_event', 'item_cost_document', 'receipt_cost_fix', 'audit_log', 'sale_line', 'sale_order', 'profit_day',
        'profit_item_day', 'profit_job'];
    /** The posted records and the invoice's money: never changed by a fix, an undo or a dry run. */
    private const MONEY = ['document', 'document_line', 'sinv_line', 'supplier_invoice', 'invoice_arrival', 'invoice_arrival_rest', 'goods_receipt_invoice',
        'invoice_value_event', 'grn_invoice_left', 'stock_ledger', 'stock_balance', 'grn_line', 'grn_posting'];

    private string $gTmp = '';
    private int $gLine = 9300000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gTmp = sys_get_temp_dir() . '/grnfixinv_' . bin2hex(random_bytes(5));
        mkdir($this->gTmp, 0700);
    }

    protected function tearDown(): void
    {
        if (str_starts_with(basename($this->gTmp), 'grnfixinv_')) {
            exec('rm -rf ' . escapeshellarg($this->gTmp));
        }
        parent::tearDown();
    }

    /** @return array{0: int, 1: string} the exit code and output of one run of a kit tool (tools/grn_price_fix) */
    private function gCli(string $script, array $args, string $env = ''): array
    {
        $root = dirname(__DIR__, 3);
        $cmd = 'cd ' . escapeshellarg($root) . ' && ' . $env . ' GRNFIX_ROOT=' . escapeshellarg($root) . ' timeout 300 php -d memory_limit=512M '
            . escapeshellarg($root . '/tools/grn_price_fix/' . $script) . ' --db=' . TestDb::name() . ' --admin ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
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
        return new CostEngine(self::$db, static fn (): \DateTimeImmutable => Clock::now()->modify('+' . (CostEngine::LAG_SECONDS + 60) . ' seconds'));
    }

    /** @param list<string> $tables @return array<string, string> table => CHECKSUM TABLE */
    private static function gSums(array $tables = self::TABLES): array
    {
        $out = [];
        foreach (self::$db->all('CHECKSUM TABLE ' . implode(', ', $tables)) as $r) {
            $out[(string) $r['Table']] = (string) $r['Checksum'];
        }
        return $out;
    }

    private static function gCode(int $sku): string
    {
        return (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$sku]);
    }

    /**
     * The item's history in force: kind, units, on hand, price, booked, old and new price. An invoice of goods on their way (booked none) moves
     * nothing and its price is the invoice's own (X's 58p, Y's £2.90): left out ("-").
     *
     * @return list<list<int|string|null>>
     */
    private static function gHistory(int $sku): array
    {
        return array_map(static fn (array $e): array => [(string) $e['kind'], (int) $e['units'], $e['on_hand'] === null ? null : (int) $e['on_hand'],
            $e['kind'] === 'invoice' && $e['booked_e4'] === null ? '-' : ($e['price_e4'] === null ? null : (int) $e['price_e4']),
            $e['booked_e4'] === null ? null : (int) $e['booked_e4'], $e['old_cost_e4'] === null ? null : (int) $e['old_cost_e4'],
            $e['new_cost_e4'] === null ? null : (int) $e['new_cost_e4']],
            self::$db->all('SELECT e.* FROM item_cost_event e JOIN item_cost c ON c.sku_id = e.sku_id AND c.timeline = e.timeline WHERE e.sku_id = ? ORDER BY e.source_at, e.id', [$sku]));
    }

    /** @return list<?int> the item's price after each event of its history in force */
    private static function gPrices(int $sku): array
    {
        return array_map(static fn (mixed $v): ?int => $v === null ? null : (int) $v, self::$db->column('SELECT e.new_cost_e4 FROM item_cost_event e JOIN item_cost c '
            . 'ON c.sku_id = e.sku_id AND c.timeline = e.timeline WHERE e.sku_id = ? ORDER BY e.source_at, e.id', [$sku]));
    }

    private static function gNow(int $sku): ?int
    {
        $v = self::$db->value('SELECT unit_cost_e4 FROM item_cost WHERE sku_id = ?', [$sku]);
        return $v === null ? null : (int) $v;
    }

    /** @return list<int> the receipt events' prices of a receipt in the item's history in force */
    private static function gReceiptPrices(int $sku, int $grn): array
    {
        return array_map('intval', self::$db->column("SELECT e.price_e4 FROM item_cost_event e JOIN item_cost c ON c.sku_id = e.sku_id AND c.timeline = e.timeline "
            . "WHERE e.sku_id = ? AND e.kind = 'receipt' AND e.document_id = ? ORDER BY e.id", [$sku, $grn]));
    }

    /** @return array{0: ?string, 1: ?string, 2: string} a sale line's unit price, source and cost (pence) */
    private static function gSl(string $lineId): array
    {
        $r = (array) self::$db->one('SELECT unit_cost_e4, cost_source, cost FROM sale_line WHERE line_id = ?', [$lineId]);
        return [$r['unit_cost_e4'] === null ? null : (string) $r['unit_cost_e4'], $r['cost_source'], (string) $r['cost']];
    }

    /** One paid order (X, Y => units), stored through CW's own snapshot service; its line ids by key. */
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
     * A final invoice of one goods line of $sku ($packs x $upp at $packPrice a pack), counted on arrival, its copy attached, a carriage line
     * when $carriage is given, its totals typed (RestFixtures::finalInvoice's way).
     */
    private function iInvoice(int $sid, int $sku, int $packs, int $upp, string $packPrice, ?string $carriage = null): Document
    {
        $desk = $this->iDesk;
        $d = $this->invoices->createDraft($desk, 'invoice', $sid, ['invoice_number' => 'CW1267-' . bin2hex(random_bytes(4)), 'invoice_date' => self::day('-1 day')]);
        $d = $this->invoices->saveLines($desk, $d->id, $d->version, [['kind' => 'goods', 'sku_id' => $sku, 'packs' => $packs, 'units_per_pack' => $upp, 'pack_price' => $packPrice]]);
        if ($carriage !== null) {
            $d = $this->invoices->addCharge($desk, $d->id, $d->version, 'freight', $carriage, 'Carriage');
        }
        $this->invoices->attach($desk, $d->id, $this->pdf('Invoice ' . $d->id), 'invoice.pdf', 'supplier_invoice');
        $net = (string) self::$db->value('SELECT CAST(COALESCE(SUM(amount), 0) AS DECIMAL(14,2)) FROM document_line WHERE document_id = ?', [$d->id]);
        $d = $this->invoices->saveHeader($desk, $d->id, $this->docs->get($d->id)->version, ['net_total' => $net, 'vat_total' => '0.00']);
        return $this->invoices->submit($desk, $d->id, $d->version);
    }

    private ?\CW\Caller $iDesk = null;

    /**
     * The made-up world. X: its invoice (final before the goods) and its receipt made from it, BOTH keyed with the slip: 10 packs x 5 at
     * £2.90 a pack (50 units at 58p). Y, its twin: the same count at the right unit price (10 packs x 5 at £14.50: 50 at £2.90). Both started at
     * £2.835 with 10 on hand (the real item: 2.835 before the delivery). Sales: a, 20 Nov (before); b, after the receipts; c, after a count
     * took 45 of each out (the phantom units and 5 more).
     *
     * @return array<string, mixed>
     */
    private function iWorld(): array
    {
        $site = $this->site('vapeandgo', 'live');
        ['desk' => $desk, 'supplier' => $s] = $this->people('Made Up Pods Ltd');
        $this->iDesk = $desk;
        $sid = (int) $s['id'];
        $sku = ['X' => self::makeSku('IVG made up pods X'), 'Y' => self::makeSku('IVG made up pods Y')];
        $this->listing($site, self::VARIANT['X'], $sku['X']);
        $this->listing($site, self::VARIANT['Y'], $sku['Y']);
        $this->gEngine()->seed(array_fill_keys(array_values($sku), ['e4' => 28350, 'source' => 'erp_bin']), '2026-11-16 00:00:00.000000');
        foreach ($sku as $id) {
            $this->book('goods_in', $id, 10);
        }
        $this->gEngine()->run();
        $ch = (int) $site->channelId;
        $a = $this->gOrder($ch, '9201', '2026-11-20 10:00:00', ['X' => 1, 'Y' => 1]);
        $inv = ['X' => $this->iInvoice($sid, $sku['X'], 10, 5, '2.9000'), 'Y' => $this->iInvoice($sid, $sku['Y'], 10, 5, '14.5000')];
        $this->gEngine()->run();
        $grn = ['X' => $this->firstReceipt($desk, $inv['X']->id), 'Y' => $this->firstReceipt($desk, $inv['Y']->id)];
        usleep(1_100_000);
        $this->gEngine()->run();
        $b = $this->gOrder($ch, '9202', Clock::db(Clock::now()), ['X' => 1, 'Y' => 1]);
        usleep(1_100_000);
        $this->now = Clock::now(); // the count's own clock (StockTestCase's is fixed in September): counted now, after the receipts
        foreach ($sku as $id) {
            $this->book('count', $id, 15, 'MAIN', $this->now->format('Y-m-d\TH:i:s\Z'));
        }
        usleep(1_100_000);
        $this->gEngine()->run();
        $paid = Clock::db(Clock::now());
        $c = $this->gOrder($ch, '9203', $paid, ['X' => 1, 'Y' => 1]);
        $today = ReportRefresh::ukDay($paid);
        $line = fn (string $k, string $old = '0.580000', string $new = '2.900000', string $extra = ''): string => $grn[$k]->number . "\t1\t" . self::gCode($sku[$k])
            . "\t{$old}\t{$new}\t" . $inv[$k]->number . "\t1" . $extra . "\n";
        return ['ch' => $ch, 'sid' => $sid, 'desk' => $desk, 'sku' => $sku, 'inv' => $inv, 'grn' => $grn, 'a' => $a, 'b' => $b, 'c' => $c, 'today' => $today,
            'line' => $line, 'list' => $this->gFile('list.tsv', $line('X')), 'days' => ['2026-11-20', $today]];
    }

    /** @return list<string> the fix tool's arguments in the invoice mode (an apply: its forecast and the list's own digest, unless given) */
    private function gFix(array $w, bool $apply, ?string $list = null, ?string $forecast = null, int $wait = 5, ?string $run = null, array $extra = []): array
    {
        if ($apply && $forecast === null) {
            $forecast = $this->gTmp . '/f_' . bin2hex(random_bytes(4)) . '.jsonl';
        }
        $list ??= $w['list'];
        return ['--with-invoice', ...$extra, '--file=' . $list, '--reason=CW-1267 test: the invoice and the receipt keyed the same wrong way', '--lock-wait=' . $wait,
            '--run-id=' . ($run ?? 'test_fixinv_' . bin2hex(random_bytes(4))),
            ...($forecast === null ? [] : ['--forecast=' . $forecast, '--to=' . $w['today'], '--source=cw_cost']),
            ...($apply ? ['--expect-sha=' . hash_file('sha256', $list), '--apply'] : [])];
    }

    /** @return string the run id an apply's output names */
    private static function gRunOf(string $out): string
    {
        self::assertSame(1, preg_match('/APPLIED: [0-9]+ lines, run (test_fixinv_[0-9a-f]{8}|[A-Za-z0-9_.-]{8,100}) \(with-invoice\)/', $out, $m), $out);
        return $m[1];
    }

    /** @return array{0: int, 1: string} the re-cost of one run's items */
    private function gRecostRun(array $w, string $run): array
    {
        return $this->gCli('recost_grn_prices.php', ['--run=' . $run, '--from=' . $w['today'], '--to=' . $w['today'], '--source=cw_cost', '--apply', '--fail-deferred']);
    }

    /** @return array{0: int, 1: string} the read-only check of one run */
    private function gCheck(array $w, string $run): array
    {
        return $this->gCli('check_grn_prices.php', ['--run=' . $run, '--from=' . $w['today'], '--to=' . $w['today'], '--source=cw_cost']);
    }

    /** @return list<string> the undo tool's arguments */
    private static function gUndo(string $of, string $id, int $n = 1, bool $apply = true): array
    {
        return ['--of-run=' . $of, '--expect-n=' . $n, '--reason=CW-1267 test: the way back', '--run-id=' . $id, '--lock-wait=5', ...($apply ? ['--apply'] : [])];
    }

    // ---- the exact case -------------------------------------------------------------------------------------------------------------------

    public function testTheExactCaseCostsEverySaleAfterTheReceiptAsIfItsUnitsCostTheRightPriceAndNoMoneyMoves(): void
    {
        $w = $this->iWorld();
        ['X' => $x, 'Y' => $y] = $w['sku'];
        // Before: X's receipt took the invoice's 58p (10 at £2.835 + 50 at 58p: 95.58p), Y's £2.90 (£2.8892); the count moved neither.
        self::assertSame([5800], self::gReceiptPrices($x, $w['grn']['X']->id), 'invoice price wins: the invoice\'s landed price, 58p');
        self::assertSame([29000], self::gReceiptPrices($y, $w['grn']['Y']->id));
        self::assertSame([9558, 28892], [self::gNow($x), self::gNow($y)]);
        self::assertNotSame(self::gHistory($y), self::gHistory($x));
        self::assertSame(['9558', 'cw_cost', '96'], self::gSl($w['b']['X']));
        self::assertSame(['28892', 'cw_cost', '289'], self::gSl($w['b']['Y']));
        $before1 = self::gSl($w['a']['X']);
        // The old mode refuses it (a receipt made from an invoice: no purchase order, and invoice price wins there).
        $old = $this->gFile('old.tsv', $w['grn']['X']->number . "\t" . self::gCode($x) . "\t0.580000\t2.900000\n");
        [$rc, $out] = $this->gCli('fix_grn_prices.php', ['--file=' . $old, '--reason=CW-1267 test old mode', '--run-id=test_old_mode_01']);
        self::assertSame(2, $rc, $out);
        self::assertStringContainsString('refused whole, nothing written', $out);
        self::assertStringContainsString('the receipt was not made against a purchase order', $out);

        // The dry run: what it would do, nothing written.
        $sums = self::gSums();
        $money = self::gSums(self::MONEY);
        [$rc, $out] = $this->gCli('fix_grn_prices.php', $this->gFix($w, false));
        self::assertSame(0, $rc, $out);
        self::assertStringContainsString('FIXED ' . $w['grn']['X']->number . ' line 1 ' . self::gCode($x), $out);
        self::assertStringContainsString('unit cost 0.580000 -> 2.900000 over invoice ' . $w['inv']['X']->number . ' line 1', $out);
        self::assertStringContainsString('price now 0.9558 -> 2.8892', $out);
        self::assertStringContainsString('DRY RUN', $out);
        self::assertSame($sums, self::gSums(), 'the dry run wrote nothing');

        // The apply: X's whole history and its price now are its twin's.
        $fc = $this->gTmp . '/forecast.jsonl';
        [$rc, $out] = $this->gCli('fix_grn_prices.php', $this->gFix($w, true, null, $fc));
        self::assertSame(0, $rc, $out);
        $run = self::gRunOf($out);
        self::assertSame(self::gHistory($y), self::gHistory($x), 'X\'s history in force is its twin\'s');
        self::assertSame([29000], self::gReceiptPrices($x, $w['grn']['X']->id));
        self::assertSame(28892, self::gNow($x));
        // The invoice's money and every posted record unchanged; one correction row, one audit row.
        self::assertSame($money, self::gSums(self::MONEY), 'no posted record, no invoice line, total or amount owed changed');
        self::assertSame('0.580000', (string) self::$db->value('SELECT unit_cost FROM document_line WHERE document_id = ? AND line_no = 1', [$w['inv']['X']->id]));
        self::assertSame('29.000000', (string) self::$db->value('SELECT amount FROM document_line WHERE document_id = ? AND line_no = 1', [$w['inv']['X']->id]));
        self::assertSame([['fix_invoice', '0.580000', '2.900000', (string) $w['inv']['X']->id, '1', null, $run]], array_map(static fn (array $r): array => [(string) $r['kind'],
            (string) $r['booked_unit_cost'], (string) $r['unit_cost'], (string) $r['sinv_document_id'], (string) $r['sinv_line_no'], $r['undoes_id'], (string) $r['run_id']],
            self::$db->all('SELECT * FROM receipt_cost_fix')));
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'receipt_cost.invoice_fixed' AND entity_id = ?", [(string) $w['grn']['X']->id]));
        // The sales: unchanged until the re-cost; then X's are Y's; the 20 Nov sale (before the receipt) untouched.
        self::assertSame(['9558', 'cw_cost', '96'], self::gSl($w['b']['X']));
        [$rc, $out] = $this->gRecostRun($w, $run);
        self::assertSame(0, $rc, $out);
        foreach (['b', 'c'] as $o) {
            self::assertSame(self::gSl($w[$o]['Y']), self::gSl($w[$o]['X']), "order {$o}: X costs what its twin costs");
        }
        self::assertSame(['28892', 'cw_cost', '289'], self::gSl($w['b']['X']));
        self::assertSame($before1, self::gSl($w['a']['X']));
        $lines = array_values(array_filter(array_map(static fn (string $r): array => json_decode($r, true, 64, JSON_THROW_ON_ERROR), explode("\n", trim((string) file_get_contents($fc)))),
            static fn (array $d): bool => isset($d['l'])));
        self::assertCount(2, $lines, 'the forecast: orders b and c');
        foreach ($lines as $d) {
            self::assertSame([(string) $d['l']['new_e4'], (string) $d['l']['new_source'], (string) $d['l']['new_cost']], self::gSl((string) $d['l']['line']));
        }
        foreach ($w['days'] as $d) {
            self::assertSame([], ProfitDays::differences(self::$db, $w['ch'], $d), "the day summaries of {$d} agree with their orders");
        }
        [$rc, $out] = $this->gCheck($w, $run);
        self::assertSame(0, $rc, $out);
        self::assertStringContainsString('CHECK: COMPLETE', $out);
        // The cost job meets the item again (a late event writes its history again from its sources): the fix holds.
        $this->gEngine()->rebuild($x);
        $this->gEngine()->rebuild($y);
        $this->gEngine()->run();
        self::assertSame(self::gHistory($y), self::gHistory($x), 'a later rebuild keeps the correction');
        self::assertSame($money, self::gSums(self::MONEY));
    }

    /** A credit note of the line after the fix: the credit still comes off, on top of the fixed price (its money, as today). */
    public function testACreditNoteOfTheLineLaterStillComesOffOnTopOfTheFixedPrice(): void
    {
        $w = $this->iWorld();
        ['X' => $x, 'Y' => $y] = $w['sku'];
        [$rc, $out] = $this->gCli('fix_grn_prices.php', $this->gFix($w, true));
        self::assertSame(0, $rc, $out);
        $before = self::gPrices($x);
        self::assertSame(self::gPrices($y), $before);
        // £2.90 credited on each: X's line by its own (wrong) units, 5 at 58p; Y's 1 at £2.90. The same money off the same units on hand.
        foreach (['X' => [5, '0.5800'], 'Y' => [1, '2.9000']] as $k => [$units, $price]) {
            $cn = $this->invoices->createDraft($w['desk'], 'credit_note', $w['sid'], ['credits_id' => $w['inv'][$k]->id]);
            $cn = $this->invoices->addCredit($w['desk'], $cn->id, $cn->version, 1, $units, $price);
            $this->postWithTotals($w['desk'], $cn, '2.90', '0.00', ['invoice_number' => 'CN-' . bin2hex(random_bytes(3)), 'invoice_date' => self::day('-1 day')]);
        }
        usleep(1_100_000);
        $this->gEngine()->run();
        $cx = self::$db->one("SELECT e.units, e.booked_e4, e.price_e4, e.deferred FROM item_cost_event e JOIN item_cost c ON c.sku_id = e.sku_id AND c.timeline = e.timeline "
            . "WHERE e.sku_id = ? AND e.kind = 'credit_note'", [$x]);
        self::assertSame([5, 5800, 0, 0], [(int) $cx['units'], (int) $cx['booked_e4'], (int) $cx['price_e4'], (int) $cx['deferred']], 'the credit as today: 5 units at 58p off');
        self::assertSame(self::gPrices($y), self::gPrices($x), 'the same money off: the same price');
        self::assertLessThan(28892, (int) self::gNow($x), 'it came off the fixed price');
        self::assertSame(26959, self::gNow($x), '(28892 x 15 - 5800 x 5) / 15: £2.90 off the 15 on hand');
        // A rebuild gives the same (the receipt at the fixed price, the credit on top).
        $this->gEngine()->rebuild($x);
        self::assertSame(self::gPrices($y), self::gPrices($x));
        self::assertSame([29000], self::gReceiptPrices($x, $w['grn']['X']->id));
    }

    /**
     * After the fix: the invoice cannot be reversed while its receipt stands (pack J, PJ4: 409 arrived); the receipt taken back takes its units out
     * at the fixed price (twins still); then the invoice can be reversed and moves nothing on them (twins still).
     */
    public function testTheReceiptTakenBackLeavesAtTheFixedPriceAndTheInvoiceReversedThenMovesNothing(): void
    {
        $w = $this->iWorld();
        ['X' => $x, 'Y' => $y] = $w['sku'];
        [$rc, $out] = $this->gCli('fix_grn_prices.php', $this->gFix($w, true));
        self::assertSame(0, $rc, $out);
        $this->refusedCode('arrived', fn () => $this->invoices->reverse($w['desk'], $w['inv']['X']->id, 'entered_in_error', null), 'its goods were received');
        foreach (['X', 'Y'] as $k) {
            $this->docs->reverse($w['desk'], $w['grn'][$k]->id, 'entered_in_error', null);
        }
        usleep(1_100_000);
        $this->gEngine()->run();
        self::assertSame('receipt_reversal', (string) self::$db->value("SELECT e.kind FROM item_cost_event e JOIN item_cost c ON c.sku_id = e.sku_id AND c.timeline = e.timeline "
            . "WHERE e.sku_id = ? ORDER BY e.source_at DESC, e.id DESC LIMIT 1", [$x]));
        self::assertSame(self::gHistory($y), self::gHistory($x), 'the units taken back left at the fixed price');
        self::assertSame(self::gNow($y), self::gNow($x));
        foreach (['X', 'Y'] as $k) {
            $this->invoices->reverse($w['desk'], $w['inv'][$k]->id, 'entered_in_error', null);
        }
        usleep(1_100_000);
        $this->gEngine()->run();
        self::assertSame(self::gHistory($y), self::gHistory($x), 'the invoice reversed moves nothing on them');
        $this->gEngine()->rebuild($x);
        $this->gEngine()->rebuild($y);
        self::assertSame(self::gHistory($y), self::gHistory($x));
        self::assertSame([29000], self::gReceiptPrices($x, $w['grn']['X']->id), 'the receipt still at the fixed price');
    }

    /** The undo puts every figure back exactly: the history, the price now, the sales after their re-cost; refused a second time. */
    public function testTheUndoPutsEveryFigureBackExactly(): void
    {
        $w = $this->iWorld();
        $x = $w['sku']['X'];
        $before = self::gHistory($x);
        $nowBefore = self::gNow($x);
        $sales = [self::gSl($w['b']['X']), self::gSl($w['c']['X'])];
        [$rc, $out] = $this->gCli('fix_grn_prices.php', $this->gFix($w, true, null, null, 5, 'test_fixinv_undo0001'));
        self::assertSame(0, $rc, $out);
        [$rc, $out] = $this->gRecostRun($w, 'test_fixinv_undo0001');
        self::assertSame(0, $rc, $out);
        self::assertNotSame($sales, [self::gSl($w['b']['X']), self::gSl($w['c']['X'])]);
        $money = self::gSums(self::MONEY);
        // The dry run writes nothing.
        $sums = self::gSums();
        [$rc, $out] = $this->gCli('undo_grn_prices.php', self::gUndo('test_fixinv_undo0001', 'test_undo_inv_00001', 1, false));
        self::assertSame(0, $rc, $out);
        self::assertStringContainsString('unit cost 2.900000 -> 0.580000 (posted)', $out);
        self::assertSame($sums, self::gSums());
        [$rc, $out] = $this->gCli('undo_grn_prices.php', self::gUndo('test_fixinv_undo0001', 'test_undo_inv_00002'));
        self::assertSame(0, $rc, $out);
        self::assertSame($before, self::gHistory($x), 'the history before the fix again');
        self::assertSame($nowBefore, self::gNow($x));
        self::assertSame(['fix_invoice', 'undo'], array_map('strval', self::$db->column('SELECT kind FROM receipt_cost_fix ORDER BY id')));
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'receipt_cost.fix_undone'"));
        [$rc, $out] = $this->gRecostRun($w, 'test_undo_inv_00002');
        self::assertSame(0, $rc, $out);
        self::assertSame($sales, [self::gSl($w['b']['X']), self::gSl($w['c']['X'])], 'the sales back where they were');
        [$rc, $out] = $this->gCheck($w, 'test_undo_inv_00002');
        self::assertSame(0, $rc, $out);
        self::assertSame($money, self::gSums(self::MONEY), 'nothing posted changed by the undo either');
        $this->gEngine()->rebuild($x);
        self::assertSame($before, self::gHistory($x), 'a later rebuild keeps the posted price');
        // Once only; and the line can be corrected again.
        [$rc, $out] = $this->gCli('undo_grn_prices.php', self::gUndo('test_fixinv_undo0001', 'test_undo_inv_00003'));
        self::assertSame(2, $rc, $out);
        self::assertStringContainsString('undone already or corrected again since', $out);
        [$rc, $out] = $this->gCli('fix_grn_prices.php', $this->gFix($w, true));
        self::assertSame(0, $rc, $out);
        self::assertSame(self::gHistory($w['sku']['Y']), self::gHistory($x));
    }

    // ---- the old fix rows -----------------------------------------------------------------------------------------------------------------

    /**
     * The old `fix` (RCF, kind fix) behaves exactly as before 0103: a receipt keyed with the slip against its order, fixed to the order's price,
     * then an invoice made from the receipt (at the receipt's 55p) posted later: invoice price wins on top, moving the units from £2.75 to 55p.
     */
    public function testAnOldFixStillGetsInvoicePriceWinsOnTopWhenItsInvoiceComesLater(): void
    {
        $site = $this->site('vapeandgo', 'live');
        ['desk' => $desk, 'buyer' => $buyer, 'supplier' => $s] = $this->people('Old Fix Ltd');
        $sid = (int) $s['id'];
        $o = $this->approvedPoFor($buyer, $sid, 3, 5, '13.7500');
        $sku = (int) $o['sku'];
        $this->listing($site, '681', $sku);
        $this->gEngine()->seed([$sku => ['e4' => 20000, 'source' => 'erp_bin']], '2026-11-16 00:00:00.000000');
        $this->book('goods_in', $sku, 10);
        $this->gEngine()->run();
        $g = $this->delivered($desk, $sid, [['sku_id' => $sku, 'supplier_item_id' => (int) $o['si']['id'], 'packs' => 3, 'units_per_pack' => 5, 'pack_price' => '2.75',
            'po_line_no' => 1]], $o['doc']->id);
        usleep(1_100_000);
        $this->gEngine()->run();
        $today = ReportRefresh::ukDay(Clock::db(Clock::now()));
        $list = $this->gFile('old.tsv', $g->number . "\t" . self::gCode($sku) . "\t0.550000\t2.750000\n");
        [$rc, $out] = $this->gCli('fix_grn_prices.php', ['--file=' . $list, '--reason=CW-1267 test: an old fix', '--run-id=test_oldfix_00001', '--lock-wait=5',
            '--forecast=' . $this->gTmp . '/old_fc.jsonl', '--to=' . $today, '--source=cw_cost', '--expect-sha=' . hash_file('sha256', $list), '--apply']);
        self::assertSame(0, $rc, $out);
        self::assertSame(['fix'], array_map('strval', self::$db->column('SELECT kind FROM receipt_cost_fix')));
        self::assertSame([null, null], array_values((array) self::$db->one('SELECT sinv_document_id, sinv_line_no FROM receipt_cost_fix')));
        self::assertSame(24500, self::gNow($sku), '(10 x £2.00 + 15 x £2.75) / 25');
        // The invoice, made from the receipt later (its lines start from the receipt's 55p), posted: invoice price wins on top of the fix.
        $this->invoiceDelivery($desk, $g->id);
        usleep(1_100_000);
        $this->gEngine()->run();
        $fix = (int) self::$db->value('SELECT id FROM receipt_cost_fix');
        self::assertSame(['receipt', 27500, "a delivery (its unit price corrected: receipt_cost_fix {$fix})"], array_map(static fn (mixed $v): mixed => is_numeric($v) ? (int) $v : $v,
            array_values((array) self::$db->one("SELECT e.kind, e.price_e4, e.note FROM item_cost_event e JOIN item_cost c ON c.sku_id = e.sku_id AND c.timeline = e.timeline "
            . "WHERE e.sku_id = ? AND e.kind = 'receipt'", [$sku]))), 'the receipt at the fix, its words as before');
        self::assertSame(['invoice', 15, 5500, 27500, 'invoice price wins'], array_map(static fn (mixed $v): mixed => is_numeric($v) ? (int) $v : $v,
            array_values((array) self::$db->one("SELECT e.kind, e.units, e.price_e4, e.booked_e4, e.note FROM item_cost_event e JOIN item_cost c ON c.sku_id = e.sku_id "
                . "AND c.timeline = e.timeline WHERE e.sku_id = ? AND e.kind = 'invoice'", [$sku]))), 'invoice price wins: the 15 from £2.75 to 55p');
        self::assertSame(11300, self::gNow($sku), '24500 - 22000 x 15 / 25: the invoice\'s price on top of the fix, as before 0103');
        $this->gEngine()->rebuild($sku);
        self::assertSame(11300, self::gNow($sku), 'the same written again');
    }

    // ---- an invoice after the goods (documentEvents) ------------------------------------------------------------------------------------------

    /**
     * A receipt keyed with the slip against its order and its invoice made from it AFTER the goods (both 10 packs x 5 at £2.90): the engine
     * takes a fix_invoice row naming that invoice line for the receipt AND for the invoice (documentEvents: no move back to 58p), exactly as a
     * twin keyed with the right unit price; the tool refuses such a line (no invoice link: the receipt was not made from the invoice).
     */
    public function testAnInvoiceAfterTheGoodsTheEngineTakesTheRowAndTheToolRefusesTheLine(): void
    {
        $site = $this->site('vapeandgo', 'live');
        ['desk' => $desk, 'buyer' => $buyer, 'supplier' => $s] = $this->people('After Goods Ltd');
        $sid = (int) $s['id'];
        $o = ['Q' => $this->approvedPoFor($buyer, $sid, 10, 5, '2.9000'), 'R' => $this->approvedPoFor($buyer, $sid, 10, 5, '14.5000')];
        $sku = array_map(static fn (array $a): int => (int) $a['sku'], $o);
        $this->gEngine()->seed(array_fill_keys(array_values($sku), ['e4' => 28350, 'source' => 'erp_bin']), '2026-11-16 00:00:00.000000');
        foreach ($sku as $id) {
            $this->book('goods_in', $id, 10);
        }
        $this->gEngine()->run();
        $g = [];
        $inv = [];
        foreach (['Q' => '2.90', 'R' => '14.50'] as $k => $pp) {
            $g[$k] = $this->delivered($desk, $sid, [['sku_id' => $sku[$k], 'supplier_item_id' => (int) $o[$k]['si']['id'], 'packs' => 10, 'units_per_pack' => 5,
                'pack_price' => $pp, 'po_line_no' => 1]], $o[$k]['doc']->id);
        }
        usleep(1_100_000);
        $this->gEngine()->run();
        foreach (['Q', 'R'] as $k) {
            $inv[$k] = $this->invoiceDelivery($desk, $g[$k]->id);
        }
        usleep(1_100_000);
        $this->gEngine()->run();
        self::assertSame(['invoice', 5800, 5800], array_map(static fn (mixed $v): mixed => is_numeric($v) ? (int) $v : $v, array_values((array) self::$db->one(
            "SELECT e.kind, e.price_e4, e.booked_e4 FROM item_cost_event e JOIN item_cost c ON c.sku_id = e.sku_id AND c.timeline = e.timeline WHERE e.sku_id = ? "
            . "AND e.kind = 'invoice'", [$sku['Q']]))), 'the invoice after the goods: 58p on 58p');
        self::assertNotSame(self::gHistory($sku['R']), self::gHistory($sku['Q']));
        // The tool refuses it: the receipt was not made from the invoice.
        $w = ['today' => ReportRefresh::ukDay(Clock::db(Clock::now())), 'list' => $this->gFile('q.tsv', $g['Q']->number . "\t1\t" . self::gCode($sku['Q'])
            . "\t0.580000\t2.900000\t" . $inv['Q']->number . "\t1\n")];
        $sums = self::gSums();
        [$rc, $out] = $this->gCli('fix_grn_prices.php', $this->gFix($w, true));
        self::assertSame(2, $rc, $out);
        self::assertStringContainsString('no invoice link', $out);
        self::assertSame($sums, self::gSums(), 'nothing written');
        // The engine, given the row (written by hand here: the tool does not write it for this case), takes it for both.
        self::$db->exec("INSERT INTO receipt_cost_fix (document_id, document_line, sku_id, kind, booked_unit_cost, unit_cost, sinv_document_id, sinv_line_no, run_id, reason, actor) "
            . "VALUES (?, 1, ?, 'fix_invoice', '0.580000', '2.900000', ?, 1, 'test_by_hand_0001', 'CW-1267 test: after the goods', 'system:test')",
            [$g['Q']->id, $sku['Q'], $inv['Q']->id]);
        $this->gEngine()->rebuild($sku['Q']);
        self::assertSame(['invoice', 29000, 29000], array_map(static fn (mixed $v): mixed => is_numeric($v) ? (int) $v : $v, array_values((array) self::$db->one(
            "SELECT e.kind, e.price_e4, e.booked_e4 FROM item_cost_event e JOIN item_cost c ON c.sku_id = e.sku_id AND c.timeline = e.timeline WHERE e.sku_id = ? "
            . "AND e.kind = 'invoice'", [$sku['Q']]))), 'the invoice line\'s price for those units is the fixed one: nothing moves back');
        self::assertSame(self::gHistory($sku['R']), self::gHistory($sku['Q']), 'the twin keyed right');
        // An undo of it: the posted price and invoice price wins again.
        self::$db->exec("INSERT INTO receipt_cost_fix (document_id, document_line, sku_id, kind, booked_unit_cost, unit_cost, undoes_id, run_id, reason, actor) "
            . "SELECT document_id, document_line, sku_id, 'undo', booked_unit_cost, NULL, id, 'test_by_hand_0002', 'CW-1267 test: undo', 'system:test' FROM receipt_cost_fix "
            . "WHERE run_id = 'test_by_hand_0001'");
        $this->gEngine()->rebuild($sku['Q']);
        self::assertSame([5800], self::gReceiptPrices($sku['Q'], $g['Q']->id));
        self::assertNotSame(self::gHistory($sku['R']), self::gHistory($sku['Q']));
    }

    // ---- refusals ---------------------------------------------------------------------------------------------------------------------------

    /** A receipt and its invoice (final before it) of a fresh item, both keyed 10 packs x 5 at $packPrice; the receipt made from it, posted. */
    private function iCase(array $w, string $name, string $packPrice = '2.9000', ?string $carriage = null, array $bench = []): array
    {
        $sku = self::makeSku('CW-1267 case ' . $name);
        $inv = $this->iInvoice($w['sid'], $sku, 10, 5, $packPrice, $carriage);
        $grn = $this->firstReceipt($w['desk'], $inv->id, $bench);
        return ['sku' => $sku, 'inv' => $inv, 'grn' => $grn];
    }

    private static function iLine(array $c, string $old = '0.580000', string $new = '2.900000', ?Document $inv = null, int $no = 1, string $extra = ''): string
    {
        return $c['grn']->number . "\t{$no}\t" . self::gCode($c['sku']) . "\t{$old}\t{$new}\t" . ($inv ?? $c['inv'])->number . "\t1{$extra}\n";
    }

    public function testEveryRefusalOfTheInvoiceModeRefusesTheWholeListAndWritesNothing(): void
    {
        $w = $this->iWorld();
        $good = ($w['line'])('X');
        $desk = $w['desk'];
        // The cases, each its own item, invoice and receipt.
        // An invoice whose goods a receipt took in cannot be reversed (PJ4): its receipt taken back first, then the invoice reversed.
        $rev = $this->iCase($w, 'reversed');
        $this->docs->reverse($desk, $rev['grn']->id, 'entered_in_error', null);
        $this->invoices->reverse($desk, $rev['inv']->id, 'entered_in_error', null);
        $back = $this->iCase($w, 'taken back');
        $this->docs->reverse($desk, $back['grn']->id, 'entered_in_error', null);
        $cred = $this->iCase($w, 'credited');
        $cn = $this->invoices->createDraft($desk, 'credit_note', $w['sid'], ['credits_id' => $cred['inv']->id]);
        $this->invoices->addCredit($desk, $cn->id, $cn->version, 1, 5, '0.5800'); // a DRAFT credit of the line
        $carr = $this->iCase($w, 'carriage', '2.9000', '2.00');
        // The price differs: the receipt made from the invoice, its pack price changed on the draft before it was posted (60p a unit).
        $diffSku = self::makeSku('CW-1267 case price differs');
        $diffInv = $this->iInvoice($w['sid'], $diffSku, 10, 5, '2.9000');
        $dg = $this->arrivals->receive($desk, $diffInv->id);
        $dg = $this->grns->saveDraft($desk, $dg->id, $dg->version, [], [['sku_id' => $diffSku, 'supplier_code' => null, 'purchase_unit' => 'each', 'units_per_pack' => 5,
            'packs' => 10, 'pack_price' => '3.0000', 'po_line_no' => null, 'entry' => 'manual']]);
        $this->bench($this->staffUser('goods_in'), $dg->id);
        $diff = ['sku' => $diffSku, 'inv' => $diffInv, 'grn' => $this->post($desk, $dg->id)];
        // A receipt of the rest: the first receipt 5 short, the rest received later.
        $rest = $this->iCase($w, 'rest', '2.9000', null, [1 => ['short_units' => '5']]);
        $rest['grn'] = $this->restReceipt($desk, $rest['inv']->id);
        $this->gEngine()->run();
        usleep(1_100_000);
        $this->gEngine()->run();
        // No invoice link: a receipt against an order, its invoice made from it after the goods.
        $o = $this->approvedPoFor($this->staffUser('buyer'), $w['sid'], 10, 5, '2.9000');
        $pg = $this->delivered($desk, $w['sid'], [['sku_id' => (int) $o['sku'], 'supplier_item_id' => (int) $o['si']['id'], 'packs' => 10, 'units_per_pack' => 5,
            'pack_price' => '2.90', 'po_line_no' => 1]], $o['doc']->id);
        $pinv = $this->invoiceDelivery($desk, $pg->id);
        $po = ['sku' => (int) $o['sku'], 'inv' => $pinv, 'grn' => $pg];
        usleep(1_100_000);
        $this->gEngine()->run();
        $x = ['sku' => $w['sku']['X'], 'inv' => $w['inv']['X'], 'grn' => $w['grn']['X']];
        $codeX = self::gCode($x['sku']);
        $cases = [
            'no invoice link' => [$good . self::iLine($po), 'no invoice link'],
            'another invoice' => [self::iLine($x, '0.580000', '2.900000', $w['inv']['Y']), 'was made from ' . $w['inv']['X']->number . ', not ' . $w['inv']['Y']->number],
            'invoice reversed' => [$good . self::iLine($rev), 'the invoice is reversed'],
            'receipt taken back' => [$good . self::iLine($back), 'the receipt is taken back'],
            'price differs' => [$good . self::iLine($diff, '0.600000', '3.000000'), 'not keyed the same way'],
            'slip fails' => [$x['grn']->number . "\t1\t{$codeX}\t0.580000\t2.800000\t" . $x['inv']->number . "\t1\n", 'not the slip this mode corrects'],
            'credit note on the line' => [$good . self::iLine($cred), 'a credit note credits the invoice line'],
            'a receipt of the rest' => [$good . self::iLine($rest), 'a receipt of the rest'],
            'carriage' => [$good . self::iLine($carr), 'carriage, duty, service or other line'],
            'stale' => [$x['grn']->number . "\t1\t{$codeX}\t0.570000\t2.900000\t" . $x['inv']->number . "\t1\n", 'stale'],
            'another line' => [$x['grn']->number . "\t2\t{$codeX}\t0.580000\t2.900000\t" . $x['inv']->number . "\t1\n", 'the receipt has no line 2 of this item'],
            'another invoice line' => [$x['grn']->number . "\t1\t{$codeX}\t0.580000\t2.900000\t" . $x['inv']->number . "\t2\n", 'the invoice has no goods line 2'],
            'unknown invoice' => [$good . $cred['grn']->number . "\t1\t" . self::gCode($cred['sku']) . "\t0.580000\t2.900000\tSINV-999999\t1\n", 'no supplier invoice has this number'],
            'duplicate line' => [$good . $good, 'its receipt and line are on line 1 too'],
            'duplicate invoice line' => [$good . self::iLine($cred, '0.580000', '2.900000', $x['inv']), 'its invoice and line are on line 1 too'],
            'six columns' => [$x['grn']->number . "\t1\t{$codeX}\t0.580000\t2.900000\t" . $x['inv']->number . "\n", 'has 6 columns, not 7'],
            'not an invoice number' => [$x['grn']->number . "\t1\t{$codeX}\t0.580000\t2.900000\tINV-616\t1\n", 'column 6: not a supplier invoice number'],
            'a leading zero line' => [$x['grn']->number . "\t01\t{$codeX}\t0.580000\t2.900000\t" . $x['inv']->number . "\t1\n", 'column 2: not a receipt line number'],
            'no lf only' => [rtrim($good, "\n") . "\r\n", 'carriage return'],
            'a header' => ["grn\tline\tcode\told\tnew\tinvoice\tinvoice line\n" . $good, 'not a receipt number'],
            'not above' => [$x['grn']->number . "\t1\t{$codeX}\t2.900000\t0.580000\t" . $x['inv']->number . "\t1\n", 'not above the posted one'],
            'other without the flag' => [self::iLine($x, '0.580000', '2.950000', null, 1, "\tother"), 'give --allow-other'],
            'an eighth word' => [self::iLine($x, '0.580000', '2.950000', null, 1, "\tOTHER"), 'only the word other'],
            'empty' => ['', 'no line'],
        ];
        $sums = self::gSums();
        $money = self::gSums(self::MONEY);
        foreach ($cases as $name => [$text, $named]) {
            [$rc, $out] = $this->gCli('fix_grn_prices.php', $this->gFix($w, true, $this->gFile('bad_' . md5($name) . '.tsv', $text)));
            self::assertSame(2, $rc, "{$name}: {$out}");
            self::assertStringContainsString('refused whole, nothing written', $out, $name);
            self::assertStringContainsString($named, $out, $name);
            self::assertSame($sums, self::gSums(), "{$name}: nothing written");
        }
        self::assertSame($money, self::gSums(self::MONEY));
        // --allow-other with no line that says other; and --allow-other without the invoice mode.
        [$rc, $out] = $this->gCli('fix_grn_prices.php', $this->gFix($w, true, null, null, 5, null, ['--allow-other']));
        self::assertSame(2, $rc, $out);
        self::assertStringContainsString('--allow-other is given but no line says other', $out);
        $old = $this->gFile('old.tsv', $x['grn']->number . "\t{$codeX}\t0.580000\t2.900000\n");
        [$rc, $out] = $this->gCli('fix_grn_prices.php', ['--allow-other', '--file=' . $old, '--reason=CW-1267 test old mode', '--run-id=test_old_mode_02']);
        self::assertSame(2, $rc, $out);
        self::assertStringContainsString('--allow-other goes with --with-invoice', $out);
        // Busy: the cost job holds its lock: exit 4, nothing written.
        $other = TestDb::connect();
        $lock = 'cw_job:' . CostEngine::JOB . ':' . TestDb::name();
        self::assertSame(1, (int) $other->value('SELECT GET_LOCK(?, 0)', [$lock]));
        try {
            [$rc, $out] = $this->gCli('fix_grn_prices.php', $this->gFix($w, true, null, null, 1));
            self::assertSame(4, $rc, $out);
            self::assertStringContainsString('busy', $out);
        } finally {
            $other->value('SELECT RELEASE_LOCK(?)', [$lock]);
        }
        self::assertSame($sums, self::gSums());
        // The good line alone goes through, once only (already fixed: refused).
        [$rc, $out] = $this->gCli('fix_grn_prices.php', $this->gFix($w, true, $this->gFile('good.tsv', $good)));
        self::assertSame(0, $rc, $out);
        $sums = self::gSums();
        [$rc, $out] = $this->gCli('fix_grn_prices.php', $this->gFix($w, true, $this->gFile('again.tsv', $good)));
        self::assertSame(2, $rc, $out);
        self::assertStringContainsString('a correction of it is in force already', $out);
        self::assertSame($sums, self::gSums());
    }

    /** A line whose new price is not the slip's ("other") goes through only with --allow-other, and says so. */
    public function testAnOtherPriceNeedsAllowOther(): void
    {
        $w = $this->iWorld();
        $list = $this->gFile('other.tsv', ($w['line'])('X', '0.580000', '2.950000', "\tother"));
        $sums = self::gSums();
        [$rc, $out] = $this->gCli('fix_grn_prices.php', $this->gFix($w, true, $list));
        self::assertSame(2, $rc, $out);
        self::assertStringContainsString('give --allow-other', $out);
        self::assertSame($sums, self::gSums());
        [$rc, $out] = $this->gCli('fix_grn_prices.php', $this->gFix($w, true, $list, null, 5, 'test_fixinv_other01', ['--allow-other']));
        self::assertSame(0, $rc, $out);
        self::assertStringContainsString('OTHER (not the slip: --allow-other)', $out);
        self::assertSame([29500], self::gReceiptPrices($w['sku']['X'], $w['grn']['X']->id));
        [$rc, $out] = $this->gCheck($w, 'test_fixinv_other01');
        self::assertStringContainsString('EVENTS OK: 1 stock rows', $out);
    }
}
