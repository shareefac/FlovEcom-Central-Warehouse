<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Handovers;

use CW\Caller;
use CW\CwException;
use CW\Documents\Document;
use CW\Handovers\HandoverInvariants;
use CW\Handovers\HandoverPdf;
use CW\Handovers\Handovers;
use CW\Reports\ReportRefresh;

/**
 * CW-1259 independent tester (not the builder's): tries to break take-backs (TRB) through the services against the real document base.
 * Every test ends with the full invariant check (StockTestCase::assertPostConditions).
 */
final class Cw1259TesterTest extends HandoversTestCase
{
    private Handovers $takebacks;

    protected function setUp(): void
    {
        parent::setUp();
        $this->takebacks = Handovers::takebacks(self::$db, $this->docs);
    }

    /** @param list<array<string, mixed>> $lines @param array<string, mixed> $header */
    private function tbDraft(Caller $who, int $cp, array $lines, array $header = []): Document
    {
        $d = $this->takebacks->createDraft($who, $header + ['counterparty' => $cp]);
        return $lines === [] ? $d : $this->takebacks->saveLines($who, $d->id, $d->version, $lines);
    }

    /** @param list<array<string, mixed>> $lines @param array<string, mixed> $header */
    private function tbPosted(Caller $who, int $cp, array $lines, array $header = []): Document
    {
        $d = $this->tbDraft($who, $cp, $lines, $header);
        return $this->takebacks->post($who, $d->id, $d->version);
    }

