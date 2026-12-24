<?php

declare(strict_types=1);

namespace CW\Tests\Integration\UiKernel;

use CW\Tests\Integration\Reorder\ReorderFixtures;
use CW\Tests\Support\KernelBrowser;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\UiResponse;
use CW\Ui\Words;

/**
 * The reorder screens through the real /ui kernel as cw_app (spec §8.1, §9.3; I68) — the owner's step "a reorder list for a
 * brand -> draft PO": the list filtered by brand with its "Why" (the stockpiling window named), "create draft PO" (303 to
 * the PO editor with the lines; the same form twice: one draft; several suppliers: the list with the new drafts and what was
 * skipped), the truncation guard, the read-only reviewer and the refused desk, an item's settings (and the version
 * conflict), a brand factor, the anomaly windows, Recalculate and the CSV.
 */
final class ReorderScreensTest extends KernelUiTestCase
{
    use ReorderFixtures;

    protected function tearDown(): void
    {
        $this->cleanReorderFixtures();
        parent::tearDown();
    }

    /** @return array<string, mixed> the scenario with the stockpiling window, rebuilt */
    private function scenario(): array
    {
        $s = $this->listScenario();
        $this->stockpiling();
        $this->builder()->rebuild();
        $this->refreshLines(); // pack G: the list reads the stored lines
        return $s;
    }

    /** @return list<string> the item codes of the list's rows, in order */
    private static function codes(UiResponse $r): array
    {
        $out = [];
        foreach ((new \DOMXPath($r->dom()))->query('//table[contains(@class, "reorder")]/tbody/tr/th/a[contains(@class, "o-name")]') ?: [] as $a) {
            $out[] = trim((string) $a->textContent);
        }
        return $out;
    }

    private static function skuCode(int $sku): string
    {
        return sprintf('CW-%06d', $sku);
    }

