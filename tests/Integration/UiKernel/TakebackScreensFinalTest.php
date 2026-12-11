<?php

declare(strict_types=1);

namespace CW\Tests\Integration\UiKernel;

use CW\Db;
use CW\Documents\DocumentHandlers;
use CW\Handovers\Handovers;
use CW\Tests\Support\KernelBrowser;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\UiResponse;
use CW\Ui\Words;

/**
 * CW-1259 final review (Codex astra H1, Fable 3; the lead's X1, X6; docs/decisions.md PH38): a price typed with a comma for pence ("1,50") is
 * refused in words in both price boxes (adding a line and the table), for take-backs and hand-overs alike, never read as 150; a comma between
 * thousands ("1,250.00") is still accepted; a take-back line with no cost known says what that means for later sales.
 */
final class TakebackScreensFinalTest extends KernelUiTestCase
{
    protected function handlers(Db $db): array
    {
        return DocumentHandlers::all($db);
    }

    private function submit(KernelBrowser $web, string $page, string $action, array $over = []): UiResponse
    {
        $p = $web->get($page);
        self::assertSame(200, $p->status, $p->describe());
        return $web->post($action, $over + $p->form($action, true));
    }

    /** @return array{0: KernelBrowser, 1: string, 2: int} a person, a draft's page of $base and an item */
    private function draftOf(string $base): array
    {
        $sku = $this->item('legacy', 5, 'Comma item');
        $cp = (int) self::$db->insert("INSERT INTO counterparty (kind, name, vat_code, created_actor) VALUES ('unit', ?, 'S', 'test')", ['Comma Shop ' . md5($base)]);
        $web = $this->signIn($this->uiUser('purchasing_desk'));
        $r = $web->post($base, ['counterparty' => (string) $cp] + $web->get($base)->form($base, true));
        self::assertSame(303, $r->status, $r->describe());
        return [$web, (string) parse_url((string) $r->location(), PHP_URL_PATH), $sku];
    }

    public function testACommaForPenceIsRefusedInBothPriceBoxesOfBothKinds(): void
    {
        foreach ([Handovers::TAKEBACK_PATH, Handovers::PATH] as $base) {
            [$web, $page, $sku] = $this->draftOf($base);
            $id = (int) basename($page);
            foreach (['1,50', '12,5', '1,5000', '£1,50', ',50'] as $bad) {
                $r = $this->submit($web, $page, $page . '/add', ['q' => 'CW-' . $sku, 'qty' => '1', 'price' => $bad]);
                self::assertSame(422, $r->status, "{$base} add {$bad}: " . $r->describe());
                self::assertStringContainsString(Words::HANDOVER_ERROR['price_comma'], $r->text(), "{$base} add {$bad}");
            }
            self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM document_line WHERE document_id = ?', [$id]), 'nothing was added');
            // A comma between thousands still reads: £1,250.50.
            self::assertSame(303, $this->submit($web, $page, $page . '/add', ['q' => 'CW-' . $sku, 'qty' => '1', 'price' => '£1,250.50'])->status);
            self::assertSame('1250.500000', (string) self::$db->value('SELECT unit_cost FROM document_line WHERE document_id = ?', [$id]));
            // The table's price box: the same rule; nothing saved, nothing made final.
            $r = $this->submit($web, $page, $page . '/lines', ['action' => 'post', 'p_1' => '1,50']);
            self::assertSame(422, $r->status, "{$base} table: " . $r->describe());
            self::assertStringContainsString(Words::HANDOVER_ERROR['price_comma'], $r->text());
            self::assertSame(['draft', '1250.500000'], [(string) self::$db->value('SELECT status FROM document WHERE id = ?', [$id]),
                (string) self::$db->value('SELECT unit_cost FROM document_line WHERE document_id = ?', [$id])]);
            self::assertSame(303, $this->submit($web, $page, $page . '/lines', ['p_1' => '2,000.00'])->status, 'thousands in the table too');
            self::assertSame('2000.000000', (string) self::$db->value('SELECT unit_cost FROM document_line WHERE document_id = ?', [$id]));
        }
    }

    /** X6: a take-back line of an item with no buying price and no cost hint says later sales of those units will show no cost. */
    public function testATakeBackLineWithNoCostKnownSaysSo(): void
    {
        [$web, $page, $sku] = $this->draftOf(Handovers::TAKEBACK_PATH);
        self::assertSame(303, $this->submit($web, $page, $page . '/add', ['q' => 'CW-' . $sku, 'qty' => '1', 'price' => '3.00'])->status);
        self::assertStringContainsString(Words::TAKEBACK['line_no_cost'], $web->get($page)->text());
    }
}
