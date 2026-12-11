<?php

declare(strict_types=1);

namespace CW\Tests\Integration\UiKernel;

use CW\Db;
use CW\Documents\DocumentHandlers;
use CW\Documents\Documents;
use CW\Handovers\Handovers;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\UiResponse;
use CW\Ui\Controller\InboxController;
use CW\Ui\Words;

/**
 * CW-1259 round 1 on the screens (the tester's F1, F2, F4; Codex L1, M2; the lead's E4, E8, E9, E11): the take-back's form offers our shop
 * units only; the Balances strip and board add what customers owe us and what we owe apart (a credit is never netted into "Owed to us");
 * the customer's page lists its take-backs beside its hand-overs; the Inbox's notices of every kind, the supplier invoice's included.
 */
final class TakebackScreensReviewR1Test extends KernelUiTestCase
{
    protected function handlers(Db $db): array
    {
        return DocumentHandlers::all($db);
    }

    private static function xp(UiResponse $r): \DOMXPath
    {
        return new \DOMXPath($r->dom());
    }

    private function customer(string $name, string $kind = 'unit'): int
    {
        return (int) self::$db->insert("INSERT INTO counterparty (kind, name, vat_code, created_actor) VALUES (?, ?, 'S', 'test')", [$kind, $name]);
    }

    /** E8 (Codex L1, the tester's F1): every kind's notice after an answer in the Inbox, the supplier invoice's and the take-back's included. */
    public function testTheInboxSaysDoneForEveryKind(): void
    {
        foreach (['invoice', 'handover', 'takeback', 'return', 'record'] as $kind) {
            self::assertSame(Words::RECORD_NOTICE['approved'], InboxController::notice($kind, 'approved'), $kind);
        }
        self::assertSame(Words::INVOICE_NOTICE['created'], InboxController::notice('invoice', 'created'));
        self::assertSame(Words::TAKEBACK_NOTICE['copied'], InboxController::notice('takeback', 'copied'));
    }

    /** E4: the take-back's form names our shop units only; the hand-over's every customer. */
    public function testTheTakeBackFormOffersOurShopUnitsOnly(): void
    {
        $this->customer('Unit 6');
        $this->customer('Trade Buyer Ltd', 'trade');
        $this->customer('Electrofag Ltd', 'sister');
        $web = $this->signIn($this->uiUser('purchasing_desk'));
        $opts = static fn (UiResponse $r): array => array_values(array_filter(array_map(static fn (\DOMElement $o): string => trim((string) $o->textContent),
            iterator_to_array(self::xp($r)->query('//select[@name="counterparty"]/option') ?: [])), static fn (string $t): bool => $t !== Words::HANDOVER['choose']));
        self::assertSame(['Unit 6 · ' . Words::CUSTOMER_KIND['unit']], $opts($web->get(Handovers::TAKEBACK_PATH)));
        self::assertCount(3, $opts($web->get(Handovers::PATH)));
        $trade = (int) self::$db->value("SELECT id FROM counterparty WHERE name = 'Trade Buyer Ltd'");
        $r = $web->post(Handovers::TAKEBACK_PATH, ['counterparty' => (string) $trade] + $web->get(Handovers::TAKEBACK_PATH)->form(Handovers::TAKEBACK_PATH, true));
        self::assertSame(422, $r->status, $r->describe());
        self::assertStringContainsString(Words::TAKEBACK_ERROR['not_a_shop'], $r->text());
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM document WHERE doc_type = 'TRB'"));
    }

