<?php

declare(strict_types=1);

namespace CW\Tests\Integration\UiKernel;

use CW\Clock;
use CW\Profit\OrderSnapshots;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\UiResponse;
use CW\Ui\Words;

/**
 * CW-1147 part 1 through the real /ui kernel as the app login (docs/decisions.md RPL3-RPL7): Profit > Replacements (profit.view, the Profit
 * pages' shop and days): the totals, by the original order's courier, by reason, free or paid, the list with each order's link, the plain line
 * while reasons are not sent, the CSV and Excel files of the list, the menu entry after Swap links to look at; refused to a job without
 * profit.view. SYNTHETIC data only. Seen failing on 9390c583 (no page: 404).
 */
final class ReplacementScreensTest extends KernelUiTestCase
{
    private static function text(UiResponse $r): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $r->text()));
    }

    /** @return list<list<string>> the rows of the table of class $class */
    private static function rows(UiResponse $r, string $class): array
    {
        $xp = new \DOMXPath($r->dom());
        $out = [];
        foreach ($xp->query("//table[contains(@class, \"{$class}\")]/tbody/tr") ?: [] as $tr) {
            $row = [];
            foreach ($xp->query('th|td', $tr) ?: [] as $c) {
                $row[] = trim((string) preg_replace('/\s+/u', ' ', (string) $c->textContent));
            }
            $out[] = $row;
        }
        return $out;
    }

    /** @return list<array<string, string>> */
    private static function csvRows(UiResponse $r): array
    {
        $lines = array_values(array_filter(explode("\n", str_replace("\r", '', $r->body)), static fn (string $l): bool => $l !== ''));
        $head = str_getcsv(ltrim((string) array_shift($lines), "\u{FEFF}"));
        return array_map(static fn (string $l): array => array_combine($head, array_pad(str_getcsv($l), count($head), '')), $lines);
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
    private static function body(string $no, array $lines, array $over = []): array
    {
        return $over + ['v' => 1, 'version' => 1000, 'order_no' => $no, 'status' => 'completed', 'placed_at' => '2026-12-14T09:59:00Z', 'paid_at' => '2026-12-14T10:00:00Z',
            'gateway' => 'globalpay', 'currency' => 'GBP', 'parent_ref' => null, 'sub_of' => null, 'lines' => $lines,
            'delivery' => ['method_id' => '12', 'method' => 'DPD', 'charged_inc' => 0, 'refund_inc' => 0], 'order_refund_inc' => 0, 'grand_inc' => 1200, 'parcels' => []];
    }

    private static function sl(string $id, int $price, array $over = []): array
    {
        return $over + ['line_id' => $id, 'variant_id' => '9300001', 'qty' => 1, 'price_inc' => $price, 'discount_inc' => 0, 'cancelled' => false, 'refund_inc' => 0, 'free' => false];
    }

    private static function parcel(string $ref, string $carrier, string $tracking): array
    {
        return ['parcel_ref' => $ref, 'tracking_no' => $tracking, 'carrier' => $carrier, 'service_code' => $carrier === 'dpd' ? '12' : 'TPL48HV',
            'service' => $carrier === 'dpd' ? 'DPD' : 'Royal Mail Tracked 48 (2-4 Working Days)', 'status' => 'generated', 'label_at' => '2026-12-13T11:00:00Z', 'shipped_at' => null,
            'manual' => false, 'partial' => false];
    }

    /** @return int the shop: two originals (DPD, Royal Mail), a free re-send of each (one with its reason sent), a paid replacement naming the first */
    private function shop(): int
    {
        $site = $this->site('vapeandgo');
        $a = $this->item('legacy', 0, 'Pod flavour A');
        self::price($a, 30000);
        $this->listing($site, '9300001', $a);
        $ch = (int) $site->channelId;
        $s = new OrderSnapshots(self::$db, static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-15 10:00:00', Clock::utc()));
        $s->store($ch, '9400001', self::body('9400001', [self::sl('9500001', 1200)], ['paid_at' => '2026-12-13T10:00:00Z',
            'parcels' => [self::parcel('odl:1', 'dpd', '15501234567890')]]), 'api');
        $s->store($ch, '9400002', self::body('9400002', [self::sl('9500002', 1200)], ['paid_at' => '2026-12-13T10:00:00Z',
            'parcels' => [self::parcel('odl:2', 'royal_mail', 'JV640000002GB')]]), 'api');
        // the free re-sends (the shop's clones: GBP 0), the second with its reason sent (part 2's shape)
        $s->store($ch, '9400003', self::body('9400003', [self::sl('9500003', 0, ['free' => true])], ['parent_ref' => '9400001', 'gateway' => 'office', 'grand_inc' => 0]), 'api');
        $s->store($ch, '9400004', self::body('9400004', [self::sl('9500004', 0, ['free' => true])], ['parent_ref' => '9400002', 'gateway' => 'office', 'grand_inc' => 0,
            'replacement' => ['kind' => 'free', 'reason' => 'lost', 'of' => '9400002']]), 'api');
        // the paid replacement: an ordinary office order (no parent_ref) naming the order it replaces; £6.00 goods and £3.60 delivery with VAT
        $s->store($ch, '9400005', self::body('9400005', [self::sl('9500005', 600)], ['gateway' => 'viva', 'grand_inc' => 960,
            'delivery' => ['method_id' => '12', 'method' => 'DPD', 'charged_inc' => 360, 'refund_inc' => 0], 'replacement' => ['kind' => 'paid', 'reason' => 'damaged', 'of' => '9400001']]),
            'api');
        return $ch;
    }

    public function testThePageShowsTheReplacementsByCourierReasonAndWhoPaidWithItsFiles(): void
    {
        $ch = $this->shop();
        $web = $this->signIn($this->uiUser('finance'));
        $q = ['period' => 'choose', 'from' => '2026-12-14', 'to' => '2026-12-14', 'store' => (string) $ch];
        $page = $web->get('/ui/profit/replacements', $q);
        self::assertSame(200, $page->status, $page->describe() . ' ' . implode(' | ', self::$log));
        self::assertSame([Words::SECTION['profit'], Words::MENU['profit_replacements']], [self::currentSection($page), self::currentTab($page)]);
        $menu = array_column(self::sectionTabs($page), 'label');
        self::assertSame(Words::MENU['profit_replacements'], $menu[array_search(Words::MENU['profit_swaps'], $menu, true) + 1] ?? null, 'next to Swap links to look at');
        $t = self::text($page);
        // the totals: 3 replacements, 3 units at £3.00, paid £5.00 + £3.00 delivery (ex VAT), net 9.00 - 8.00
        self::assertSame([[Words::PROFIT['repl_all'], '3', '3', '£9.00', '£0.00', '£8.00', '£1.00']], self::rows($page, 'repl-total'));
        self::assertSame([[Words::PROFIT['repl_courier_dpd'], '2', '2', '£6.00', '£0.00', '£8.00', '-£2.00'], [Words::PROFIT['repl_courier_royal_mail'], '1', '1', '£3.00', '£0.00',
            '£0.00', '£3.00']], self::rows($page, 'repl-by-courier'));
        self::assertSame([[Words::PROFIT['repl_reason_lost'], '1', '1', '£3.00', '£0.00', '£0.00', '£3.00'], [Words::PROFIT['repl_reason_damaged'], '1', '1', '£3.00', '£0.00', '£8.00',
            '-£5.00'], [Words::PROFIT['repl_reason_none'], '1', '1', '£3.00', '£0.00', '£0.00', '£3.00']], self::rows($page, 'repl-by-reason'));
        self::assertSame([[Words::PROFIT['repl_kind_free'], '2', '2', '£6.00', '£0.00', '£0.00', '£6.00'], [Words::PROFIT['repl_kind_paid'], '1', '1', '£3.00', '£0.00', '£8.00',
            '-£5.00']], self::rows($page, 'repl-by-kind'));
        self::assertStringContainsString(Words::say('PROFIT', 'repl_no_reason', 1, 3), $t, 'the plain line while reasons are not sent');
        // the list: newest first, each order a link to its page
        $list = self::rows($page, 'repl-list');
        self::assertCount(3, $list);
        self::assertSame(['9400001', '9400005'], [$list[0][2], $list[0][3]], 'the paid replacement: its original and itself');
        // (its own courier: no parcel yet, its delivery method DPD)
        self::assertSame([Words::PROFIT['repl_reason_damaged'], Words::PROFIT['repl_kind_paid'], Words::PROFIT['repl_courier_dpd'], Words::PROFIT['repl_courier_dpd'], '1', '£3.00',
            '£0.00', '£8.00', '-£5.00'], array_slice($list[0], 4));
        self::assertStringContainsString(Words::PROFIT['repl_worked_out'], implode(' ', $list[2]), 'a kind not sent says it is worked out');
        $hrefs = $page->hrefs();
        foreach (['9400001', '9400003', '9400004', '9400005'] as $ref) {
            self::assertContains('/ui/profit/orders/view?store=' . $ch . '&ref=' . $ref, $hrefs, "{$ref}: its page");
        }
        // the files: the list's rows, same columns
        $csv = $web->get('/ui/profit/replacements.csv', $q);
        self::assertSame(200, $csv->status, $csv->describe());
        self::assertStringStartsWith('text/csv', (string) $csv->header('Content-Type'));
        $rows = self::csvRows($csv);
        self::assertCount(3, $rows);
        self::assertSame(['date' => '2026-12-14', 'shop' => 'VAPEANDGO test site', 'original_order' => '9400001', 'replacement_order' => '9400005', 'reason' => Words::PROFIT['repl_reason_damaged'],
            'free_or_paid' => Words::PROFIT['repl_kind_paid'], 'free_or_paid_sent' => 'yes', 'original_courier' => Words::PROFIT['repl_courier_dpd'],
            'replacement_courier' => Words::PROFIT['repl_courier_dpd'], 'units' => '1', 'goods_cost' => '3.00', 'postage' => '0.00', 'postage_estimated' => '0.00',
            'postage_not_billed' => 'no', 'paid_by_customer' => '8.00', 'net_cost' => '-5.00', 'cost_not_complete' => 'no'], $rows[0]);
        $xlsx = $web->get('/ui/profit/replacements.xlsx', $q);
        self::assertSame(200, $xlsx->status, $xlsx->describe());
        self::assertStringStartsWith('PK', $xlsx->body, 'an Excel file');
        // another day: nothing; a job without profit.view: refused
        self::assertStringContainsString(Words::PROFIT['repl_none'], self::text($web->get('/ui/profit/replacements', ['period' => 'choose', 'from' => '2026-12-01',
            'to' => '2026-12-01', 'store' => (string) $ch])));
        $rev = $this->signIn($this->uiUser('reviewer'));
        foreach (['/ui/profit/replacements', '/ui/profit/replacements.csv', '/ui/profit/replacements.xlsx'] as $path) {
            self::assertSame(403, $rev->get($path)->status, $path);
        }
    }

    /**
     * The final review C6 (Codex L1): the files name the original as the page does: its order number when it has one, else the shop's ref of it
     * (an order stored with no order number exported blank).
     */
    public function testTheFilesNameAnOriginalWithNoOrderNumberByItsRef(): void
    {
        $site = $this->site('vapeandgo');
        $a = $this->item('legacy', 0, 'Pod flavour A');
        self::price($a, 30000);
        $this->listing($site, '9300001', $a);
        $ch = (int) $site->channelId;
        $s = new OrderSnapshots(self::$db, static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-15 10:00:00', Clock::utc()));
        $s->store($ch, '9400011', self::body('', [self::sl('9500011', 1200)], ['paid_at' => '2026-12-13T10:00:00Z']), 'api');
        $s->store($ch, '9400012', self::body('9400012', [self::sl('9500012', 0, ['free' => true])], ['parent_ref' => '9400011', 'gateway' => 'office', 'grand_inc' => 0]), 'api');
        self::assertSame('', (string) self::$db->value("SELECT order_no FROM sale_order WHERE channel_id = ? AND order_ref = '9400011'", [$ch]), 'stored with no number');
        $web = $this->signIn($this->uiUser('finance'));
        $q = ['period' => 'choose', 'from' => '2026-12-14', 'to' => '2026-12-14', 'store' => (string) $ch];
        $list = self::rows($web->get('/ui/profit/replacements', $q), 'repl-list');
        self::assertSame(['9400011', '9400012'], [$list[0][2] ?? null, $list[0][3] ?? null], 'the page: its ref');
        $csv = self::csvRows($web->get('/ui/profit/replacements.csv', $q));
        self::assertSame(['9400011', '9400012'], [$csv[0]['original_order'] ?? null, $csv[0]['replacement_order'] ?? null], 'the file: its ref, as the page');
    }
}
