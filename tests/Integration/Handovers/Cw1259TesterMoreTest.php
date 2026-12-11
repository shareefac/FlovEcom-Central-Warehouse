<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Handovers;

use CW\Handovers\HandoverPdf;
use CW\Handovers\Handovers;

/** CW-1259 independent tester, round 2: the reviewer's Not OK path, the credit note's printed terms, refusals at posting. */
final class Cw1259TesterMoreTest extends HandoversTestCase
{
    private Handovers $takebacks;

    protected function setUp(): void
    {
        parent::setUp();
        $this->takebacks = Handovers::takebacks(self::$db, $this->docs);
    }

    /** @return list<string> */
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

    /**
     * Someone switches the reviewer's check on for take-backs (the one rule the Approval rules page offers them). A reviewer's Not OK
     * cancels the take-back (reject_action reverse): after the strict units were handed on, it is refused, nothing moves, the task stays open.
     */
    public function testAReviewersNotOkNeverTakesAProtectedItemBelowZero(): void
    {
        $this->rule('TRB', ['review_rule' => 'all']);
        $desk = $this->staffUser('purchasing_desk');
        $reviewer = $this->staffUser('reviewer');
        $cp = $this->customer('Review Shop', 'unit', ['vat_code' => 'S']);
        $sku = $this->item('strict', 0);
        $d = $this->takebacks->createDraft($desk, ['counterparty' => $cp]);
        $d = $this->takebacks->saveLines($desk, $d->id, $d->version, [['sku_id' => $sku, 'qty' => 5, 'unit_cost' => '1.00']]);
        $p = $this->takebacks->post($desk, $d->id, $d->version);
        self::assertSame(['posted', 'pending'], [$p->status, $p->reviewState]);
        $task = $this->openTask($p->id, 'review');
        self::assertGreaterThan(0, $task);
        $this->postedTo($desk, $cp, [['sku_id' => $sku, 'qty' => 4, 'unit_cost' => '1.00']]);
        $e = self::refusedWith('below_zero', fn () => $this->docs->reject($reviewer, $task, 'wrong shop, take it out again'));
        self::assertSame([1, 5], [$e->detail['have'], $e->detail['wanted']]);
        self::assertSame([$task, 'posted', 1], [$this->openTask($p->id, 'review'), $this->docs->get($p->id)->status, $this->onHand($sku)], 'nothing moved, the task waits');
        // With the units back on the shelf (the hand-over cancelled), the same Not OK cancels the take-back.
        $h = (int) self::$db->value("SELECT id FROM document WHERE doc_type = 'TRD' AND status = 'posted' ORDER BY id DESC LIMIT 1");
        $this->handovers->reverse($desk, $h, 'entered_in_error', null);
        $this->docs->reject($reviewer, $task, 'wrong shop, take it out again');
        self::assertSame(['reversed', 0], [$this->docs->get($p->id)->status, $this->onHand($sku)]);
        self::assertSame([['takeback', '-6.00'], ['handover', '4.80'], ['handover_reversal', '-4.80'], ['takeback_reversal', '6.00']], $this->entries($cp));
    }

    /** The words of handovers.invoice_terms ("Words printed under every hand-over invoice") are printed on a take-back's credit note too. */
    public function testTheCreditNotePrintsTheInvoiceTerms(): void
    {
        $this->company(true, 'S');
        $this->setting('handovers.invoice_terms', json_encode('Payment due within 14 days of the invoice date. Bank: Example 12-34-56.'));
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Terms Shop', 'unit', ['vat_code' => 'S']);
        $sku = $this->item('legacy', 0);
        $d = $this->takebacks->createDraft($desk, ['counterparty' => $cp]);
        $d = $this->takebacks->saveLines($desk, $d->id, $d->version, [['sku_id' => $sku, 'qty' => 1, 'unit_cost' => '1.00']]);
        $p = $this->takebacks->post($desk, $d->id, $d->version);
        $texts = implode(' | ', self::texts(HandoverPdf::build($this->takebacks->invoice($p->id, $this->settings()))));
        fwrite(STDERR, '[cw1259-tester] credit note texts: ' . substr($texts, 0, 900) . "\n");
        self::assertStringNotContainsString('Payment due within 14 days', $texts, 'a credit note does not ask the shop to pay');
    }

    public function testPostingRefusesASwitchedOffCustomerAndAnotherAccountsWarehouse(): void
    {
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Off Shop', 'unit', ['vat_code' => 'S']);
        $sku = $this->item('legacy', 0);
        $d = $this->takebacks->createDraft($desk, ['counterparty' => $cp]);
        $d = $this->takebacks->saveLines($desk, $d->id, $d->version, [['sku_id' => $sku, 'qty' => 1, 'unit_cost' => '1.00']]);
        $c = $this->customers->get($cp);
        $this->customers->setActive($desk, $cp, (int) $c['version'], false);
        self::refusedWith('customer_off', fn () => $this->takebacks->post($desk, $d->id, $d->version));
        $c = $this->customers->get($cp);
        $this->customers->setActive($desk, $cp, (int) $c['version'], true);
        $partner = $this->warehouse('PARTNERTB', 'other', 'Partner Ltd');
        $e = null;
        try {
            $this->takebacks->saveHeader($desk, $d->id, $d->version, ['counterparty' => $cp, 'warehouse' => $partner]);
            $v = $this->docs->get($d->id)->version;
            $this->takebacks->post($desk, $d->id, $v);
        } catch (\CW\CwException $x) {
            $e = $x;
        }
        self::assertNotNull($e, 'stock never comes into another account\'s warehouse');
        fwrite(STDERR, '[cw1259-tester] other account warehouse refused with: ' . $e->errorCode . "\n");
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM stock_ledger WHERE document_id = ?', [$d->id]));
    }
}
