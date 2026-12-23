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
                    self::assertSame(1, $xp->query('th/details[@class="why"]/summary[normalize-space(.)="' . $r['why'] . '"]', $tr)->length, 'why, under the product');
                    self::assertSame(1, $xp->query('th/details[@class="why"]/details[contains(@class, "maths")]', $tr)->length, 'the maths inside it');
                    self::assertSame(0, $xp->query('td//details', $tr)->length);
                    self::assertNotSame('', trim((string) $xp->query('td[last()]', $tr)->item(0)?->textContent), 'the cost, or a dash');
                    self::assertSame($buys ? 1 : 0, $xp->query('td/label/input[starts-with(@name, "pick_")]', $tr)->length);
                }
            }
            self::assertGreaterThan(0, $rows, $role);
        }
    }

    public function testALineWithoutAPriceShowsADash(): void
    {
        $s = $this->listScenario();
        $this->builder()->rebuild();
        $this->refreshLines();
        self::$db->exec('UPDATE reorder_line SET value_e4 = NULL WHERE sku_id = ?', [$s['a']]);
        self::$db->exec("UPDATE reorder_line_detail SET line = JSON_SET(line, '$.pack_price', NULL, '$.value_e4', NULL, '$.price_from', NULL) WHERE sku_id = ?", [$s['a']]);
        $page = $this->signIn($this->uiUser('buyer'))->get('/ui/purchasing/reorder');
        self::assertSame(200, $page->status, $page->describe());
        $cell = (new \DOMXPath($page->dom()))->query('//tr[th/a[@href="/ui/purchasing/reorder/items/' . $s['a'] . '"]]/td[last()]')->item(0);
        self::assertSame('–', trim((string) $cell?->textContent));
    }
}
