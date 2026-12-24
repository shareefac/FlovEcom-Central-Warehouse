<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Reorder;

use CW\Reorder\DraftPos;
use CW\Reorder\ReorderLines;
use CW\Reorder\ReorderList;
use CW\Reorder\ReorderMath;
use CW\Reorder\ReorderRefresh;

/**
 * CW-1303, best sellers first (docs/decisions.md RF1) and single items in 5s (RF2) on the stored list: the SQL that orders and chooses the lines is
 * ReorderMath's own order and amounts, on 2,000 random lines, for the usual list and for every number of days from 1 to 60; the refresh stores the
 * step and a change of the setting reaches the list at the next refresh; a draft order's lines stand in the list's order.
 */
final class ReorderFivesListTest extends ReorderTestCase
{
    private function stored(): ReorderLines
    {
        return new ReorderLines(self::$db);
    }

    public function testTheSqlOrdersAndRoundsExactlyAsReorderMath(): void
    {
        mt_srand(20261224);
        $n = 2_000;
        foreach (array_chunk(range(1, $n), 500) as $part) {
            self::$db->exec('INSERT INTO sku (name) VALUES ' . implode(', ', array_fill(0, count($part), '(?)')), array_map(static fn (int $i): string => "Fives {$i}", $part));
        }
        $ids = array_map('intval', self::$db->column("SELECT id FROM sku WHERE name LIKE 'Fives %' ORDER BY id"));
        self::assertCount($n, $ids);
        $rows = [];
        $params = [];
        foreach ($ids as $id) {
            $single = mt_rand(0, 3) > 0; // three in four bought singly, as on the real list
            $r = ['sku_id' => $id,
                // Few different rates, so the days left and the item decide too; one in six without sales.
                'rate_e4' => mt_rand(0, 5) === 0 ? 0 : [900, 3_000, 5_000, 10_000, 12_500, 40_000, 77_700, 123_456][mt_rand(0, 7)], 'factor_e2' => [100, 100, 100, 85, 150][mt_rand(0, 4)],
                'lead' => mt_rand(0, 6), 'safety' => mt_rand(0, 9), 'available' => mt_rand(-30, 60),
                'min_stock' => mt_rand(0, 9) === 0 ? mt_rand(0, 40) : null, 'max_stock' => mt_rand(0, 9) === 0 ? mt_rand(40, 90) : null,
                'upp' => $single ? 1 : [1, 6, 10, 24][mt_rand(0, 3)], 'moq' => $single || mt_rand(0, 1) === 0 ? 1 : mt_rand(1, 4), 'mult' => $single || mt_rand(0, 1) === 0 ? 1 : mt_rand(1, 3),
                'rounding' => mt_rand(0, 3) === 0 ? 'nearest' : 'up', 'never' => mt_rand(0, 19) === 0, 'pack_price_e4' => mt_rand(0, 4) === 0 ? null : mt_rand(0, 200_000),
                'round_to' => [5, 5, 5, 5, 10, 12, 1, null][mt_rand(0, 7)]];
            $u = self::mathFor($r, 7);
            $rows[$id] = $r + ['urgent' => $u['urgent'], 'd_e6' => $u['d_e6'], 'cover_now_e1' => $u['cover_now_e1'], 'usual' => $u['packs']];
            array_push($params, $id, $u['packs'] > 0 ? 1 : 0, $u['urgent'] ? 1 : 0, $r['never'] ? 1 : 0, $u['cover_now_e1'] === null ? 1 : 0, $u['cover_now_e1'] ?? 0, $u['value_e4'] ?? 0,
                $u['d_e6'], $r['lead'], $r['safety'], $r['available'], $r['min_stock'], $r['max_stock'], $r['upp'], $r['moq'], $r['mult'], $r['rounding'] === 'nearest' ? 1 : 0,
                $r['pack_price_e4'], $r['round_to']);
        }
        foreach (array_chunk($params, 19 * 500) as $part) {
            self::$db->exec('INSERT INTO reorder_line (sku_id, listed, need, urgent, below_safety, never_suggested, no_demand, cover_now_e1, value_e4, safety_stock, available, line_hash, read_at, '
                . 'changed_at, d_e6, lead_days, safety_days, stock_position, min_stock, max_stock, units_per_pack, moq_packs, multiple_packs, round_nearest, pack_price_e4, round_to) VALUES '
                . implode(', ', array_fill(0, intdiv(count($part), 19), "(?, 1, ?, ?, 0, ?, ?, ?, ?, 0, 0, '" . sha1('x') . "', '2026-12-24 10:00:00', '2026-12-24 10:00:00', "
                    . '?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')), $part);
        }
        // The usual list, to buy and every product.
        $all = array_values($rows);
        usort($all, ReorderMath::compare(...));
        self::assertSame(array_column($all, 'sku_id'), $this->stored()->ids(['show' => 'all']), 'every product, in order');
        $buy = array_values(array_filter($all, static fn (array $r): bool => $r['usual'] > 0));
        self::assertGreaterThan(500, count($buy));
        self::assertSame(array_column($buy, 'sku_id'), $this->stored()->ids([]), 'to buy, in order');
        // Every number of days from 1 to 60: which lines, their order (the same as the usual list's: sales a day do not depend on the days), their packs and cost.
        $rounded = 0;
        for ($days = 1; $days <= 60; $days++) {
            $want = [];
            $wantE4 = 0;
            foreach ($all as $r) {
                $m = self::mathFor($r, $days);
                if ($m['packs'] > 0) {
                    $want[(int) $r['sku_id']] = $m['packs'];
                    $wantE4 += $m['value_e4'] ?? 0;
                    $rounded += $m['round_applied'] ? 1 : 0;
                }
            }
            self::assertSame(array_keys($want), $this->stored()->ids(['buy_for' => $days]), "bought for {$days} days: the lines and their order");
            self::assertSame($want, self::packsInSql($days), "bought for {$days} days: the packs");
        }
        self::assertGreaterThan(10_000, $rounded, 'the rule did something');
    }