    /**
     * E9 (the tester's F2): shop A owes us £12.00 (a hand-over), we owe shop B £18.00 (a take-back). "Owed to us in all" is £12.00, "We owe in
     * all" £18.00, and the board's foot says both, never -£6.00.
     */
    public function testTheBalancesNeverNetACreditIntoWhatIsOwedToUs(): void
    {
        $sku = $this->item('legacy', 50, 'Strip item');
        $a = $this->customer('Strip Shop A');
        $b = $this->customer('Strip Shop B');
        $desk = $this->staffUser('purchasing_desk');
        $docs = new Documents(self::$db, DocumentHandlers::all(self::$db));
        $h = new Handovers(self::$db, $docs);
        $d = $h->createDraft($desk, ['counterparty' => $a]);
        $d = $h->saveLines($desk, $d->id, $d->version, [['sku_id' => $sku, 'qty' => 4, 'unit_cost' => '2.50']]);
        $h->post($desk, $d->id, $d->version);
        $t = Handovers::takebacks(self::$db, $docs);
        $d = $t->createDraft($desk, ['counterparty' => $b]);
        $d = $t->saveLines($desk, $d->id, $d->version, [['sku_id' => $sku, 'qty' => 6, 'unit_cost' => '2.50']]);
        $t->post($desk, $d->id, $d->version);
        $page = $this->signIn($this->uiUser('purchasing_desk'))->get(Handovers::PATH . '/balances');
        self::assertSame(200, $page->status, $page->describe());
        // Each figure as "label value" (its two paragraphs touch in the markup: their texts are joined with a space here).
        $figs = array_map(static fn (\DOMElement $div): string => implode(' ', array_map(static fn (\DOMElement $p): string => trim($p->textContent),
            iterator_to_array(self::xp($page)->query('./p', $div) ?: []))),
            iterator_to_array(self::xp($page)->query('//section[contains(@class, "rp-figs")]//div[contains(@class, "doc-step")]') ?: []));
        self::assertContains(Words::BALANCE['fig_owed'] . ' £12.00', $figs);
        self::assertContains(Words::BALANCE['fig_we_owe'] . ' £18.00', $figs);
        self::assertContains(Words::BALANCE['fig_owing'] . ' 1', $figs);
        $foot = array_map(static fn (\DOMElement $tr): string => trim((string) preg_replace('/\s+/', ' ', $tr->textContent)),
            iterator_to_array(self::xp($page)->query('//table[contains(@class, "balances")]//tr[contains(@class, "grp-foot")]') ?: []));
        self::assertSame([Words::BALANCE['total'] . ' £12.00 £12.00', Words::BALANCE['total_we_owe'] . ' £18.00'], $foot);
        self::assertStringNotContainsString('-£6.00', $page->text());
    }

    /** E11 (the tester's F4): the customer's page shows the lowered balance AND the take-back that lowered it, beside its hand-overs. */
    public function testTheCustomersPageListsItsTakeBacks(): void
    {
        $sku = $this->item('legacy', 50, 'Cust page item');
        $cp = $this->customer('Cust Page Shop');
        $desk = $this->staffUser('purchasing_desk');
        $docs = new Documents(self::$db, DocumentHandlers::all(self::$db));
        $h = new Handovers(self::$db, $docs);
        $d = $h->createDraft($desk, ['counterparty' => $cp]);
        $d = $h->saveLines($desk, $d->id, $d->version, [['sku_id' => $sku, 'qty' => 4, 'unit_cost' => '2.50']]);
        $h->post($desk, $d->id, $d->version);
        $t = Handovers::takebacks(self::$db, $docs);
        $d = $t->createDraft($desk, ['counterparty' => $cp]);
        $d = $t->saveLines($desk, $d->id, $d->version, [['sku_id' => $sku, 'qty' => 6, 'unit_cost' => '2.50']]);
        $tb = $t->post($desk, $d->id, $d->version);
        $page = $this->signIn($this->uiUser('purchasing_desk'))->get(Handovers::PATH . '/customers/' . $cp);
        self::assertSame(200, $page->status, $page->describe());
        self::assertStringContainsString('-£6.00', $page->text());
        self::assertSame(1, self::xp($page)->query('//section[@aria-labelledby="takebacks-h"]//a[@href="' . Handovers::TAKEBACK_PATH . '/' . $tb->id . '"][contains(., "TRB-000001")]')->length);
        self::assertSame(1, self::xp($page)->query('//section[@aria-labelledby="recent-h"]//a[contains(., "TRD-000001")]')->length, 'its hand-overs as before');
        self::assertSame(1, self::xp($page)->query('//a[@href="' . Handovers::TAKEBACK_PATH . '?counterparty=' . $cp . '"]')->length, 'the whole list of its take-backs');
    }
}
