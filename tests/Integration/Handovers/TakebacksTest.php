<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Handovers;

use CW\Admin\ConfigInvariants;
use CW\Clock;
use CW\Documents\Documents;
use CW\Handovers\HandoverInvariants;
use CW\Handovers\HandoverPdf;
use CW\Handovers\Handovers;
use CW\Profit\CostEngine;
use CW\Reports\ReportRefresh;

/**
 * CW-1259 (0101; docs/decisions.md PH22-PH30): take stock back from a shop, through the services against the real document base. The owner,
 * 11 Dec 2026: any item ("it doesnt matter which product it is"), as a buy-back ("as we bought it from them back"), the price starts at our
 * buying price and the person may change it, no approval step, and the online shops' sales and profit never change. A take-back is booked
 * once (the same form twice books nothing twice) and cancelled by a new record that takes the stock out again and puts the total back; the
 * customer's balance goes down by its gross and may go below nothing (we owe the shop), while a payment keeps its own rule; the VAT is the
 * hand-over's rule; its cancellation never takes a protected item below zero; the credit note PDF; who may do what (staff 1 and 2's job
 * lists of production); nothing but the stock, the record and the balance moves (no buying price, no sale, no profit row); the checks
 * (H1-H4 for both kinds, H2 by kind, H6) find a forged row; the migration's rows.
 */
final class TakebacksTest extends HandoversTestCase
{
    private Handovers $takebacks;

    protected function setUp(): void
    {
        parent::setUp();
        $this->takebacks = Handovers::takebacks(self::$db, $this->docs);
    }

    /** @param list<array<string, mixed>> $lines @param array<string, mixed> $header */
    private function takeback(\CW\Caller $who, int $cp, array $lines, array $header = []): \CW\Documents\Document
    {
        $d = $this->takebacks->createDraft($who, $header + ['counterparty' => $cp]);
        return $lines === [] ? $d : $this->takebacks->saveLines($who, $d->id, $d->version, $lines);
    }

    /** @param list<array<string, mixed>> $lines @param array<string, mixed> $header */
    private function takenBack(\CW\Caller $who, int $cp, array $lines, array $header = []): \CW\Documents\Document
    {
        $d = $this->takeback($who, $cp, $lines, $header);
        return $this->takebacks->post($who, $d->id, $d->version);
    }

    /** Our buying price of an item (item_cost, pounds x 10,000), as the cost job keeps it. */
    private static function buyingPrice(int $sku, int $e4): void
    {
        self::$db->exec("INSERT INTO item_cost (sku_id, unit_cost_e4, start_source, started_at, updated_at) VALUES (?, ?, 'none', '2026-11-16', '2026-11-16') AS n "
            . 'ON DUPLICATE KEY UPDATE unit_cost_e4 = n.unit_cost_e4', [$sku, $e4]);
    }