    /** @param array<string, mixed> $r @return array<string, mixed> ReorderMath's line of a random row bought for $days */
    private static function mathFor(array $r, int $days): array
    {
        return ReorderMath::line(['rate_e4' => $r['rate_e4'], 'factor_e2' => $r['factor_e2'], 'lead' => $r['lead'], 'review' => $days, 'safety' => $r['safety'], 'min_stock' => $r['min_stock'],
            'max_stock' => $r['max_stock'], 'available' => $r['available'], 'on_order' => 0, 'in_drafts' => 0, 'upp' => $r['upp'], 'moq' => $r['moq'], 'mult' => $r['mult'],
            'rounding' => $r['rounding'], 'never' => $r['never'], 'pack_price_e4' => $r['pack_price_e4'], 'round_to' => $r['round_to'] ?? 1]);
    }

    /** The packs the list's own SQL gives each line for $days (its private texts, read as they are). @return array<int, int> in list order */
    private static function packsInSql(int $days): array
    {
        $c = new \ReflectionClass(ReorderLines::class);
        [$sql, $params] = $c->getMethod('buyForSql')->invoke(null, ['buy_for' => $days], $days);
        $packs = (string) $c->getConstant('PACKS_N');
        $out = [];
        foreach (self::$db->all('SELECT ' . $c->getConstant('HINT_N') . " k.sku_id, {$packs} AS packs FROM {$sql} WHERE {$packs} > 0 ORDER BY k.urgent DESC, k.d_e6 DESC, k.cover_now_e1, k.sku_id",
            $params) as $r) {
            $out[(int) $r['sku_id']] = (int) $r['packs'];
        }
        return $out;
    }

    /** The scenario's one product bought singly (D: 1 a day, no supplier) is suggested in 5s; the setting's change reaches the list with the refresh. */
    public function testTheRefreshStoresTheStepAndASettingChangeReachesTheList(): void
    {
        $s = $this->listScenario();
        $line = fn (array $f = []): array => array_column($this->stored()->page(ReorderList::filters($f), 1, 200)['lines'], null, 'sku_id')[$s['d']];
        self::assertSame([14, 15, 15, true, 5], [$line()['need'], $line()['packs'], $line()['units'], $line()['round_applied'], $line()['round_to']]);
        self::assertSame([5, 5, 5, 5, 5], array_map('intval', self::$db->column('SELECT round_to FROM reorder_line WHERE listed = 1')), 'the setting on every line, where it applies or not');
        $this->setting('reorder.round_to', '1');
        self::assertSame(15, $line()['packs'], 'not before the refresh');
        self::assertSame([21, 20], [$line(['buy_for' => '14'])['need'], $line(['buy_for' => '14'])['packs']], 'bought for other days: the step it was stored with, as the SQL uses');
        self::assertSame(5, (new ReorderRefresh(self::$db, $this->pos))->all()['changed'], 'every line written again');
        self::assertSame([14, 14, false, 21], [$line()['need'], $line()['packs'], $line()['round_applied'], $line(['buy_for' => '14'])['packs']]);
    }

    /** The draft's lines stand as the list does (the fastest seller first), not by CW number. */
    public function testADraftsLinesFollowTheList(): void
    {
        $s = $this->listScenario();
        $si = (int) $this->reorderSupplierItem($s['buyer'], (int) $s['s1']['id'], $s['d'], 1, '3.00', ['is_preferred' => '1'])['id'];
        $this->refreshLines();
        $page = array_column($this->stored()->page(ReorderList::filters(['brand' => 'Elux']), 1, 200)['lines'], 'sku_id');
        self::assertSame([$s['a'], $s['b'], $s['d']], $page, 'A 12 a day, B 2, D 1: all run out');
        self::$db->exec('UPDATE reorder_demand SET rate = 30 WHERE sku_id = ?', [$s['d']]);
        $r = (new DraftPos(self::$db, $this->pos, $this->reorderList(), new ReorderRefresh(self::$db, $this->pos)))->create($s['buyer'],
            [['sku_id' => $s['a'], 'packs' => 5], ['sku_id' => $s['b'], 'packs' => 3], ['sku_id' => $s['d'], 'packs' => 15]]);
        self::assertSame([$s['d'], $s['a'], $s['b']], array_map('intval', self::$db->column('SELECT sku_id FROM document_line WHERE document_id = ? ORDER BY line_no',
            [$r['drafts'][0]['document_id']])), 'D sells 30 a day now: first');
        self::assertGreaterThan(0, $si);
    }
}
