<?php

declare(strict_types=1);

namespace CW\Tests\Integration\UiKernel;

use CW\Tests\Integration\Reorder\ReorderFixtures;
use CW\Tests\Support\KernelUiTestCase;
use CW\Ui\Words;

/**
 * Reorder's list as drawn (the owner, 23 Dec 2026: "check live page alignment"; docs/decisions.md RL1): the state is said once, by the group's
 * heading; "Why this amount?" opens under the product; the tick stands beside the amount; every row has the head's columns; a line without a
 * price shows a dash.
 */
final class ReorderLookScreensTest extends KernelUiTestCase
{
    use ReorderFixtures;

    protected function tearDown(): void
    {
        $this->cleanReorderFixtures();
        parent::tearDown();
    }

    public function testTheListsColumnsTheTickAndTheWhy(): void
    {
        $this->listScenario();
        $this->builder()->rebuild();
        $this->refreshLines();
        $r = Words::REORDER;
        foreach (['buyer' => true, 'reviewer' => false] as $role => $buys) {
            $page = $this->signIn($this->uiUser($role))->get('/ui/purchasing/reorder');
            self::assertSame(200, $page->status, $page->describe());
            $xp = new \DOMXPath($page->dom());
            $cols = $buys ? [$r['product'], $r['sells_a_day'], $r['have'], $r['buy'], $r['suggest'], $r['value_label']]
                : [$r['product'], $r['sells_a_day'], $r['have'], $r['suggest'], $r['value_label']];
            $tables = iterator_to_array($xp->query('//table[contains(@class, "reorder")]') ?: []);
            self::assertNotSame([], $tables, $role);
            $rows = 0;
            foreach ($tables as $t) {
                $head = array_map(static fn (\DOMNode $c): string => trim((string) $c->textContent), iterator_to_array($xp->query('thead/tr/th', $t) ?: []));
                self::assertSame($cols, $head, $role . ': no State and no Why column, the tick beside the amount');
                foreach ($xp->query('tbody/tr', $t) ?: [] as $tr) {
                    $rows++;
                    $labels = array_map(static fn (\DOMNode $c): string => $c instanceof \DOMElement ? $c->getAttribute('data-label') : '', iterator_to_array($xp->query('td', $tr) ?: []));
                    self::assertSame(array_slice($cols, 1), $labels, $role . ': a row has the head\'s columns, in its order');
                    self::assertSame(1, $xp->query('th/div[@class="rl-more"]/details[@class="why"]/summary[normalize-space(.)="' . $r['why'] . '"]', $tr)->length, 'why, under the product, on a line of its own');
                    self::assertSame(1, $xp->query('th/div[@class="rl-more"]/details[@class="why"]/details[contains(@class, "maths")]', $tr)->length, 'the maths inside it');
                    self::assertSame(0, $xp->query('th/details', $tr)->length, 'none beside the badges');
                    self::assertSame(1, $xp->query('td[last()]/span[@data-rl-cost]', $tr)->length, 'the cost, which follows the amount typed');
                    self::assertSame(0, $xp->query('td//details', $tr)->length);
                    self::assertNotSame('', trim((string) $xp->query('td[last()]', $tr)->item(0)?->textContent), 'the cost, or a dash');
                    self::assertSame($buys ? 1 : 0, $xp->query('td/label/input[starts-with(@name, "pick_")]', $tr)->length);
                }
            }
            self::assertGreaterThan(0, $rows, $role);
        }
    }

    /**
     * The layout of Reorder's list is its own: a class of its own on its table and on every rule made for it, so Low stock (the same `stack list board
     * reorder`) looks as it did before. The four rules both share are the ones there were.
     */
    public function testReordersLayoutIsItsOwnAndLowStockKeepsItsLook(): void
    {
        $s = $this->listScenario();
        self::$db->exec("INSERT INTO item_reorder (sku_id, low_stock_level, updated_actor) VALUES (?, 5, 'system:test') ON DUPLICATE KEY UPDATE low_stock_level = 5", [$s['a']]);
        $this->builder()->rebuild();
        $this->refreshLines();
        $web = $this->signIn($this->uiUser('buyer'));
        $tables = static fn (string $path): array => array_values(array_unique(array_map(static fn (\DOMNode $t): string => $t instanceof \DOMElement ? $t->getAttribute('class') : '',
            iterator_to_array((new \DOMXPath($web->get($path)->dom()))->query('//table[contains(@class, "reorder")]') ?: []))));
        self::assertSame(['stack list board doc-list reorder reorder-list'], $tables('/ui/purchasing/reorder'));
        self::assertSame(['stack list board reorder low-stock'], $tables('/ui/purchasing/reorder/low-stock'));
        $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(dirname(__DIR__, 3) . '/public/ui/assets/app.css'));
        preg_match_all('/[^{}\n]*\.reorder(?![\w-])[^{}]*\{[^}]*\}/', $css, $m);
        self::assertSame(['table.reorder input.packs { width: 6rem; }',
            'table.reorder tr.urgent > th:first-of-type, table.reorder tr.urgent > td:first-child { border-left-color: var(--block-icon); }',
            'table.list.reorder .o-line { max-width: none; }', 'table.list.reorder .chip { margin: 4px 4px 0 0; }'], array_map('trim', $m[0]), 'as before CW-1305');
        self::assertStringContainsString('table.list.reorder-list th.c-item { width: 100%; }', $css);
    }

    public function testALineWithoutAPriceShowsADash(): void
    {
        $s = $this->listScenario();
        $this->builder()->rebuild();
        $this->refreshLines();
        self::$db->exec("UPDATE reorder_line_detail SET line = JSON_SET(line, '$.pack_price', NULL, '$.value_e4', NULL, '$.price_from', NULL) WHERE sku_id = ?", [$s['a']]);
        $page = $this->signIn($this->uiUser('buyer'))->get('/ui/purchasing/reorder');
        self::assertSame(200, $page->status, $page->describe());
        $cell = (new \DOMXPath($page->dom()))->query('//tr[th/a[@href="/ui/purchasing/reorder/items/' . $s['a'] . '"]]/td[last()]')->item(0);
        self::assertSame('–', trim((string) $cell?->textContent));
    }
}