    private static function today(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('Europe/London')))->format('Y-m-d');
    }

    /** @return list<string> every string a PDF draws (as the builder's TakebacksTest / HandoverPdfCompanyTest read them) */
    private static function texts(string $pdf): array
    {
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $m);
        $out = [];
        foreach ($m[1] as $stream) {
            $plain = @gzuncompress($stream);
            if (!is_string($plain)) {
                continue;
            }
            preg_match_all('/\(((?:[^()\\\\\n]|\\\\.)*)\) Tj/', $plain, $t);
            foreach ($t[1] as $s) {
                $out[] = (string) iconv('Windows-1252', 'UTF-8', str_replace(['\\(', '\\)', '\\\\'], ['(', ')', '\\'], $s));
            }
        }
        return $out;
    }

    // ---- 3. Money: the balance in every order ---------------------------------------------------------------------------------------

    /**
     * H = a hand-over (+12.00), T = a take-back (-18.00), P = a payment (-5.00), xH / xT = their cancellations, xP = the payment reversed.
     * Four orders; after every step the balance is the sum of what happened so far and the hand-over checks hold.
     */
    public function testTheBalanceInEveryOrder(): void
    {
        $this->setting('handovers.allow_overpayment', 'true'); // a payment on a credit or above the balance: the order is the point here
        $desk = $this->staffUser('purchasing_desk');
        $sku = $this->item('legacy', 100);
        $orders = [['H', 'T', 'P', 'xT', 'xH', 'xP'], ['T', 'H', 'xT', 'P', 'xP', 'xH'], ['T', 'xT', 'H', 'P', 'xH', 'xP'], ['P', 'H', 'T', 'xP', 'xT', 'xH'],
            ['T', 'P', 'xP', 'H', 'xH', 'xT']];
        foreach ($orders as $n => $order) {
            $cp = $this->customer("Order shop {$n}", 'unit', ['vat_code' => 'S']);
            $done = [];
            $expect = '0.00';
            foreach ($order as $step) {
                [$delta, $done[$step]] = match ($step) {
                    'H' => ['12.00', $this->postedTo($desk, $cp, [['sku_id' => $sku, 'qty' => 4, 'unit_cost' => '2.50']])->id],
                    'T' => ['-18.00', $this->tbPosted($desk, $cp, [['sku_id' => $sku, 'qty' => 6, 'unit_cost' => '2.50']])->id],
                    'P' => ['-5.00', $this->balances->recordPayment($desk, $cp, '5.00', self::today(), "BACS {$n}", null, $this->settings())['entry_id']],
                    'xH' => ['-12.00', $this->handovers->reverse($desk, $done['H'], 'entered_in_error', null)->id],
                    'xT' => ['18.00', $this->takebacks->reverse($desk, $done['T'], 'entered_in_error', null)->id],
                    'xP' => ['5.00', $this->balances->reversePayment($desk, $done['P'], 'recorded twice by mistake')['entry_id'] ?? 0],
                };
                $expect = bcadd($expect, $delta, 2);
                self::assertSame($expect, $this->balances->balance($cp), implode(' ', $order) . ": after {$step}");
                self::assertSame([], HandoverInvariants::check(self::$db), implode(' ', $order) . ": after {$step}");
            }
            self::assertSame('0.00', $expect, 'every step undone');
            $row = array_column($this->balances->balances(), null, 'id')[$cp];
            self::assertSame(['0.00', '0.00', 1, 1], [$row['balance'], $row['month_amount'], $row['handovers'], $row['takebacks']],
                implode(' ', $order) . ': this month counts the hand-over and its cancellation only');
        }
    }

    public function testAZeroPricedTakeBackMovesStockAndLeavesTheBalance(): void
    {
        $this->company(true, 'S');
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Free Shop', 'unit', ['vat_code' => 'S']);
        $sku = $this->item('strict', 0);
        $p = $this->tbPosted($desk, $cp, [['sku_id' => $sku, 'qty' => 7, 'unit_cost' => '0']]);
        self::assertSame([['takeback', '0.00']], $this->entries($cp));
        self::assertSame(['7', '0.00'], [(string) $this->onHand($sku), $this->balances->balance($cp)]);
        $texts = self::texts(HandoverPdf::build($this->takebacks->invoice($p->id, $this->settings())));
        self::assertContains('£0.00', $texts, 'the credit note prints the zero total');
        $this->takebacks->reverse($desk, $p->id, 'entered_in_error', null);
        self::assertSame([['takeback', '0.00'], ['takeback_reversal', '0.00']], $this->entries($cp));
        self::assertSame(0, $this->onHand($sku));
    }

    // ---- 2. Prices: bad, zero, huge, rounding ------------------------------------------------------------------------------------------

    public function testBadPricesAndUnitsAreRefusedAndNothingIsSaved(): void
    {
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Price Shop', 'unit', ['vat_code' => 'S']);
        $sku = $this->item('legacy', 0);
        $d = $this->tbDraft($desk, $cp, [['sku_id' => $sku, 'qty' => 1, 'unit_cost' => '1.00']]);
        foreach (['-1', '-0.01', '1.0000001', '100000000', '1e3', 'abc', ' 2,50'] as $bad) {
            $e = self::refusedWith('bad_cost', fn () => $this->takebacks->addItem($desk, $d->id, $d->version, $sku, 1, $bad, $this->settings()));
            self::assertSame(400, $e->httpStatus, $bad);
            self::refusedWith('bad_cost', fn () => $this->takebacks->saveLines($desk, $d->id, $d->version, [['sku_id' => $sku, 'qty' => 1, 'unit_cost' => $bad]]));
        }
        foreach ([0, -1, 10_000_001] as $qty) {
            self::refusedWith('qty_positive', fn () => $this->takebacks->addItem($desk, $d->id, $d->version, $sku, $qty, '1.00', $this->settings()));
            self::refusedWith('qty_positive', fn () => $this->takebacks->saveLines($desk, $d->id, $d->version, [['sku_id' => $sku, 'qty' => $qty, 'unit_cost' => '1.00']]));
        }
        self::assertSame($d->version, $this->docs->get($d->id)->version, 'nothing was saved');
        self::assertSame([[1, '1.000000']], array_map(static fn (array $l): array => [(int) $l['qty'], (string) $l['unit_cost']], $this->docs->lines($d->id)));
    }

    /** The largest price a line takes (99,999,999.999999) times many units: the total does not fit the header (DECIMAL(14,2)). */
    public function testAHugeTakeBackTotalIsRefusedInWordsNotACrash(): void
    {
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Huge Shop', 'unit', ['vat_code' => 'S']);
        $sku = $this->item('legacy', 0);
        $d = $this->tbDraft($desk, $cp, [['sku_id' => $sku, 'qty' => 20_000, 'unit_cost' => '99999999.999999']]);
        try {
            $this->takebacks->post($desk, $d->id, $d->version);
            self::fail('a take-back of about 2,400,000,000,000 pounds was made final');
        } catch (CwException $e) {
            self::assertLessThan(500, $e->httpStatus, $e->errorCode);
        } catch (\Throwable $e) {
            self::fail('refused by a crash, not in words: ' . get_class($e) . ': ' . substr($e->getMessage(), 0, 200));
        }
        self::assertSame('draft', $this->docs->get($d->id)->status);
    }

    /** The same for a hand-over (the code before CW-1259): is the take-back's behaviour new or the hand-over's own? */
    public function testAHugeHandOverTotalIsRefusedInWordsNotACrash(): void
    {
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Huge Shop 2', 'unit', ['vat_code' => 'S']);
        $sku = $this->item('legacy', 0);
        $d = $this->draftTo($desk, $cp, [['sku_id' => $sku, 'qty' => 20_000, 'unit_cost' => '99999999.999999']]);
        try {
            $this->handovers->post($desk, $d->id, $d->version);
            self::fail('a hand-over of about 2,400,000,000,000 pounds was made final');
        } catch (CwException $e) {
            self::assertLessThan(500, $e->httpStatus, $e->errorCode);
        } catch (\Throwable $e) {
            self::fail('refused by a crash, not in words: ' . get_class($e) . ': ' . substr($e->getMessage(), 0, 200));
        }
    }

    /** Half pennies on lines and on the VAT, the credit note's sums = the header = the entry, at 20% and 5%. */
    public function testVatToThePennyAndTheCreditNoteSumsAreTheEntries(): void
    {
        $this->company(true, 'S');
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Penny Shop', 'unit', ['vat_code' => 'S']);
        [$a, $b, $c] = [$this->item('legacy', 0), $this->item('legacy', 0), $this->item('legacy', 0)];
        // 3 x 0.335 = 1.005 -> 1.01; 1 x 0.004 -> 0.00; 7 x 1.115 = 7.805 -> 7.81: net 8.82; VAT 20% 1.764 -> 1.76; gross 10.58.
        $lines = [['sku_id' => $a, 'qty' => 3, 'unit_cost' => '0.335'], ['sku_id' => $b, 'qty' => 1, 'unit_cost' => '0.004'], ['sku_id' => $c, 'qty' => 7, 'unit_cost' => '1.115']];
        $p = $this->tbPosted($desk, $cp, $lines);
        self::assertSame(['8.82', '1.76', '10.58'], array_values(array_map('strval', (array) self::$db->one(
            'SELECT net_amount, vat_amount, gross_amount FROM handover WHERE document_id = ?', [$p->id]))));
        self::assertSame([['takeback', '-10.58']], $this->entries($cp));
        $texts = self::texts(HandoverPdf::build($this->takebacks->invoice($p->id, $this->settings())));
        foreach (['£1.01', '£0.00', '£7.81', '£8.82', '£1.76', '£10.58'] as $money) {
            self::assertContains($money, $texts, "{$money} on the credit note");
        }
        // 5%: 8.82 x 5% = 0.441 -> 0.44; gross 9.26.
        $r = $this->tbPosted($desk, $cp, $lines, ['vat_code' => 'R']);
        self::assertSame(['8.82', '0.44', '9.26'], array_values(array_map('strval', (array) self::$db->one(
            'SELECT net_amount, vat_amount, gross_amount FROM handover WHERE document_id = ?', [$r->id]))));
        self::assertSame('-19.84', $this->balances->balance($cp));
    }

    public function test500LinesComeInAndGoOutAgainAnd501AreRefused(): void
    {
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Big Shop', 'unit', ['vat_code' => 'S']);
        $lines = [];
        for ($i = 0; $i < 501; $i++) {
            $lines[] = ['sku_id' => self::makeSku("Bulk {$i}"), 'qty' => 1 + ($i % 7), 'unit_cost' => '1.' . str_pad((string) ($i % 1000), 3, '0', STR_PAD_LEFT)];
        }
        $d = $this->takebacks->createDraft($desk, ['counterparty' => $cp]);
        self::refusedWith('too_many_lines', fn () => $this->takebacks->saveLines($desk, $d->id, $d->version, $lines));
        $d = $this->takebacks->saveLines($desk, $d->id, $d->version, array_slice($lines, 0, 500));
        self::refusedWith('too_many_lines', fn () => $this->takebacks->addItem($desk, $d->id, $d->version, $lines[500]['sku_id'], 1, '1.00', $this->settings()));
        $t = hrtime(true);
        $p = $this->takebacks->post($desk, $d->id, $d->version);
        $postMs = intdiv(hrtime(true) - $t, 1_000_000);
        self::assertSame(500, (int) self::$db->value('SELECT COUNT(*) FROM stock_ledger WHERE document_id = ?', [$p->id]));
        $t = hrtime(true);
        $rev = $this->takebacks->reverse($desk, $p->id, 'entered_in_error', null);
        $revMs = intdiv(hrtime(true) - $t, 1_000_000);
        self::assertSame(500, (int) self::$db->value('SELECT COUNT(*) FROM stock_ledger WHERE document_id = ?', [$rev->id]));
        $t = hrtime(true);
        self::assertSame([], HandoverInvariants::check(self::$db));
        $chkMs = intdiv(hrtime(true) - $t, 1_000_000);
        fwrite(STDERR, "[cw1259-tester] 500 lines: post {$postMs} ms, cancel {$revMs} ms, H checks {$chkMs} ms\n");
        self::assertLessThan(30_000, $postMs);
        self::assertLessThan(30_000, $revMs);
        self::assertSame('0.00', $this->balances->balance($cp));
    }

    public function testACaseBarcodeCountsItsUnits(): void
    {
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Case Shop', 'unit', ['vat_code' => 'Z']);
        $sku = $this->item('strict', 0);
        self::$db->exec("INSERT INTO sku_barcode (sku_id, barcode, units_per_scan) VALUES (?, '5000000000017', 6)", [$sku]);
        $d = $this->tbDraft($desk, $cp, []);
        $r = $this->takebacks->addLine($desk, $d->id, $d->version, '5000000000017', 2, '0.50', $this->settings());
        self::assertSame(['added', 12], [$r['status'], $r['units']]);
        $p = $this->takebacks->post($desk, $d->id, $r['document']->version);
        self::assertSame(12, $this->onHand($sku));
        self::assertSame([['takeback', '-6.00']], $this->entries($cp));
        self::assertSame([['MAIN', 'trade_buyback', 12, null]], $this->ledgerOf($p->id));
    }

    // ---- 2. Cancel after the units were sold ----------------------------------------------------------------------------------------

    public function testItsCancellationIsRefusedForAStoppedItemSoldMeanwhile(): void
    {
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Stopped Shop', 'unit', ['vat_code' => 'S']);
        $sku = $this->item('stopped', 0);
        $tb = $this->tbPosted($desk, $cp, [['sku_id' => $sku, 'qty' => 5, 'unit_cost' => '1.00']]);
        $this->postedTo($desk, $cp, [['sku_id' => $sku, 'qty' => 3, 'unit_cost' => '1.00']]);
        $e = self::refusedWith('below_zero', fn () => $this->takebacks->reverse($desk, $tb->id, 'entered_in_error', null));
        self::assertSame([2, 5], [$e->detail['have'], $e->detail['wanted']]);
        self::assertSame(['posted', 2], [$this->docs->get($tb->id)->status, $this->onHand($sku)]);
    }

    /** Units a website reserved are not free: the cancellation counts on hand - reserved (a strict item). */
    public function testItsCancellationCountsTheUnitsAWebsiteReserved(): void
    {
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Reserved Shop', 'unit', ['vat_code' => 'S']);
        $sku = $this->item('strict', 0);
        $site = $this->site('vgtb', 'live');
        $this->listing($site, 'V-TB-1', $sku);
        $tb = $this->tbPosted($desk, $cp, [['sku_id' => $sku, 'qty' => 5, 'unit_cost' => '1.00']]);
        $this->ok($this->reserve($site, 'ORDER-TB-1', [self::line('V-TB-1', 'u1', 'u2', 'u3')]));
        $this->assertBal(5, 0, 3, $sku); // a website reservation holds its units (held) until the order is paid
        $e = self::refusedWith('below_zero', fn () => $this->takebacks->reverse($desk, $tb->id, 'entered_in_error', null));
        self::assertSame([2, 5], [$e->detail['have'], $e->detail['wanted']]);
        $this->ok($this->release($site, 'ORDER-TB-1'));
        self::assertSame('posted', $this->takebacks->reverse($desk, $tb->id, 'entered_in_error', null)->status);
        $this->assertBal(0, 0, 0, $sku);
    }

    // ---- 4. Separation: lists, counts, remembered prices --------------------------------------------------------------------------------

    public function testTheHandOversListsCountsAndRememberedPricesNeverSeeATakeBack(): void
    {
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Sep Shop', 'unit', ['vat_code' => 'S']);
        $x = $this->item('legacy', 10);
        $h = $this->postedTo($desk, $cp, [['sku_id' => $x, 'qty' => 1, 'unit_cost' => '3.10']], ['doc_date' => '2026-12-01']);
        $prices = self::$db->all('SELECT * FROM counterparty_price ORDER BY counterparty_id, sku_id');
        // A take-back of the same item at another price, later, made final and cancelled; another made final; a draft left open.
        $t1 = $this->tbPosted($desk, $cp, [['sku_id' => $x, 'qty' => 2, 'unit_cost' => '1.00']], ['doc_date' => '2026-12-05']);
        $t1x = $this->takebacks->reverse($desk, $t1->id, 'entered_in_error', null);
        $t2 = $this->tbPosted($desk, $cp, [['sku_id' => $x, 'qty' => 1, 'unit_cost' => '0.50']], ['doc_date' => '2026-12-06']);
        $t3 = $this->tbDraft($desk, $cp, [['sku_id' => $x, 'qty' => 1, 'unit_cost' => '9.99']]);
        self::assertSame($prices, self::$db->all('SELECT * FROM counterparty_price ORDER BY counterparty_id, sku_id'), 'the remembered prices are untouched');
        self::assertSame(['3.100000'], array_values($this->customers->lastPrices($cp, [$x])));
        // A new hand-over's line still starts at the customer's remembered price.
        $nd = $this->draftTo($desk, $cp, []);
        $r = $this->handovers->addItem($desk, $nd->id, $nd->version, $x, 1, null, $this->settings());
        self::assertSame(['3.100000', 'customer'], [$r['price'], $r['price_from']]);
        // The customer list: one hand-over, the last one the hand-over's day (not the later take-backs'); the balance counts both kinds.
        $row = array_column($this->customers->list([]), null, 'id')[$cp];
        self::assertSame([1, '2026-12-01'], [(int) $row['handovers'], (string) $row['last_handover']]);
        self::assertSame(bcadd('3.72', '-0.60', 2), $this->balances->balance($cp));
        // Each kind's list keeps its own kind only, in every state filter (drafts, final, cancelled, cancellations).
        $trb = [$t1->id, $t1x->id, $t2->id, $t3->id];
        $trd = [$h->id, $nd->id];
        foreach ([[], ['state' => 'draft'], ['state' => 'posted'], ['state' => 'reversed'], ['cancelled' => true], ['counterparty' => $cp], ['q' => 'TRB'], ['q' => 'TRD']] as $f) {
            $f += ['q' => '', 'state' => null, 'counterparty' => null, 'cancelled' => false];
            $inTrd = array_map(static fn (array $r): int => (int) $r['id'], $this->handovers->list($f));
            $inTrb = array_map(static fn (array $r): int => (int) $r['id'], $this->takebacks->list($f));
            self::assertSame([], array_values(array_intersect($inTrd, $trb)), 'hand-overs list ' . json_encode($f));
            self::assertSame([], array_values(array_intersect($inTrb, $trd)), 'take-backs list ' . json_encode($f));
        }
        // Every service call of one kind refuses the other kind's record.
        foreach ([$h->id => $this->takebacks, $t2->id => $this->handovers] as $id => $svc) {
            self::assertNull($svc->record($id));
            self::refusedWith('not_handover', fn () => $svc->reverse($desk, $id, 'entered_in_error', null));
            self::refusedWith('not_handover', fn () => $svc->copy($desk, $id));
            self::refusedWith('not_handover', fn () => $svc->invoice($id, $this->settings()));
        }
        foreach ([[$nd, $this->takebacks], [$t3, $this->handovers]] as [$draft, $svc]) {
            $v = $this->docs->get($draft->id)->version;
            self::refusedWith('not_handover', fn () => $svc->saveLines($desk, $draft->id, $v, []));
            self::refusedWith('not_handover', fn () => $svc->addItem($desk, $draft->id, $v, $x, 1, '1.00', $this->settings()));
            self::refusedWith('not_handover', fn () => $svc->saveHeader($desk, $draft->id, $v, ['counterparty' => $cp]));
            self::refusedWith('not_handover', fn () => $svc->post($desk, $draft->id, $v));
            self::refusedWith('not_handover', fn () => $svc->cancel($desk, $draft->id, $v, 'not mine to stop'));
            self::assertSame($v, $this->docs->get($draft->id)->version, 'untouched');
        }
    }

    // ---- 5. Reports after the take-back --------------------------------------------------------------------------------------------

    /**
     * The report job read after a take-back: an item's average so far (in_units, in_value: what came in WITH a price) never moves; the item's
     * first day in is set by a take-back of an item that never came in before (the dead-stock list counts from it while it has no sale).
     */
    public function testTheReportJobAfterATakeBack(): void
    {
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Report Shop', 'unit', ['vat_code' => 'S']);
        $priced = $this->item('legacy', 0);
        $this->book('goods_in', $priced, 10, 'MAIN', null, '2.000000');
        $never = $this->item('legacy', 0);
        $rr = new ReportRefresh(self::$db);
        $rr->run(true);
        $before = self::$db->all('SELECT sku_id, in_units, in_value, first_in_on, last_sale_on FROM report_item WHERE sku_id IN (?, ?) ORDER BY sku_id', [$priced, $never]);
        $this->tbPosted($desk, $cp, [['sku_id' => $priced, 'qty' => 5, 'unit_cost' => '1.00'], ['sku_id' => $never, 'qty' => 3, 'unit_cost' => '4.00']]);
        $rr->run(true);
        $after = self::$db->all('SELECT sku_id, in_units, in_value, first_in_on, last_sale_on FROM report_item WHERE sku_id IN (?, ?) ORDER BY sku_id', [$priced, $never]);
        fwrite(STDERR, '[cw1259-tester] report_item before ' . json_encode($before) . ' after ' . json_encode($after) . "\n");
        $p = array_column($after, null, 'sku_id')[$priced];
        self::assertSame(['10', '20.000000'], [(string) $p['in_units'], (string) $p['in_value']], 'the average so far stays £2.00 a unit');
    }
}