    public function testTheBuyerFiltersABrandReadsWhyAndCreatesADraft(): void
    {
        $s = $this->scenario();
        $web = $this->signIn($this->uiUser('buyer'));
        $page = $web->get('/ui/purchasing/reorder', ['brand' => 'Elux']);
        self::assertSame(200, $page->status, $page->describe());
        self::assertSame([self::skuCode($s['a']), self::skuCode($s['b']), self::skuCode($s['d'])], self::codes($page), 'Elux lines to order, the most sold a day first (RF1)');
        self::assertStringContainsString('9 excluded: Pre-duty stockpiling 14–22 Sep', $page->text(), 'Show the maths names the stockpiling window');
        self::assertStringContainsString('Left out: Pre-duty stockpiling 14–22 Sep', $page->text(), 'the plain Why names it too (F308)');
        self::assertStringContainsString(Words::say('REORDER', 'data_from', (string) self::$db->value("SELECT name FROM channel WHERE code = 'vapeandgo'"), '1 Jun 2026',
            '1 Oct 2026'), $page->text());
        self::assertStringNotContainsString('∞', $page->text(), 'no sales: "no sales", never ∞ (F318)');
        // Pack C: + Invoices and Returns (a buyer reads them).
        self::assertSame([['Suppliers', '/ui/purchasing/suppliers', false], ['Purchase orders', '/ui/purchasing/orders', false], ['Purchase invoices', '/ui/purchasing/invoices', false],
            ['Purchase returns', '/ui/purchasing/returns', false], ['Reorder', null, true]],
            array_map(static fn (array $t): array => [$t['label'], $t['href'], $t['current']], self::sectionTabs($page)), 'Purchases › Reorder');
        self::assertSame(['Suggestions', 'Brands', 'Anomalies', 'Sales history', 'Suppliers', 'Low-stock warnings'], array_column(self::segments($page), 'label'));
        self::assertSame('Suggestions', self::segments($page)[0]['current'] ? 'Suggestions' : null);
        // The report (docs/decisions.md W9.11): the lines grouped, ONE "Create draft orders", in the bar at the bottom of the list.
        $xp = new \DOMXPath($page->dom());
        $groups = array_map(static fn (\DOMNode $b): string => trim((string) $b->textContent), iterator_to_array($xp->query('//main//div[contains(@class, "doc-group")]/h3/button') ?: []));
        self::assertSame(Words::REORDER['group_urgent'], $groups[0] ?? null, 'what will run out first');
        self::assertSame([], array_diff($groups, [Words::REORDER['group_urgent'], Words::REORDER['group_buy'], Words::REORDER['group_enough']]));
        self::assertSame(1, $xp->query('//button[normalize-space(.)="' . Words::REORDER['create'] . '"]')->length, 'one Create draft orders');
        self::assertSame(1, $xp->query('//form[@action="/ui/purchasing/reorder/draft"]/div[@class="doc-bar"]/button[contains(@class, "primary")]')->length);
        $form = $page->form('/ui/purchasing/reorder/draft');
        self::assertSame('3', $form['row_count']);
        self::assertSame(['pick_' . $s['a'], 'pick_' . $s['b']], array_values(array_filter(array_keys($form), static fn (string $k): bool => str_starts_with($k, 'pick_'))),
            'the lines with packs that can be ordered are ticked (list order); D has no main supplier: its box is shut (CW-1303, RF6)');
        $form['pick_' . $s['d']] = '1'; // as a page drawn before D lost its supplier sends it
        self::assertSame('5', $form['packs_' . $s['a']]);
        // Elux: A and B at S1, D has no supplier -> one draft and D skipped: back to the list with the new draft and the skipped item.
        $form['packs_' . $s['a']] = '6';
        $r = $web->post('/ui/purchasing/reorder/draft', $form);
        self::assertSame(303, $r->status, $r->describe());
        self::assertMatchesRegularExpression('#^/ui/purchasing/reorder\?notice=drafts&drafts=\d+&skipped=' . $s['d'] . '&brand=Elux$#', (string) $r->location());
        $done = $web->follow($r);
        self::assertSame(200, $done->status);
        self::assertStringContainsString(Words::REORDER_NOTICE['drafts'], $done->text());
        self::assertStringContainsString('– 2 products, £294.00', $done->text(), 'A 6 boxes × £45 + B 3 packs × £8');
        self::assertStringContainsString('Elux Legend Mint ' . self::skuCode($s['d']) . ' – ' . Words::REORDER['skip_no_supplier'], $done->text());
        // The same form again: the same drafts (one effect).
        $again = $web->post('/ui/purchasing/reorder/draft', $form);
        self::assertSame($r->location(), $again->location());
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM purchase_order WHERE source = 'reorder'"));

        // One supplier, nothing skipped: straight to the PO editor with the line.
        $page = $web->get('/ui/purchasing/reorder', ['supplier' => (string) $s['s2']['id']]);
        $r = $web->post('/ui/purchasing/reorder/draft', $page->form('/ui/purchasing/reorder/draft'));
        self::assertSame(303, $r->status, $r->describe());
        self::assertMatchesRegularExpression('#^/ui/purchasing/orders/(\d+)\?notice=created$#', (string) $r->location());
        $editor = $web->follow($r);
        self::assertSame(200, $editor->status);
        self::assertStringContainsString('MARY-C', $editor->text());
        self::assertTrue($editor->hasForm('/lines'), 'the creator gets the editor');
        $id = (int) preg_replace('#\D#', '', (string) parse_url((string) $r->location(), PHP_URL_PATH));
        self::assertSame([[20, 120]], array_map('array_values', self::$db->all('SELECT packs, suggested_units FROM po_line WHERE document_id = ?', [$id])));
    }

