<?php

declare(strict_types=1);

namespace CW\Tests\Integration\UiKernel;

use CW\Db;
use CW\Documents\DocumentHandlers;
use CW\Documents\Documents;
use CW\Handovers\Handovers;
use CW\Tests\Support\KernelBrowser;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\UiResponse;
use CW\Ui\Words;

/**
 * CW-1259 independent tester, through the real /ui kernel: route guards across the two kinds, a job that keeps hand-overs but not
 * take-backs, double cancel / double stop, the records' page cancel, and the balances' figures with a credit.
 */
final class Cw1259TesterScreensTest extends KernelUiTestCase
{
    private const TRB = '/ui/stock/handovers/takeback';
    private const TRD = '/ui/stock/handovers';

    protected function handlers(Db $db): array
    {
        return DocumentHandlers::all($db);
    }

    private function customer(string $name, string $vat = 'S'): int
    {
        return (int) self::$db->insert("INSERT INTO counterparty (kind, name, vat_code, created_actor) VALUES ('unit', ?, ?, 'test')", [$name, $vat]);
    }

    private function docs(): Documents
    {
        return new Documents(self::$db, DocumentHandlers::all(self::$db));
    }

    /** @param array<string, string> $over */
    private function submit(KernelBrowser $web, string $page, string $action, array $over = []): UiResponse
    {
        $p = $web->get($page);
        self::assertSame(200, $p->status, $p->describe());
        $form = $p->form($action, true);
        self::assertNotSame([], $form, "no {$action} form on {$page}");
        return $web->post($action, $over + $form);
    }

    /** @return array<string, mixed> the record's state that a refused action must leave as it was */
    private static function state(int $id): array
    {
        return [
            'doc' => self::$db->one('SELECT status, version, number, updated_at FROM document WHERE id = ?', [$id]),
            'lines' => self::$db->all('SELECT line_no, sku_id, qty, unit_cost FROM document_line WHERE document_id = ? ORDER BY line_no', [$id]),
            'header' => self::$db->one('SELECT counterparty_id, vat_code, gross_amount FROM handover WHERE document_id = ?', [$id]),
            'docs' => (int) self::$db->value('SELECT COUNT(*) FROM document'),
            'ledger' => (int) self::$db->value('SELECT COUNT(*) FROM stock_ledger'),
            'entries' => (int) self::$db->value('SELECT COUNT(*) FROM counterparty_entry'),
        ];
    }

    public function testEveryActionOfOneKindFindsNothingOnTheOtherKindsRecord(): void
    {
        $sku = $this->item('legacy', 5, 'Cross item');
        $cp = $this->customer('Cross Shop');
        $desk = $this->staffUser('purchasing_desk');
        $docs = $this->docs();
        $trbDraft = Handovers::takebacks(self::$db, $docs)->createDraft($desk, ['counterparty' => $cp]);
        $trbDraft = Handovers::takebacks(self::$db, $docs)->saveLines($desk, $trbDraft->id, $trbDraft->version, [['sku_id' => $sku, 'qty' => 1, 'unit_cost' => '1.00']]);
        $trbFinal = Handovers::takebacks(self::$db, $docs)->createDraft($desk, ['counterparty' => $cp]);
        $trbFinal = Handovers::takebacks(self::$db, $docs)->saveLines($desk, $trbFinal->id, $trbFinal->version, [['sku_id' => $sku, 'qty' => 1, 'unit_cost' => '1.00']]);
        $trbFinal = Handovers::takebacks(self::$db, $docs)->post($desk, $trbFinal->id, $trbFinal->version);
        $trdDraft = (new Handovers(self::$db, $docs))->createDraft($desk, ['counterparty' => $cp]);
        $trdDraft = (new Handovers(self::$db, $docs))->saveLines($desk, $trdDraft->id, $trdDraft->version, [['sku_id' => $sku, 'qty' => 1, 'unit_cost' => '1.00']]);
        $trdFinal = (new Handovers(self::$db, $docs))->createDraft($desk, ['counterparty' => $cp]);
        $trdFinal = (new Handovers(self::$db, $docs))->saveLines($desk, $trdFinal->id, $trdFinal->version, [['sku_id' => $sku, 'qty' => 1, 'unit_cost' => '1.00']]);
        $trdFinal = (new Handovers(self::$db, $docs))->post($desk, $trdFinal->id, $trdFinal->version);
        $web = $this->signIn($this->uiUser(['purchasing_desk']));
        $token = $this->token($web);
        $seen = [];
        foreach ([[self::TRD, $trbDraft], [self::TRD, $trbFinal], [self::TRB, $trdDraft], [self::TRB, $trdFinal]] as [$base, $doc]) {
            $before = self::state($doc->id);
            self::assertSame(404, $web->get($base . '/' . $doc->id)->status, "GET {$base}/{$doc->id}");
            self::assertSame(404, $web->get($base . '/' . $doc->id . '/pdf')->status, "GET pdf {$base}/{$doc->id}");
            foreach (['details', 'lines', 'add', 'post', 'cancel', 'reverse', 'copy'] as $action) {
                $r = $web->post($base . '/' . $doc->id . '/' . $action, ['csrf' => $token, 'version' => (string) $doc->version, 'counterparty' => (string) $cp,
                    'action' => 'post', 'q' => 'CW-' . $sku, 'qty' => '1', 'price' => '1.00', 'reason' => 'not mine to stop', 'reason_code' => 'entered_in_error',
                    'line_count' => '1', 'u_1' => '9', 'p_1' => '9.99']);
                $seen["{$base}/{$doc->docType}-{$doc->status}/{$action}"] = $r->status;
            }
            self::assertSame($before, self::state($doc->id), "{$base} on {$doc->docType} {$doc->status}: nothing changed");
        }
        $bad = array_filter($seen, static fn (int $s): bool => $s !== 404);
        self::assertSame([], $bad, 'every cross-kind action is "not found" (others: ' . json_encode($bad) . ')');
    }

