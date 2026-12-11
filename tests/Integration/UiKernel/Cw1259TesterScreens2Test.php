<?php

declare(strict_types=1);

namespace CW\Tests\Integration\UiKernel;

use CW\Db;
use CW\Documents\DocumentHandlers;
use CW\Documents\Documents;
use CW\Handovers\Handovers;
use CW\Tests\Support\KernelUiTestCase;

/** CW-1259 independent tester, round 2: what a customer's page says about its take-backs. */
final class Cw1259TesterScreens2Test extends KernelUiTestCase
{
    protected function handlers(Db $db): array
    {
        return DocumentHandlers::all($db);
    }

    public function testTheCustomersPageWithATakeBack(): void
    {
        $sku = $this->item('legacy', 50, 'Cust page item');
        $cp = (int) self::$db->insert("INSERT INTO counterparty (kind, name, vat_code, created_actor) VALUES ('unit', 'Cust Page Shop', 'S', 'test')");
        $desk = $this->staffUser('purchasing_desk');
        $docs = new Documents(self::$db, DocumentHandlers::all(self::$db));
        $h = new Handovers(self::$db, $docs);
        $d = $h->createDraft($desk, ['counterparty' => $cp]);
        $d = $h->saveLines($desk, $d->id, $d->version, [['sku_id' => $sku, 'qty' => 4, 'unit_cost' => '2.50']]);
        $h->post($desk, $d->id, $d->version);
        $t = Handovers::takebacks(self::$db, $docs);
        $d = $t->createDraft($desk, ['counterparty' => $cp]);
        $d = $t->saveLines($desk, $d->id, $d->version, [['sku_id' => $sku, 'qty' => 6, 'unit_cost' => '2.50']]);
        $t->post($desk, $d->id, $d->version);
        $web = $this->signIn($this->uiUser('purchasing_desk'));
        $page = $web->get('/ui/stock/handovers/customers/' . $cp);
        self::assertSame(200, $page->status);
        $text = (string) preg_replace('/\s+/', ' ', $page->text());
        fwrite(STDERR, '[cw1259-tester] customer page: has TRD-000001 ' . (str_contains($text, 'TRD-000001') ? 'yes' : 'no') . ', has TRB-000001 '
            . (str_contains($text, 'TRB-000001') ? 'yes' : 'no') . ', has -£6.00 ' . (str_contains($text, '-£6.00') ? 'yes' : 'no') . "\n");
        self::assertStringContainsString('-£6.00', $text, 'the balance counts the take-back');
        self::assertStringContainsString('TRB-000001', $text, 'the page that shows the balance names the take-back that lowered it');
    }
}
