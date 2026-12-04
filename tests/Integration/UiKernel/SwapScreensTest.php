<?php

declare(strict_types=1);

namespace CW\Tests\Integration\UiKernel;

use CW\Clock;
use CW\Profit\OrderSnapshots;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\UiResponse;
use CW\Ui\Words;

/**
 * The swap release through the real /ui kernel as the app login (docs/decisions.md SW7, SW13, SW18-SW20):
 *  - Profit: the original's page says what its line was swapped for (and on which order), its swaps' cost and its profit with them; the sub
 *    order's page says it is a swap and what it replaces; Profit by order shows the sub order as a swap, never with a loss; Swap links to look
 *    at lists a link not counted yet with what is missing;
 *  - Inventory › Counts › Count today: the open "not on the shelf" marks with the shelf figure, on its way, times reported and the reports; "Below
 *    zero now" from the balances; a person who counts clears one with a note (audited), twice is no second effect; the menu badge;
 *  - the setting stock.cancel_reason_rule is a choice in words under Stock records; Stock movements say the reason in words.
 * Seen failing on 1ebf6492 on its assertions (no page: 404; no words).
 */
final class SwapScreensTest extends KernelUiTestCase
{
    private static function text(UiResponse $r): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $r->text()));
    }

    private static function price(int $sku, int $e4): void
    {
        self::$db->exec("INSERT INTO item_cost (sku_id, unit_cost_e4, start_source, started_at, updated_at) VALUES (?, ?, 'erp_bin', '2026-11-16 00:00:00', "
            . "'2026-11-16 00:00:00')", [$sku, $e4]);
        self::$db->exec("INSERT INTO item_cost_event (sku_id, at, source_at, kind, source_key, new_cost_e4) VALUES (?, '2026-11-16 00:00:00', '2026-11-16 00:00:00', 'start', ?, ?)",
            [$sku, 'start:' . $sku, $e4]);
        self::$db->exec("INSERT INTO profit_job (job, mark_at) VALUES ('item_cost', '2030-01-01') AS n ON DUPLICATE KEY UPDATE mark_at = n.mark_at");
    }

    /** @return array<string, mixed> */
    private static function body(array $lines, array $over = []): array
    {
        return $over + ['v' => 1, 'version' => 1000, 'order_no' => '9300001', 'status' => 'completed', 'placed_at' => '2026-11-28T09:59:00Z', 'paid_at' => '2026-11-28T10:00:00Z',
            'gateway' => 'globalpay', 'currency' => 'GBP', 'parent_ref' => null, 'sub_of' => null, 'lines' => $lines,
            'delivery' => ['method_id' => '12', 'method' => null, 'charged_inc' => 0, 'refund_inc' => 0], 'order_refund_inc' => 0, 'grand_inc' => 1000, 'parcels' => []];
    }

    private static function sl(string $id, string $variant, int $price, array $over = []): array
    {
        return $over + ['line_id' => $id, 'variant_id' => $variant, 'qty' => 1, 'price_inc' => $price, 'discount_inc' => 0, 'cancelled' => false, 'refund_inc' => 0, 'free' => false];
    }

    public function testTheProfitPagesSayWhatWasSwappedAndShowTheSubOrderAsASwap(): void
    {
        $site = $this->site('vapeandgo');
        $a = $this->item('legacy', 0, 'Pod flavour A');
        $b = $this->item('legacy', 0, 'Pod flavour B');
        self::price($a, 25000);
        self::price($b, 40000);
        $this->listing($site, '9200001', $a);
        $this->listing($site, '9200002', $b);
        $s = new OrderSnapshots(self::$db, static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-03 18:00:00', Clock::utc()));
        $ch = (int) $site->channelId;
        $s->store($ch, '9300001', self::body([self::sl('9400001', '9200001', 1000, ['cancelled' => true])]), 'api');
        $s->store($ch, '9300002', self::body([self::sl('9400002', '9200002', 0, ['free' => true, 'replaces' => ['9400001'], 'reason' => 'not_on_shelf'])],
            ['order_no' => '9300002', 'sub_of' => '9300001', 'gateway' => 'office', 'grand_inc' => 0, 'paid_at' => '2026-11-28T15:00:00Z']), 'api');
        // a second sub order whose link does not resolve (its original is not in CW)
        $s->store($ch, '9300004', self::body([self::sl('9400004', '9200002', 0, ['free' => true, 'replaces' => ['9400003'], 'reason' => 'damaged'])],
            ['order_no' => '9300004', 'sub_of' => '9300003', 'gateway' => 'office', 'grand_inc' => 0]), 'api');

        $web = $this->signIn($this->uiUser('finance'));
        $orig = $web->get('/ui/profit/orders/view', ['store' => (string) $ch, 'ref' => '9300001']);
        self::assertSame(200, $orig->status, $orig->describe());
        $t = self::text($orig);
        self::assertStringContainsString('Pod flavour B', $t, 'the original names the item sent in place of its line');
        self::assertStringContainsString(sprintf(Words::PROFIT['swapped_for'], 'Pod flavour B') . ' 9300002 - ' . Words::SWAP_REASON['not_on_shelf'], $t);
        self::assertStringContainsString(Words::PROFIT['swap_cost'] . '£4.00', $t);
        self::assertStringContainsString(Words::PROFIT['with_swaps'] . '£4.33 (52.0%)', $t);
        $sub = self::text($web->get('/ui/profit/orders/view', ['store' => (string) $ch, 'ref' => '9300002']));
        self::assertStringContainsString(Words::PROFIT['swap_only_note'], $sub);
        self::assertStringContainsString(sprintf(Words::PROFIT['sent_for'], 'Pod flavour A') . ' 9300001', $sub);
        $list = $web->get('/ui/profit/orders', ['period' => 'choose', 'from' => '2026-11-28', 'to' => '2026-11-28', 'store' => (string) $ch]);
        self::assertSame(200, $list->status, $list->describe());
        $lt = self::text($list);
        self::assertStringContainsString(sprintf(Words::PROFIT['swap_row'], '9300001'), $lt, 'the sub order is shown as a swap');
        $subRow = trim((string) preg_replace('/\s+/u', ' ', (string) (new \DOMXPath($list->dom()))->evaluate('string(//table[contains(@class, "profit-orders")]/tbody/tr[th/a[normalize-space(.)="9300002"]])')));
        self::assertStringContainsString(sprintf(Words::PROFIT['swap_row'], '9300001'), $subRow);
        // round 1 (the lead's ONE display rule, the tester's M1): the money columns add up to the day: the swap shows its own -4.00 (muted, beside its
        // words), with no margin; the visible Profit column of the day's list sums to the day's profit
        self::assertStringContainsString('-£4.00 ' . sprintf(Words::PROFIT['swap_row'], '9300001'), $subRow);
        $sum = 0;
        foreach ((new \DOMXPath($list->dom()))->query('//table[contains(@class, "profit-orders")]/tbody/tr/td[@data-label="' . Words::PROFIT['profit'] . '"]') ?: [] as $cell) {
            self::assertSame(1, preg_match('/(-?)£([0-9,]+)\.([0-9]{2})/u', (string) $cell->textContent, $m), 'every row shows a profit figure: ' . $cell->textContent);
            $sum += ($m[1] === '-' ? -1 : 1) * ((int) str_replace(',', '', $m[2]) * 100 + (int) $m[3]);
        }
        self::assertSame((new \CW\Profit\ProfitViews(self::$db))->totals('2026-11-28', '2026-11-28', $ch)['profit'], $sum, 'the Profit column adds up to the day');
        $look = $web->get('/ui/profit/swaps');
        self::assertSame(200, $look->status, $look->describe());
        $kt = self::text($look);
        self::assertStringContainsString(Words::SWAP_WHY['not_on_original'], $kt);
        self::assertStringContainsString('9300004', $kt);
        self::assertStringNotContainsString('9300002', $kt, 'a counted link is not listed');
        self::assertStringContainsString(Words::MENU['profit_swaps'], self::text($orig), 'the Profit menu has the page');
    }

    /**
     * Round 2: a first order whose re-sent unit was swapped (its re-sends count no unit, their cost GBP 4.00) shows its re-sends' cost line on Profit by
     * order and on its page (the tester's T2-L2); a re-send naming its original as sub_of too is listed under Swap links to look at with its reason in
     * words (A1).
     */
    public function testAFirstOrderWhoseReSentUnitWasSwappedShowsItsReSendsCostAndAReSendsLinkIsListedWithItsReason(): void
    {
        $site = $this->site('vapeandgo');
        $a = $this->item('legacy', 0, 'Pod flavour A');
        $b = $this->item('legacy', 0, 'Pod flavour B');
        self::price($a, 25000);
        self::price($b, 40000);
        $this->listing($site, '9200001', $a);
        $this->listing($site, '9200002', $b);
        $s = new OrderSnapshots(self::$db, static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-03 18:00:00', Clock::utc()));
        $ch = (int) $site->channelId;
        $sub = ['gateway' => 'office', 'grand_inc' => 0, 'paid_at' => '2026-11-28T15:00:00Z'];
        $b0 = ['free' => true, 'reason' => 'not_on_shelf'];
        $s->store($ch, '9300010', self::body([self::sl('9400010', '9200001', 1000)], ['order_no' => '9300010']), 'api');
        $s->store($ch, '9300011', self::body([self::sl('9400011', '9200001', 1000, ['cancelled' => true])], ['order_no' => '9300011', 'parent_ref' => '9300010',
            'gateway' => 'office']), 'api');
        $s->store($ch, '9300012', self::body([self::sl('9400012', '9200002', 0, $b0 + ['replaces' => ['9400011']])], ['order_no' => '9300012', 'sub_of' => '9300011'] + $sub), 'api');
        $s->store($ch, '9300020', self::body([self::sl('9400020', '9200001', 1000, ['cancelled' => true])], ['order_no' => '9300020']), 'api');
        $s->store($ch, '9300021', self::body([self::sl('9400021', '9200002', 0, $b0 + ['replaces' => ['9400020']])], ['order_no' => '9300021', 'sub_of' => '9300020',
            'parent_ref' => '9300020'] + $sub), 'api');

        $web = $this->signIn($this->uiUser('finance'));
        $list = $web->get('/ui/profit/orders', ['period' => 'choose', 'from' => '2026-11-28', 'to' => '2026-11-28', 'store' => (string) $ch]);
        self::assertSame(200, $list->status, $list->describe());
        $row = trim((string) preg_replace('/\s+/u', ' ', (string) (new \DOMXPath($list->dom()))->evaluate('string(//table[contains(@class, "profit-orders")]/tbody/tr[th/a[normalize-space(.)="9300010"]])')));
        self::assertStringContainsString(Words::PROFIT['resend_cost'] . ': £4.00', $row, 'Profit by order: the re-sends\' cost line');
        self::assertStringContainsString(Words::PROFIT['with_resends'] . ': £1.83', $row);
        $page = self::text($web->get('/ui/profit/orders/view', ['store' => (string) $ch, 'ref' => '9300010']));
        self::assertStringContainsString(Words::PROFIT['resend_cost'] . '£4.00', $page, 'its page: the re-sends\' cost line');
        $look = self::text($web->get('/ui/profit/swaps'));
        self::assertStringContainsString(Words::SWAP_WHY['re_send'], $look);
        self::assertStringContainsString('9300021', $look);
    }

    public function testCountTodayListsTheMarksAndBelowZeroAndAPersonWhoCountsClearsOne(): void
    {
        $this->now = Clock::now();
        $site = $this->site('vapeandgo');
        $sku = $this->item('strict', 5, 'Pod not on the shelf');
        $neg = $this->item('backorder', 0, 'Pod below zero');
        $this->listing($site, 'V1', $sku);
        $this->listing($site, 'V2', $neg);
        $this->ok($this->commit($site, '1567469', [self::line('V1', '8812345', '8812346'), self::line('V2', '8812347')]));
        $this->ok($this->res->cancel($site, '1567469', ['8812345'], false, $this->key('cancel'), 'not_on_shelf'));
        $this->ok($this->res->cancel($site, '1567469', ['8812346'], false, $this->key('cancel'), 'not_on_shelf'));
        $this->ok($this->ship($site, '1567469', ['8812347'], Clock::iso(Clock::db($this->now))));

        $web = $this->signIn($this->uiUser('stock_controller'));
        $page = $web->get('/ui/stock/count-today');
        self::assertSame(200, $page->status, $page->describe() . "\n" . implode("\n", self::$log));
        $t = self::text($page);
        self::assertStringContainsString('Pod not on the shelf', $t);
        self::assertStringContainsString(Words::COUNT_TODAY['marks'], $t);
        self::assertStringContainsString(Words::COUNT_TODAY['below'], $t);
        self::assertStringContainsString('Pod below zero', $t);
        self::assertStringContainsString('1567469', $t, 'the report names the order');
        $marks = (new \DOMXPath($page->dom()))->query('//table[contains(@class, "count-today-list")]/tbody/tr');
        self::assertSame(1, $marks->length, 'one mark per warehouse and item');
        self::assertStringContainsString('2', trim((string) (new \DOMXPath($page->dom()))->evaluate('string(//table[contains(@class, "count-today-list")]/tbody/tr/td[@data-label="'
            . Words::COUNT_TODAY['col_times'] . '"])')), 'reported twice');
        self::assertStringContainsString(Words::BADGE['count_today'], $page->body, 'the menu badge says what it counts');
        // cleared with a note: off the list, audited; the same again is no second effect
        $id = (int) self::$db->value("SELECT id FROM count_review WHERE source = 'not_on_shelf' AND status = 'open'");
        $form = $page->form('/ui/stock/count-today/' . $id . '/clear', true);
        $short = $web->post('/ui/stock/count-today/' . $id . '/clear', ['note' => 'x'] + $form);
        self::assertSame([400, 'note_required'], [$short->status, $short->errorCode()]);
        $ok = $web->post('/ui/stock/count-today/' . $id . '/clear', ['note' => 'found it behind the box'] + $form);
        self::assertSame(303, $ok->status, $ok->describe());
        self::assertStringContainsString(sprintf(Words::COUNT_TODAY['cleared'], 'Pod not on the shelf'), self::text($web->follow($ok)));
        self::assertSame(['dismissed', 'cleared'], array_values(array_map('strval', (array) self::$db->one('SELECT CAST(status AS CHAR), resolution FROM count_review WHERE id = ?', [$id]))));
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'count_today.clear' AND entity_id = ?", [(string) $id]));
        $again = $web->post('/ui/stock/count-today/' . $id . '/clear', ['note' => 'found it behind the box'] + $form);
        self::assertSame(303, $again->status, 'a double click: no second effect');
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'count_today.clear'"));
        // one who only looks sees no form
        $look = $this->signIn($this->uiUser('purchasing_desk'))->get('/ui/stock/count-today');
        self::assertSame(200, $look->status, $look->describe());
        self::assertSame(0, (new \DOMXPath($look->dom()))->query('//form[contains(@action, "/clear")]')->length);
        self::assertSame(403, $this->signIn($this->uiUser('purchasing_desk'))->post('/ui/stock/count-today/' . $id . '/clear', ['note' => 'not mine to clear'])->status);
        // Stock movements say the reason in words
        $moves = $web->get('/ui/stock/movements', ['q' => sprintf('CW-%06d', $sku), 'figure' => 'all']);
        self::assertStringContainsString(Words::LEDGER_NOTE['not_on_shelf_count'], self::text($moves));
        self::assertStringNotContainsString('not_on_shelf_count', $moves->body);
    }

    public function testTheReasonRuleIsAChoiceInWordsUnderStockRecords(): void
    {
        $web = $this->signIn($this->uiUser('reviewer'));
        $list = $web->get('/ui/reference/settings');
        self::assertSame(200, $list->status, $list->describe());
        $row = '//form[@data-key="stock.cancel_reason_rule"]';
        $opts = [];
        foreach ((new \DOMXPath($list->dom()))->query($row . '//select[@name="value"]/option') ?: [] as $o) {
            /** @var \DOMElement $o */
            $opts[$o->getAttribute('value')] = trim($o->textContent);
        }
        self::assertSame(Words::SETTING_CHOICE['stock.cancel_reason_rule'], $opts);
        self::assertSame(Words::SETTING_TOPIC['stock'], trim((string) (new \DOMXPath($list->dom()))->evaluate('string(' . $row . '/ancestor::section[1]/h2)')));
    }
}