    public function testTheGuardsAndTheRoles(): void
    {
        $s = $this->scenario();
        $web = $this->signIn($this->uiUser('buyer'));
        $form = $web->get('/ui/purchasing/reorder')->form('/ui/purchasing/reorder/draft');
        unset($form['packs_' . $s['a']]);
        $r = $web->post('/ui/purchasing/reorder/draft', $form);
        self::assertSame(400, $r->status);
        self::assertSame('form_truncated', $r->errorCode());
        $form = $web->get('/ui/purchasing/reorder')->form('/ui/purchasing/reorder/draft');
        foreach (array_keys($form) as $k) {
            if (str_starts_with($k, 'pick_')) {
                unset($form[$k]);
            }
        }
        $r = $web->post('/ui/purchasing/reorder/draft', $form);
        self::assertSame(422, $r->status);
        self::assertStringContainsString(Words::BUY_ERROR['nothing_picked'], $r->text());
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM purchase_order'));

        $reviewer = $this->signIn($this->uiUser('reviewer'));
        $page = $reviewer->get('/ui/purchasing/reorder');
        self::assertSame(200, $page->status);
        self::assertFalse($page->hasForm('/ui/purchasing/reorder/draft'), 'no create form for a reviewer');
        self::assertFalse($page->hasForm('/ui/purchasing/reorder/recalculate'));
        self::assertGreaterThan(0, count(self::codes($page)), 'the list is readable');
        $t = $this->token($reviewer);
        self::assertSame(403, $reviewer->post('/ui/purchasing/reorder/draft', ['csrf' => $t, 'row_count' => '0', 'form_key' => str_repeat('a', 32)])->status);
        self::assertSame(403, $reviewer->post('/ui/purchasing/reorder/recalculate', ['csrf' => $t])->status);
        self::assertSame(403, $reviewer->post('/ui/purchasing/reorder/items/' . $s['a'], ['csrf' => $t, 'version' => '0'])->status);
        $item = $reviewer->get('/ui/purchasing/reorder/items/' . $s['a']);
        self::assertSame(200, $item->status);
        self::assertFalse($item->hasForm('/ui/purchasing/reorder/items/'));
        $desk = $this->signIn($this->uiUser('purchasing_desk'));
        foreach (['/ui/purchasing/reorder', '/ui/purchasing/reorder.csv', '/ui/purchasing/reorder/brands', '/ui/purchasing/sales-history'] as $path) {
            self::assertSame(403, $desk->get($path)->status, $path);
        }
    }

    public function testItemSettingsWithTheVersionConflict(): void
    {
        $s = $this->scenario();
        $web = $this->signIn($this->uiUser('buyer'));
        $page = $web->get('/ui/purchasing/reorder/items/' . $s['a']);
        self::assertSame(200, $page->status, $page->describe());
        self::assertStringContainsString(Words::REORDER_ITEM['days'], $page->text());
        self::assertStringContainsString(Words::say('REORDER_ITEM', 'no', 'Pre-duty stockpiling (+43% units/day)'), $page->text());
        self::assertStringContainsString('Need 120 → 5 × box of 24 = 120', $page->text(), 'the maths');
        self::assertStringContainsString('So buy 120 → 5 packs of 24 = 120.', $page->text(), 'the plain Why (F308)');
        $form = $page->form('/ui/purchasing/reorder/items/' . $s['a']);
        self::assertSame('0', $form['version']);
        $form['demand_factor'] = '0.85';
        $form['safety_days'] = '7';
        $r = $web->post('/ui/purchasing/reorder/items/' . $s['a'], $form);
        self::assertSame(303, $r->status, $r->describe());
        $after = $web->follow($r);
        self::assertStringContainsString(Words::REORDER_NOTICE['item_saved'], $after->text());
        self::assertStringContainsString('item factor 0.85 → 10.2/day', $after->text());
        self::assertStringContainsString('Expected to sell 15% fewer (this product\'s setting): about 10.2 a day.', $after->text());
        self::assertSame(['0.85', 7, 1], array_values(array_map(static fn (mixed $v): mixed => is_int($v) ? $v : (string) $v,
            (array) self::$db->one('SELECT demand_factor, safety_days, version FROM item_reorder WHERE sku_id = ?', [$s['a']]))));
        // The same (stale) form again: 409, the page redrawn with the current values.
        $form['safety_days'] = '9';
        $r = $web->post('/ui/purchasing/reorder/items/' . $s['a'], $form);
        self::assertSame(409, $r->status);
        self::assertStringContainsString(Words::BUY_ERROR['version_conflict_settings'], $r->text());
        self::assertSame('7', $r->form('/ui/purchasing/reorder/items/' . $s['a'])['safety_days']);
        // A bad value: 422, what was typed is kept.
        $form = $r->form('/ui/purchasing/reorder/items/' . $s['a']);
        $form['max_stock'] = '1';
        $form['min_stock'] = '5';
        $bad = $web->post('/ui/purchasing/reorder/items/' . $s['a'], $form);
        self::assertSame(422, $bad->status);
        self::assertStringContainsString('The maximum stock is below the minimum stock. Nothing was saved.', $bad->text());
        self::assertSame('1', $bad->form('/ui/purchasing/reorder/items/' . $s['a'])['max_stock']);
    }