    /** The owner takes a job off doc.TRB.post on the Roles page: that job keeps hand-overs and only reads take-backs. */
    public function testAJobThatKeepsHandOversButNotTakeBacks(): void
    {
        $saved = (string) self::$db->value("SELECT roles FROM role_permission WHERE permission = 'doc.TRB.post'");
        self::$db->exec("UPDATE role_permission SET roles = 'purchasing_manager' WHERE permission = 'doc.TRB.post'");
        try {
            $sku = $this->item('legacy', 5, 'Job item');
            $cp = $this->customer('Job Shop');
            $mgr = $this->staffUser('purchasing_manager');
            $tb = Handovers::takebacks(self::$db, $this->docs())->createDraft($mgr, ['counterparty' => $cp]);
            $desk = $this->signIn($this->uiUser('purchasing_desk'));
            $list = $desk->get(self::TRB);
            self::assertSame(200, $list->status);
            self::assertFalse($list->hasForm(self::TRB), 'no start form');
            self::assertSame(200, $desk->get(self::TRB . '/' . $tb->id)->status, 'it reads a take-back');
            $token = $this->token($desk);
            self::assertSame(403, $desk->post(self::TRB, ['csrf' => $token, 'counterparty' => (string) $cp, 'form_key' => str_repeat('e', 32)])->status);
            foreach (['details', 'lines', 'add', 'post', 'cancel', 'copy'] as $action) {
                self::assertSame(403, $desk->post(self::TRB . '/' . $tb->id . '/' . $action, ['csrf' => $token, 'version' => (string) $tb->version])->status, $action);
            }
            // ... and still keeps hand-overs.
            $r = $desk->post(self::TRD, ['counterparty' => (string) $cp] + $desk->get(self::TRD)->form(self::TRD, true));
            self::assertSame(303, $r->status, $r->describe());
            // The service refuses too (a direct call, as a stale page would make).
            $e = null;
            try {
                Handovers::takebacks(self::$db, $this->docs())->createDraft($this->staffUser('purchasing_desk'), ['counterparty' => $cp]);
            } catch (\CW\CwException $x) {
                $e = $x;
            }
            self::assertSame('role_not_allowed', $e?->errorCode);
        } finally {
            self::$db->exec("UPDATE role_permission SET roles = ? WHERE permission = 'doc.TRB.post'", [$saved]);
        }
    }

    public function testCancelTwiceAndStopTwiceThroughTheScreens(): void
    {
        $sku = $this->item('legacy', 0, 'Twice item');
        $cp = $this->customer('Twice Shop');
        $web = $this->signIn($this->uiUser('purchasing_desk'));
        $r = $web->post(self::TRB, ['counterparty' => (string) $cp] + $web->get(self::TRB)->form(self::TRB, true));
        $page = (string) parse_url((string) $r->location(), PHP_URL_PATH);
        self::assertSame(303, $this->submit($web, $page, $page . '/add', ['q' => 'CW-' . $sku, 'qty' => '2', 'price' => '1.00'])->status);
        self::assertSame(303, $this->submit($web, $page, $page . '/lines', ['action' => 'post'])->status);
        $cancelForm = ['reason_code' => 'entered_in_error'] + $web->get($page)->form($page . '/reverse', true);
        $first = $web->post($page . '/reverse', $cancelForm);
        self::assertSame(303, $first->status, $first->describe());
        $second = $web->post($page . '/reverse', $cancelForm);
        self::assertSame(409, $second->status, $second->describe());
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM document WHERE reverses_id = ?', [(int) basename($page)]));
        self::assertSame(0, (int) self::$db->value("SELECT on_hand FROM stock_balance WHERE sku_id = ?", [$sku]));
        // A draft stopped twice (the same form sent again).
        $r = $web->post(self::TRB, ['counterparty' => (string) $cp] + $web->get(self::TRB)->form(self::TRB, true));
        $draft = (string) parse_url((string) $r->location(), PHP_URL_PATH);
        $stopForm = ['reason' => 'started by mistake'] + $web->get($draft)->form($draft . '/cancel', true);
        self::assertSame(303, $web->post($draft . '/cancel', $stopForm)->status);
        $again = $web->post($draft . '/cancel', $stopForm);
        self::assertSame(409, $again->status, $again->describe());
        self::assertSame('cancelled', (string) self::$db->value('SELECT status FROM document WHERE id = ?', [(int) basename($draft)]));
    }