    /** @return list<string> every string a PDF draws (its compressed page streams opened; as HandoverPdfCompanyTest) */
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
                // PdfWriter prints Windows-1252 (its core fonts): back to UTF-8 to compare (£, the dash).
                $out[] = (string) iconv('Windows-1252', 'UTF-8', str_replace(['\\(', '\\)', '\\\\'], ['(', ')', '\\'], $s));
            }
        }
        return $out;
    }

    public function testAnyItemComesBackOnceTheBalanceGoesDownAndTheCancellationPutsEverythingBack(): void
    {
        $handed = $this->item('strict', 20);
        $never = self::makeSku('Never handed over 10ml'); // never in this warehouse, never handed to anyone: any item comes back
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Unit 6', 'unit', ['vat_code' => 'S']);
        $this->postedTo($desk, $cp, [['sku_id' => $handed, 'qty' => 4, 'unit_cost' => '2.50']]); // 10.00 + 2.00 = 12.00 owed
        self::assertSame('12.00', $this->balances->balance($cp));
        $d = $this->takeback($desk, $cp, [['sku_id' => $handed, 'qty' => 6, 'unit_cost' => '2.50'], ['sku_id' => $never, 'qty' => 3, 'unit_cost' => '1.333']],
            ['external_ref' => 'Unit 6 back 1']);
        self::assertSame(['TRB', 'draft', 0], [$d->docType, $d->status, (int) self::$db->value('SELECT COUNT(*) FROM stock_ledger WHERE document_id = ?', [$d->id])]);
        $posted = $this->takebacks->post($desk, $d->id, $d->version);
        self::assertSame(['posted', 'TRB-000001', 'not_required'], [$posted->status, $posted->number, $posted->reviewState], 'no approval and no check by default');
        // The same form sent again (a double tap, the back button): refused, nothing booked twice.
        self::assertSame(409, self::refusedWith('not_draft', fn () => $this->takebacks->post($desk, $d->id, $d->version))->httpStatus);
        self::assertSame([['MAIN', 'trade_buyback', 6, null], ['MAIN', 'trade_buyback', 3, null]], $this->ledgerOf($posted->id), 'in, no cost of its own');
        self::assertSame([22, 3], [$this->onHand($handed), $this->onHand($never)]);
        // 6 x 2.50 = 15.00; 3 x 1.333 = 3.999 -> 4.00; net 19.00, VAT 20% 3.80, gross 22.80: the balance goes DOWN by it, below nothing.
        self::assertSame(['S', '20.00', 'GBP', '19.00', '3.80', '22.80'], array_values(array_map('strval', (array) self::$db->one(
            'SELECT vat_code, vat_rate, currency, net_amount, vat_amount, gross_amount FROM handover WHERE document_id = ?', [$posted->id]))));
        self::assertSame([['handover', '12.00'], ['takeback', '-22.80']], $this->entries($cp));
        self::assertSame('-10.80', $this->balances->balance($cp), 'below nothing: we owe the shop 10.80');
        self::assertSame([[$handed, '2.500000']], array_map(static fn (array $r): array => [(int) $r['sku_id'], (string) $r['unit_price']],
            self::$db->all('SELECT sku_id, unit_price FROM counterparty_price WHERE counterparty_id = ?', [$cp])), 'a take-back remembers no price: the hand-over\'s stays');
        self::assertSame('Unit 6', json_decode((string) self::$db->value('SELECT buyer_snapshot FROM handover WHERE document_id = ?', [$posted->id]), true)['name']);
        // Each list keeps its own kind.
        self::assertSame([$posted->id], array_map(static fn (array $r): int => (int) $r['id'], $this->takebacks->list([])));
        self::assertNotContains($posted->id, array_map(static fn (array $r): int => (int) $r['id'], $this->handovers->list([])));
        self::assertNull($this->handovers->record($posted->id), 'a take-back is not a hand-over');
        self::refusedWith('not_handover', fn () => $this->handovers->reverse($desk, $posted->id, 'entered_in_error', null));
        self::assertSame(1, (int) array_column($this->customers->list([]), 'handovers', 'id')[$cp], 'the customer list counts its hand-overs only');

        $rev = $this->takebacks->reverse($desk, $posted->id, 'entered_in_error', null);
        self::assertSame(['posted', 'TRB-000002', $posted->id], [$rev->status, $rev->number, $rev->reversesId]);
        self::assertSame('reversed', $this->docs->get($posted->id)->status);
        self::assertSame([['MAIN', 'trade_buyback', -6, null], ['MAIN', 'trade_buyback', -3, null]], $this->ledgerOf($rev->id));
        self::assertSame([16, 0], [$this->onHand($handed), $this->onHand($never)]);
        self::assertSame([['handover', '12.00'], ['takeback', '-22.80'], ['takeback_reversal', '22.80']], $this->entries($cp));
        self::assertSame('12.00', $this->balances->balance($cp));
        self::assertSame(['-19.00', '-3.80', '-22.80', $cp], array_map(static fn (mixed $v): mixed => is_int($v) ? $v : (string) $v, array_values((array) self::$db->one(
            'SELECT net_amount, vat_amount, gross_amount, counterparty_id FROM handover WHERE document_id = ?', [$rev->id]))));
        self::refusedWith('not_reversible', fn () => $this->takebacks->reverse($desk, $posted->id, 'entered_in_error', null));
        self::assertSame([], HandoverInvariants::check(self::$db));
        // A copy: the same customer, lines and prices in a new draft.
        $copy = $this->takebacks->copy($desk, $posted->id);
        self::assertSame(['TRB', 'draft', 2], [$copy->docType, $copy->status, count($this->docs->lines($copy->id))]);
        self::assertSame(['takeback.create', 'takeback.copy'], array_map('strval', self::$db->column(
            "SELECT action FROM audit_log WHERE entity_type = 'document' AND entity_id = ? AND action LIKE 'takeback.%' ORDER BY id", [(string) $copy->id])));
    }

    public function testThePriceStartsAtOurBuyingPriceAndThePersonMayChangeIt(): void
    {
        $priced = $this->item('legacy', 5);
        $hinted = $this->item('legacy', 5);
        $free = $this->item('legacy', 5);
        $unknown = $this->item('legacy', 5);
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Ashton Vapes', 'unit', ['vat_code' => 'Z']);
        self::buyingPrice($priced, 12345);   // £1.2345, the price Stock value and Real profit use
        self::buyingPrice($free, 0);         // free stock: £0 is a price
        $this->posted('in', $this->staffUser('stock_controller'), ['reason_code' => 'found'], [['sku_id' => $hinted, 'qty' => 4, 'unit_cost' => '1.50']]); // the cost hint
        // The customer paid £3.10 for $priced on a hand-over: a take-back never takes that (a price we pay is ours: the buying price).
        $this->postedTo($desk, $cp, [['sku_id' => $priced, 'qty' => 1, 'unit_cost' => '3.10']]);
        $d = $this->takeback($desk, $cp, []);
        $r = $this->takebacks->addLine($desk, $d->id, $d->version, (string) $priced, 2, null, $this->settings());
        self::assertSame(['added', '1.234500', 'buying_price', 1], [$r['status'], $r['price'], $r['price_from'], $r['line_no']]);
        $r = $this->takebacks->addItem($desk, $d->id, $r['document']->version, $hinted, 1, null, $this->settings());
        self::assertSame(['1.500000', 'cost'], [$r['price'], $r['price_from']], 'no buying price: the hand-over\'s cost hint');
        $r = $this->takebacks->addItem($desk, $d->id, $r['document']->version, $free, 1, null, $this->settings());
        self::assertSame(['0.000000', 'buying_price'], [$r['price'], $r['price_from']]);
        $r = $this->takebacks->addItem($desk, $d->id, $r['document']->version, $unknown, 1, null, $this->settings());
        self::assertSame([null, 'none'], [$r['price'], $r['price_from']]);
        self::refusedWith('price_required', fn () => $this->takebacks->post($desk, $d->id, $r['document']->version));
        $r = $this->takebacks->addItem($desk, $d->id, $r['document']->version, $priced, 1, '0.99', $this->settings());
        self::assertSame(['added', '0.990000', 'typed', 5], [$r['status'], $r['price'], $r['price_from'], $r['line_no']], 'a typed price is its own line');
        // The page shows our buying price beside each line, never the customer's remembered price.
        $shown = array_column($this->takebacks->lines($d->id), null, 'line_no');
        self::assertSame(['1.234500', null], [$shown[1]['buying'], $shown[1]['remembered']]);
        self::assertNull($shown[4]['buying']);
        // The person changes the prices (a worn box at £1.00, the unknown one at £2) and makes it final at those prices.
        $lines = array_map(static fn (array $l): array => ['sku_id' => (int) $l['sku_id'], 'qty' => (int) $l['qty'], 'unit_cost' => $l['unit_cost']], $this->docs->lines($d->id));
        $lines[0]['unit_cost'] = '1.00';
        $lines[3]['unit_cost'] = '2';
        $saved = $this->takebacks->saveLines($desk, $d->id, $r['document']->version, $lines);
        self::refusedWith('version_conflict', fn () => $this->takebacks->saveLines($desk, $d->id, $r['document']->version, $lines), 'a form drawn before the save');
        $p = $this->takebacks->post($desk, $d->id, $saved->version);
        // 2 x 1.00 + 1 x 1.50 + 1 x 0 + 1 x 2.00 + 1 x 0.99 = 6.49, VAT Z 0%.
        self::assertSame(['Z', '6.49', '0.00', '6.49'], array_values(array_map('strval', (array) self::$db->one(
            'SELECT vat_code, net_amount, vat_amount, gross_amount FROM handover WHERE document_id = ?', [$p->id]))));
        self::assertSame(['3.100000'], array_values($this->customers->lastPrices($cp, [$priced])), 'the remembered hand-over price stays');
    }

    public function testTheVatFollowsTheHandoversRule(): void
    {
        $sku = $this->item('legacy', 0);
        $desk = $this->staffUser('purchasing_desk');
        $plain = $this->customer('Plain Shop Ltd');
        $line = [['sku_id' => $sku, 'qty' => 3, 'unit_cost' => '3.333']];
        $d = $this->takeback($desk, $plain, $line);
        self::refusedWith('vat_code_required', fn () => $this->takebacks->post($desk, $d->id, $d->version));
        $this->company(false, 'S');
        $p = $this->takebacks->post($desk, $d->id, $d->version);
        // 3 x 3.333 = 9.999 -> 10.00; VAT once on the net: 2.00.
        self::assertSame(['S', '10.00', '2.00', '12.00'], array_values(array_map('strval', (array) self::$db->one(
            'SELECT vat_code, net_amount, vat_amount, gross_amount FROM handover WHERE document_id = ?', [$p->id]))));
        $p = $this->takenBack($desk, $plain, $line, ['vat_code' => 'R']);
        self::assertSame(['R', '0.50', '10.50'], array_values(array_map('strval', (array) self::$db->one('SELECT vat_code, vat_amount, gross_amount FROM handover WHERE document_id = ?', [$p->id]))));
        $this->company(false, '', ['vat_registered' => 'no', 'vat_number' => '']);
        $p = $this->takenBack($desk, $plain, $line);
        self::assertSame([null, '0.00', '10.00'], array_values(array_map(static fn (mixed $v): ?string => $v === null ? null : (string) $v, (array) self::$db->one(
            'SELECT vat_code, vat_amount, gross_amount FROM handover WHERE document_id = ?', [$p->id]))));
        self::assertSame('-32.50', $this->balances->balance($plain), 'three take-backs: 12.00 + 10.50 + 10.00 off');
    }

    public function testABalanceBelowNothingIsACreditAndPaymentsKeepTheirOwnRule(): void
    {
        $sku = $this->item('legacy', 50);
        $desk = $this->staffUser('purchasing_desk');
        $a = $this->customer('Unit 7', 'unit', ['vat_code' => 'S']);
        $this->postedTo($desk, $a, [['sku_id' => $sku, 'qty' => 4, 'unit_cost' => '2.50']]);    // +12.00
        $this->takenBack($desk, $a, [['sku_id' => $sku, 'qty' => 6, 'unit_cost' => '2.50']]); // -18.00
        self::assertSame('-6.00', $this->balances->balance($a));
        // handovers.allow_overpayment is about payments received: off, nothing can be paid on a credit.
        $e = self::refusedWith('nothing_owed', fn () => $this->balances->recordPayment($desk, $a, '1.00', '2026-12-01', 'BACS 1', null, $this->settings()));
        self::assertSame(['-6.00', 409], [$e->detail['balance'], $e->httpStatus]);
        // A hand-over after it: the credit is used first, the payment rule counts the whole balance.
        $this->postedTo($desk, $a, [['sku_id' => $sku, 'qty' => 2, 'unit_cost' => '5.00']]);    // +12.00 -> 6.00
        self::refusedWith('more_than_owed', fn () => $this->balances->recordPayment($desk, $a, '7.00', '2026-12-01', 'BACS 2', null, $this->settings()));
        self::assertSame('0.00', $this->balances->recordPayment($desk, $a, '6.00', '2026-12-01', 'BACS 3', null, $this->settings())['balance']);
        $this->setting('handovers.allow_overpayment', 'true');
        self::assertSame('-1.00', $this->balances->recordPayment($desk, $a, '1.00', '2026-12-02', 'BACS 4', 'paid twice', $this->settings())['balance']);
        $row = array_column($this->balances->balances(), null, 'id')[$a];
        self::assertSame(['-1.00', 2, 1], [$row['balance'], $row['handovers'], $row['takebacks']]);
        self::assertSame(['takeback', 'Take-back %s'], [$this->balances->entries($a)[3]['kind'], \CW\Ui\Words::BALANCE_KIND['takeback']]);
    }

    public function testItsCancellationNeverTakesAProtectedItemBelowZero(): void
    {
        $strict = $this->item('strict', 0);
        $legacy = $this->item('legacy', 0);
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Unit 6', 'unit', ['vat_code' => 'S']);
        $tb = $this->takenBack($desk, $cp, [['sku_id' => $strict, 'qty' => 5, 'unit_cost' => '1.00'], ['sku_id' => $legacy, 'qty' => 2, 'unit_cost' => '1.00']]);
        $this->postedTo($desk, $cp, [['sku_id' => $strict, 'qty' => 4, 'unit_cost' => '1.00'], ['sku_id' => $legacy, 'qty' => 2, 'unit_cost' => '1.00']]);
        self::assertSame([1, 0], [$this->onHand($strict), $this->onHand($legacy)]);
        $e = self::refusedWith('below_zero', fn () => $this->takebacks->reverse($desk, $tb->id, 'entered_in_error', null));
        self::assertSame([1, 1, 5], [$e->detail['line'], $e->detail['have'], $e->detail['wanted']]);
        self::assertSame(['posted', 1, 2], [$this->docs->get($tb->id)->status, $this->onHand($strict), count($this->entries($cp))], 'nothing moved');
        // Whichever way it is cancelled: the records' page cancels through the document base itself (the handler refuses it there).
        self::refusedWith('below_zero', fn () => $this->docs->reverse($desk, $tb->id, 'entered_in_error', null));
        self::assertSame([0, 1], [(int) self::$db->value('SELECT COUNT(*) FROM document WHERE reverses_id = ?', [$tb->id]), $this->onHand($strict)]);
        // An unprotected (legacy) item is not held to it, as on a stock out: a take-back of only legacy units is cancelled into minus.
        $only = $this->takenBack($desk, $cp, [['sku_id' => $legacy, 'qty' => 3, 'unit_cost' => '1.00']]);
        $this->postedTo($desk, $cp, [['sku_id' => $legacy, 'qty' => 3, 'unit_cost' => '1.00']]);
        self::assertSame('posted', $this->takebacks->reverse($desk, $only->id, 'entered_in_error', null)->status);
        self::assertSame(-3, $this->onHand($legacy));
    }

    /**
     * Under the locks: another person's hand-over takes the units while the cancellation is on its way (its record and header written, the
     * balances not locked yet); the check reads the balances it locks, after that hand-over, and refuses.
     */
    public function testItsCancellationIsCheckedAgainOnTheBalancesItHolds(): void
    {
        $strict = $this->item('strict', 0);
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Unit 7', 'unit', ['vat_code' => 'S']);
        $tb = $this->takenBack($desk, $cp, [['sku_id' => $strict, 'qty' => 5, 'unit_cost' => '1.00']]);
        $out = $this->draftTo($desk, $cp, [['sku_id' => $strict, 'qty' => 1, 'unit_cost' => '1.00']]);
        $conn = \CW\Tests\Support\TestDb::connect();
        $conn->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\CW\Tests\Support\HookedStatement::class, []]);
        $svc = Handovers::takebacks($conn, new Documents($conn, \CW\Documents\DocumentHandlers::all($conn)));
        // The cancellation's header is written before its balances are locked (5 on the shelf when it started, 5 leave: fine then).
        \CW\Tests\Support\HookedStatement::$before = ['INSERT INTO handover (document_id, counterparty_id, vat_code, vat_rate' => function () use ($desk, $out): void {
            $this->handovers->post($desk, $out->id, $out->version); // another person hands one over meanwhile: 4 left
        }];
        try {
            $e = self::refusedWith('below_zero', fn () => $svc->reverse($desk, $tb->id, 'entered_in_error', null));
        } finally {
            \CW\Tests\Support\HookedStatement::$before = [];
        }
        self::assertSame([1, 4, 5], [$e->detail['line'], $e->detail['have'], $e->detail['wanted']]);
        self::assertSame(['posted', 'posted', 4], [$this->docs->get($tb->id)->status, $this->docs->get($out->id)->status, $this->onHand($strict)],
            'the cancellation rolled back whole; the hand-over stands');
        self::assertSame([['takeback', '-6.00'], ['handover', '1.20']], $this->entries($cp));
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM document WHERE reverses_id = ?", [$tb->id]));
    }

    public function testTheCreditNotePrintsAsTheInvoiceDoes(): void
    {
        $sku = $this->item('legacy', 0, 'Zeta liquid 10ml');
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Electrofag Ltd', 'sister');
        $this->company(false, 'S');
        $draft = $this->takeback($desk, $cp, [['sku_id' => $sku, 'qty' => 2, 'unit_cost' => '4.00']]);
        self::assertSame(409, self::refusedWith('company_not_confirmed', fn () => $this->takebacks->invoice($draft->id, $this->settings()))->httpStatus);
        $this->company(true, 'S');
        $p = $this->takenBack($desk, $cp, [['sku_id' => $sku, 'qty' => 2, 'unit_cost' => '4.00']]);
        $inv = $this->takebacks->invoice($p->id, $this->settings());
        self::assertSame([false, 'S', '9.60', 'Electrofag Ltd'], [$inv['banner'], $inv['vat_code'], $inv['totals']['gross'], $inv['buyer']['name']]);
        $texts = self::texts(HandoverPdf::build($inv));
        foreach (['Credit note', 'TRB-000001', 'Example Vapes Ltd', 'Electrofag Ltd', 'Zeta liquid 10ml', '£9.60'] as $shown) {
            self::assertTrue((bool) array_filter($texts, static fn (string $t): bool => str_contains($t, $shown)), "{$shown} on the credit note");
        }
        self::assertFalse((bool) array_filter($texts, static fn (string $t): bool => str_contains($t, 'Invoice')), 'it is not called an invoice');
        $draftTexts = self::texts(HandoverPdf::build($this->takebacks->invoice($draft->id, $this->settings())));
        self::assertContains('DRAFT — NOT A CREDIT NOTE', $draftTexts);
        $rev = $this->takebacks->reverse($desk, $p->id, 'entered_in_error', null);
        self::refusedWith('no_invoice', fn () => $this->takebacks->invoice($rev->id, $this->settings()));
        self::refusedWith('not_handover', fn () => $this->handovers->invoice($p->id, $this->settings()), 'the hand-overs\' service never prints a take-back');
    }

    public function testWhoMayDoWhatStaffOneAndTwoIncluded(): void
    {
        $cp = $this->customer('Trade One');
        foreach (['buyer' => 'role_not_allowed', 'stock_controller' => 'role_not_allowed', 'reviewer' => 'role_not_allowed', 'goods_in' => 'role_not_allowed',
            'admin' => 'admin_cannot_post'] as $role => $code) {
            self::refusedWith($code, fn () => $this->takebacks->createDraft($this->staffUser($role), ['counterparty' => $cp]));
        }
        self::refusedWith('staff_required', fn () => $this->takebacks->createDraft(\CW\Caller::system('test'), ['counterparty' => $cp]));
        foreach (['purchasing_desk', 'purchasing_manager'] as $role) {
            self::assertSame('draft', $this->takebacks->createDraft($this->staffUser($role), ['counterparty' => $cp])->status, $role);
        }
        // Staff 1 and staff 2's jobs on production (read 11 Dec 2026): both hold purchasing_manager, so both keep take-backs (lesson 21).
        $one = ['mapping_lead', 'purchasing_manager', 'stock_controller', 'reviewer', 'accountant', 'people_manager', 'finance', 'delivery_bills', 'expenses'];
        $two = ['viewer', 'mapper', 'mapping_lead', 'warehouse', 'manager', 'buyer', 'purchasing_manager', 'goods_in', 'purchasing_desk', 'stock_controller', 'reviewer',
            'accountant', 'auditor', 'people_manager', 'finance', 'delivery_bills', 'expenses'];
        self::assertTrue(Documents::mayPost($one, 'TRB'));
        self::assertTrue(Documents::mayPost($two, 'TRB'));
        self::assertSame(Documents::mayPost($one, 'TRD'), Documents::mayPost($one, 'TRB'), 'the same jobs as hand-overs');
        // A draft is changed by anyone who keeps take-backs, never by someone who does not.
        $desk = $this->staffUser('purchasing_desk');
        $d = $this->takebacks->createDraft($desk, ['counterparty' => $cp]);
        $d = $this->takebacks->saveLines($this->staffUser('purchasing_manager'), $d->id, $d->version, []);
        self::assertSame([2, $desk->staffUserId], [$d->version, $d->createdBy]);
        self::refusedWith('role_not_allowed', fn () => $this->takebacks->saveLines($this->staffUser('buyer'), $d->id, $d->version, []));
        // The hand-overs' service never touches a take-back's draft, nor the other way round.
        self::refusedWith('not_handover', fn () => $this->handovers->saveLines($desk, $d->id, $d->version, []));
        $h = $this->handovers->createDraft($desk, ['counterparty' => $cp]);
        self::refusedWith('not_handover', fn () => $this->takebacks->saveLines($desk, $h->id, $h->version, []));
    }

    /**
     * The owner: "it must not change the online shops' sales or profit". A take-back and its cancellation write the record, its header, the
     * balance entries and the stock (ledger, balances, the value order, the websites' feed) and nothing else; the cost job, run after it, reads
     * nothing of it (it reads deliveries only), so the buying price stays; it is not a sale for the reports.
     */
    public function testNoBuyingPriceSaleOrProfitMoves(): void
    {
        $this->site('vapeandgo', 'live');
        $sku = $this->item('legacy', 10);
        $engine = new CostEngine(self::$db, static fn (): \DateTimeImmutable => Clock::now()->modify('+' . (CostEngine::LAG_SECONDS + 60) . ' seconds'));
        $engine->seed($engine->plan("item_code\twarehouse\tactual_qty\tvaluation_rate\tstock_value\n", 'vapeandgo')['prices'], Clock::db(Clock::now()->modify('-1 hour')));
        self::$db->exec('UPDATE item_cost SET unit_cost_e4 = 20000 WHERE sku_id = ?', [$sku]);
        self::$db->exec("UPDATE item_cost_event SET new_cost_e4 = 20000 WHERE sku_id = ? AND kind = 'start'", [$sku]);
        $engine->run();
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Unit 6', 'unit', ['vat_code' => 'S']);
        $before = $this->checksums();
        // 10 come back at £1.50 (the person lowered it from £2.00): a delivery at that price would make (10 x 2 + 10 x 1.5) / 20 = £1.75.
        $tb = $this->takenBack($desk, $cp, [['sku_id' => $sku, 'qty' => 10, 'unit_cost' => '1.50']]);
        $this->takebacks->reverse($desk, $this->takenBack($desk, $cp, [['sku_id' => $sku, 'qty' => 2, 'unit_cost' => '2.00']])->id, 'entered_in_error', null);
        $changed = array_keys(array_diff_assoc($this->checksums(), $before));
        sort($changed);
        // The record (document, its lines, its write-once posting, its number, its header), the balance entries, the audit rows, and the stock:
        // the ledger, the balances, the value order and the websites' feed (stock_change, feed_clock).
        $allowed = ['audit_log', 'counterparty_entry', 'document', 'document_line', 'document_posting', 'feed_clock', 'handover', 'number_series',
            'stock_balance', 'stock_change', 'stock_ledger', 'stock_value_clock', 'stock_value_seq'];
        self::assertSame([], array_values(array_diff($changed, $allowed)), 'only the record, the balance and the stock change: ' . implode(', ', $changed));
        foreach ($changed as $t) {
            self::assertDoesNotMatchRegularExpression('/^(profit|item_cost|owner_day|sale|report|reservation|order|channel_order)/', $t, "{$t}: no sale or profit row");
        }
        $r = $engine->run();
        self::assertSame(20000, (int) self::$db->value('SELECT unit_cost_e4 FROM item_cost WHERE sku_id = ?', [$sku]), 'the buying price stays £2.00, not £1.75');
        self::assertSame(['start'], array_map('strval', self::$db->column('SELECT kind FROM item_cost_event WHERE sku_id = ? ORDER BY id', [$sku])), 'the cost job read nothing of it');
        self::assertSame(0, (int) ($r['events'] ?? 0));
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM stock_ledger WHERE document_id = ? AND (unit_cost IS NOT NULL OR cost_source IS NOT NULL OR movement_type <> 'trade_buyback')",
            [$tb->id]));
        self::assertNotContains('trade_buyback', ReportRefresh::SALE_MOVES, 'not a sale for the reports');
    }

    /** @return array<string, string> table => its checksum now */
    private function checksums(): array
    {
        $tables = array_map('strval', self::$db->column("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY 1"));
        $out = [];
        foreach (array_chunk($tables, 50) as $chunk) {
            foreach (self::$db->all('CHECKSUM TABLE ' . implode(', ', array_map(static fn (string $t): string => '`' . $t . '`', $chunk))) as $r) {
                $out[(string) substr((string) $r['Table'], strpos((string) $r['Table'], '.') + 1)] = (string) $r['Checksum'];
            }
        }
        return $out;
    }

    public function testTheChecksFindForgedRows(): void
    {
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Forged Ltd', 'trade', ['vat_code' => 'S']);
        $sku = $this->item('legacy', 0);
        $d = $this->takebacks->createDraft($desk, ['counterparty' => $cp]);
        $p = $this->takenBack($desk, $cp, [['sku_id' => $sku, 'qty' => 2, 'unit_cost' => '1.00']]);
        self::assertSame([], HandoverInvariants::check(self::$db));
        // H1: an entry on a draft take-back.
        $id = self::$db->insert("INSERT INTO counterparty_entry (counterparty_id, kind, amount, document_id, created_actor) VALUES (?, 'takeback', -5.00, ?, 'test')", [$cp, $d->id]);
        self::assertStringContainsString('take-back draft #' . $d->id . ' is draft but has sums or entries', implode(' | ', HandoverInvariants::check(self::$db)));
        self::$db->exec('DELETE FROM counterparty_entry WHERE id = ?', [$id]);
        // H1: the entry of a final take-back with another amount than its gross (its sign is the CHECK's: a + one is refused by MySQL).
        self::$db->exec("UPDATE counterparty_entry SET amount = -1.00 WHERE document_id = ? AND kind = 'takeback'", [$p->id]);
        self::assertStringContainsString("take-back {$p->number}: 1 entries", implode(' | ', HandoverInvariants::check(self::$db)));
        self::$db->exec("UPDATE counterparty_entry SET amount = -2.40 WHERE document_id = ? AND kind = 'takeback'", [$p->id]);
        // H2: a hand-over's kind of entry on a take-back.
        self::$db->exec("UPDATE counterparty_entry SET kind = 'handover', amount = 2.40 WHERE document_id = ?", [$p->id]);
        self::assertStringContainsString('(handover) names ' . $p->number . ', not a final hand-over', implode(' | ', HandoverInvariants::check(self::$db)));
        self::$db->exec("UPDATE counterparty_entry SET kind = 'takeback', amount = -2.40 WHERE document_id = ?", [$p->id]);
        // H3: sums that are not its lines'.
        self::$db->exec('UPDATE handover SET net_amount = 3.00 WHERE document_id = ?', [$p->id]);
        self::assertStringContainsString("take-back {$p->number}: sums 3.00", implode(' | ', HandoverInvariants::check(self::$db)));
        self::$db->exec('UPDATE handover SET net_amount = 2.00 WHERE document_id = ?', [$p->id]);
        // H4 / H6: a buy-back row of another kind's record, a take-back booking another word.
        self::$db->exec("UPDATE stock_ledger SET movement_type = 'adjustment' WHERE document_id = ? ORDER BY id LIMIT 1", [$p->id]);
        self::assertStringContainsString("take-back {$p->number}: ledger row", implode(' | ', HandoverInvariants::check(self::$db)));
        self::$db->exec("UPDATE stock_ledger SET movement_type = 'trade_buyback' WHERE document_id = ?", [$p->id]);
        $h = $this->postedTo($desk, $cp, [['sku_id' => $sku, 'qty' => 1, 'unit_cost' => '1.00']]);
        self::$db->exec("UPDATE stock_ledger SET movement_type = 'trade_buyback' WHERE document_id = ?", [$h->id]);
        self::assertStringContainsString('books a buy-back outside a take-back', implode(' | ', HandoverInvariants::check(self::$db)));
        self::$db->exec("UPDATE stock_ledger SET movement_type = 'trade_sale' WHERE document_id = ?", [$h->id]);
        self::assertSame([], HandoverInvariants::check(self::$db));
    }

    public function testTheMigrationAddsTheKindItsRuleAndWhoKeepsIt(): void
    {
        $t = (array) self::$db->one("SELECT prefix, name, review_rule, approval_rule, size_approval, size_units, size_value, reject_action FROM document_type WHERE code = 'TRB'");
        self::assertSame(['TRB', 'Take-back from a shop', 'none', 'none', 0, 500, 2000, 'reverse'], [(string) $t['prefix'], (string) $t['name'], (string) $t['review_rule'],
            (string) $t['approval_rule'], (int) $t['size_approval'], (int) $t['size_units'], (int) $t['size_value'], (string) $t['reject_action']]);
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM number_series WHERE prefix = 'TRB'"));
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM config_change WHERE subject_type = 'document_rule' AND subject_key = 'TRB' AND action = 'baseline'"));
        self::assertSame((string) self::$db->value("SELECT roles FROM role_permission WHERE permission = 'doc.TRD.post'"),
            (string) self::$db->value("SELECT roles FROM role_permission WHERE permission = 'doc.TRB.post'"), 'the jobs that keep hand-overs');
        self::assertSame(implode(',', \CW\Auth\Permissions::ordered(\CW\Auth\Permissions::MAP['doc.TRB.post'])),
            (string) self::$db->value("SELECT roles FROM role_permission WHERE permission = 'doc.TRB.post'"));
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM config_change WHERE subject_type = 'permission' AND subject_key = 'doc.TRB.post' AND action = 'baseline'"));
        self::assertSame("enum('handover','handover_reversal','payment','payment_reversal','takeback','takeback_reversal')", (string) self::$db->value(
            "SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'counterparty_entry' AND COLUMN_NAME = 'kind'"));
        self::assertSame([], ConfigInvariants::check(self::$db), 'K1-K4 hold with the new rows');
        // The CHECKs: a take-back's entry is never above nothing, its cancellation's never below, and each names its record.
        $cp = $this->customer('Check Ltd');
        $doc = $this->takebacks->createDraft($this->staffUser('purchasing_desk'), ['counterparty' => $cp]);
        foreach ([["'takeback'", '1.00', $doc->id], ["'takeback_reversal'", '-1.00', $doc->id], ["'takeback'", '-1.00', null]] as [$kind, $amount, $docId]) {
            try {
                self::$db->exec("INSERT INTO counterparty_entry (counterparty_id, kind, amount, document_id, created_actor) VALUES (?, {$kind}, ?, ?, 'test')", [$cp, $amount, $docId]);
                self::fail("{$kind} {$amount} was accepted");
            } catch (\PDOException $e) {
                self::assertSame(3819, \CW\Db::driverCode($e), $e->getMessage());
            }
        }
    }
}