    public function testBrandsAnomaliesRecalculateAndCsv(): void
    {
        $s = $this->scenario();
        $web = $this->signIn($this->uiUser('buyer'));
        $brands = $web->get('/ui/purchasing/reorder/brands', ['brand' => 'Elux']);
        self::assertSame(200, $brands->status, $brands->describe());
        $form = $brands->form('/ui/purchasing/reorder/brands');
        self::assertSame(['Elux', '0'], [$form['brand'], $form['version']]);
        $form['demand_factor'] = '0.80';
        $r = $web->post('/ui/purchasing/reorder/brands', $form);
        self::assertSame(303, $r->status, $r->describe());
        self::assertStringContainsString(Words::REORDER_NOTICE['brand_saved'], $web->follow($r)->text());
        self::assertSame('0.80', (string) self::$db->value("SELECT demand_factor FROM reorder_brand WHERE brand = 'Elux'"));
        self::assertSame(409, $web->post('/ui/purchasing/reorder/brands', $form)->status, 'version 0 again');

        // Anomaly windows: add (one per form), end, end again.
        $page = $web->get('/ui/purchasing/reorder/anomalies');
        self::assertStringContainsString('Pre-duty stockpiling (+43% units/day)', $page->text());
        $add = $page->form('/ui/purchasing/reorder/anomalies');
        $add = ['date_from' => '2026-09-23', 'date_to' => '2026-09-24', 'brand' => 'Elux', 'label' => 'Elux 6 for £10', 'channel_id' => (string) $s['vpg']] + $add;
        $r = $web->post('/ui/purchasing/reorder/anomalies', $add);
        self::assertSame(303, $r->status, $r->describe());
        self::assertSame($r->location(), $web->post('/ui/purchasing/reorder/anomalies', $add)->location(), 'the same form twice: one window');
        $id = (int) self::$db->value("SELECT id FROM demand_anomaly WHERE label = 'Elux 6 for £10'");
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM demand_anomaly WHERE label = 'Elux 6 for £10'"));
        $fresh = $web->get('/ui/purchasing/reorder/anomalies')->form('/ui/purchasing/reorder/anomalies');
        $bad = $web->post('/ui/purchasing/reorder/anomalies', ['date_from' => '2026-01-01', 'date_to' => '2026-12-31', 'label' => 'too long', 'csrf' => $fresh['csrf'],
            'form_key' => $fresh['form_key']] + $add);
        self::assertSame(422, $bad->status);
        self::assertStringContainsString('A window covers at most 93 days. Nothing was saved.', $bad->text());
        $t = $this->token($web);
        $end = $web->post("/ui/purchasing/reorder/anomalies/{$id}/end", ['csrf' => $t]);
        self::assertSame(303, $end->status);
        self::assertStringContainsString(Words::REORDER_NOTICE['anomaly_ended'], $web->follow($end)->text());
        $again = $web->post("/ui/purchasing/reorder/anomalies/{$id}/end", ['csrf' => $t]);
        self::assertSame(409, $again->status);
        self::assertStringContainsString(Words::BUY_ERROR['anomaly_ended'], $again->text());

        // Recalculate, then the CSV with every line and its Why.
        $r = $web->post('/ui/purchasing/reorder/recalculate', ['csrf' => $t]);
        self::assertSame(303, $r->status, $r->describe());
        self::assertSame('/ui/purchasing/reorder?notice=recalculated', $r->location());
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'reorder.recalculate'"));
        $csv = $web->get('/ui/purchasing/reorder.csv', ['show' => 'all']);
        self::assertSame(200, $csv->status);
        self::assertStringContainsString('attachment; filename="reorder.csv"', (string) $csv->header('content-disposition'));
        $rows = array_map(static fn (string $l): array => str_getcsv($l, ',', '"', ''), array_values(array_filter(preg_split('/\r\n/', substr($csv->body, 3)) ?: [])));
        self::assertSame(['item', 'name', 'brand', 'supplier', 'supplier_code', 'demand_per_day', 'rate', 'rate_raw_30'], array_slice($rows[0], 0, 8));
        self::assertCount(6, $rows, 'the header and every item (show=all)');
        $byCode = array_column(array_slice($rows, 1), null, 0);
        self::assertSame('12.0000', $byCode[self::skuCode($s['a'])][7], 'rate_raw_30: the plain average, stockpiling included');
        self::assertStringContainsString('brand factor 0.80', $byCode[self::skuCode($s['a'])][29]);

        // Review finding (I84): a catalogue too big to rebuild inside a UI request is refused with a pointer to the server tool.
        $vpg = (int) self::$db->value("SELECT id FROM channel WHERE code = 'vapeandgo'");
        $digits = '(SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 '
            . 'UNION ALL SELECT 8 UNION ALL SELECT 9)';
        self::$db->exec("INSERT INTO sku (name) SELECT CONCAT('Bulk item ', a.d * 1000 + b.d * 100 + c.d * 10 + e.d) FROM {$digits} a, {$digits} b, {$digits} c, {$digits} e "
            . 'WHERE a.d * 1000 + b.d * 100 + c.d * 10 + e.d BETWEEN 1 AND 3001');
        self::$db->exec("UPDATE sku SET code = CONCAT('CW-', LPAD(id, 6, '0')) WHERE code IS NULL AND name LIKE 'Bulk item %'");
        self::$db->exec("INSERT INTO channel_listing (channel_id, external_variant_id, sku_id, units_per_item, status) SELECT ?, CONCAT('bulk-', id), id, 1, 'mapped' "
            . "FROM sku WHERE name LIKE 'Bulk item %'", [$vpg]);
        $big = $web->post('/ui/purchasing/reorder/recalculate', ['csrf' => $t]);
        self::assertSame(409, $big->status, $big->describe());
        self::assertStringContainsString(Words::REORDER['demand'], Words::BUY_ERROR['rebuild_on_server']);
        self::assertStringContainsString('Too many products to work this out here', $big->text());
        self::assertStringNotContainsString('bin/', $big->text(), 'no server command on a screen (rule 12)');
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'reorder.recalculate'"), 'nothing rebuilt');
    }

    public function testTheLayoutOfAnEmptyList(): void
    {
        $web = $this->signIn($this->uiUser('purchasing_manager'));
        // CW-1211 (0102, D11): stores are named for CW's own record: the list says the record is awaited, never "ask for a load"
        $page = $web->get('/ui/purchasing/reorder');
        self::assertSame(200, $page->status, $page->describe());
        self::assertStringContainsString(Words::REORDER['own_waiting'], $page->text());
        self::assertStringNotContainsString(Words::REORDER['no_data_text'], $page->text());
        $this->setting('reorder.own_sales_stores', '""');
        $page = $web->get('/ui/purchasing/reorder');
        self::assertSame(200, $page->status, $page->describe());
        self::assertStringContainsString(Words::REORDER['no_data'], $page->text());
        self::assertStringContainsString(Words::REORDER['none'], $page->text());
        self::assertTrue($page->hasForm('/ui/purchasing/reorder/recalculate'));
        self::assertInstanceOf(KernelBrowser::class, $web);
    }
}