    /** The records' page (Documents › a record › Cancel) is open to documents.view: the document base checks doc.TRB.post itself. */
    public function testTheRecordsPageCancelHoldsToTheJob(): void
    {
        $sku = $this->item('legacy', 0, 'Records item');
        $cp = $this->customer('Records Shop');
        $desk = $this->staffUser('purchasing_desk');
        $svc = Handovers::takebacks(self::$db, $this->docs());
        $d = $svc->createDraft($desk, ['counterparty' => $cp]);
        $d = $svc->saveLines($desk, $d->id, $d->version, [['sku_id' => $sku, 'qty' => 2, 'unit_cost' => '1.00']]);
        $p = $svc->post($desk, $d->id, $d->version);
        foreach (['buyer', 'stock_controller', 'reviewer'] as $role) {
            $web = $this->signIn($this->uiUser($role));
            $r = $web->post('/ui/documents/' . $p->id . '/reverse', ['csrf' => $this->token($web), 'reason_code' => 'entered_in_error']);
            self::assertSame(403, $r->status, "{$role}: " . $r->describe());
        }
        self::assertSame('posted', (string) self::$db->value('SELECT status FROM document WHERE id = ?', [$p->id]));
        $web = $this->signIn($this->uiUser('purchasing_manager'));
        $r = $web->post('/ui/documents/' . $p->id . '/reverse', ['csrf' => $this->token($web), 'reason_code' => 'entered_in_error']);
        self::assertSame(303, $r->status, $r->describe());
        self::assertSame('reversed', (string) self::$db->value('SELECT status FROM document WHERE id = ?', [$p->id]));
    }

    /**
     * Shop A owes us £12.00 (a hand-over); we owe shop B £18.00 (a take-back). The balances' strip says "Owed to us in all": what does it
     * show? (Before take-backs, a balance below nothing came only from an overpayment, off by default.)
     */
    public function testTheBalancesStripWithACredit(): void
    {
        $sku = $this->item('legacy', 50, 'Strip item');
        $a = $this->customer('Strip Shop A');
        $b = $this->customer('Strip Shop B');
        $desk = $this->staffUser('purchasing_desk');
        $docs = $this->docs();
        $h = new Handovers(self::$db, $docs);
        $d = $h->createDraft($desk, ['counterparty' => $a]);
        $d = $h->saveLines($desk, $d->id, $d->version, [['sku_id' => $sku, 'qty' => 4, 'unit_cost' => '2.50']]);
        $h->post($desk, $d->id, $d->version);
        $t = Handovers::takebacks(self::$db, $docs);
        $d = $t->createDraft($desk, ['counterparty' => $b]);
        $d = $t->saveLines($desk, $d->id, $d->version, [['sku_id' => $sku, 'qty' => 6, 'unit_cost' => '2.50']]);
        $t->post($desk, $d->id, $d->version);
        $web = $this->signIn($this->uiUser('purchasing_desk'));
        $page = $web->get(self::TRD . '/balances');
        self::assertSame(200, $page->status);
        $xp = new \DOMXPath($page->dom());
        $figs = [];
        foreach ($xp->query('//section[contains(@class, "rp-figs")]//div[contains(@class, "doc-step")]') ?: [] as $div) {
            // (in the suite, CW-1259 round 1: the label's and the figure's paragraphs touch in the markup, so their texts are joined with a space)
            $figs[] = implode(' ', array_map(static fn (\DOMElement $p): string => trim($p->textContent), iterator_to_array($xp->query('./p', $div) ?: [])));
        }
        fwrite(STDERR, '[cw1259-tester] balances strip: ' . json_encode($figs) . "\n");
        self::assertContains(Words::BALANCE['fig_owed'] . ' £12.00', $figs, 'what the customers that owe us owe, not netted with what we owe shop B');
    }
}
