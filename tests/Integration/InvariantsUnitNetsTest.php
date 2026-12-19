<?php

declare(strict_types=1);

namespace CW\Tests\Integration;

use CW\Db;
use CW\Invariants;
use CW\Tests\Support\IntegrationTestCase;

/**
 * CW-1190: the nightly check's per-unit ledger nets (Invariants 4.) are worked out by the database, so PHP no longer holds every unit ever
 * sold. The findings are exactly those of the check before (every unit and every unit's ledger nets read into PHP at once - kept here as
 * before() to compare with) on made-up data over two shops: right, wrong and missing nets, rows at another place, units without an item,
 * ledger rows of units that are not there (before the first, between, after the last). Two rules are new on purpose: a unit id is compared
 * as the database compares it ('k5' and 'K5' are one unit, as reservation_unit's primary key says), and a held / allocated ledger row must
 * name its shop and its unit. The data is broken on purpose (written straight to the tables); the class has no invariant post-condition
 * (IntegrationTestCase).
 */
final class InvariantsUnitNetsTest extends IntegrationTestCase
{
    private const STATES = ['held', 'allocated', 'shipped', 'cancelled', 'released', 'returned'];

    /** @return iterable<string, array{0: int}> */
    public static function seeds(): iterable
    {
        yield 'seed 1190' => [1190];
        yield 'seed 7' => [7];
        yield 'seed 42' => [42];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('seeds')]
    public function testTheDatabaseFindsExactlyWhatTheWholeReadFound(int $seed): void
    {
        $this->seed($seed, 18);
        $before = self::before(self::$db);
        self::assertNotSame([], $before, 'the made-up data must break the rule somewhere');
        self::assertLessThan(50, count($before), 'under the cap, so the two lists are whole');
        sort($before);
        $now = self::unitNets();
        sort($now);
        self::assertSame($before, $now);
    }

    public function testAUnitIdIsComparedAsTheDatabaseComparesIt(): void
    {
        [$a] = $this->channels();
        $sku = self::makeSku('Case item');
        $main = self::warehouseId('MAIN');
        $res = $this->reservation($a, 'CASE-1');
        $this->unit($a, 'k5', $res, $sku, $main, 'held', 1);
        $this->ledger($a, 'K5', $main, $sku, 'held', 1); // the database's one unit 'k5': its row, held 1 as its state says
        self::assertSame([], self::unitNets());
    }

    public function testEveryKindOfFindingIsStillReported(): void
    {
        [$a] = $this->channels();
        $sku = self::makeSku('Pages item');
        $main = self::warehouseId('MAIN');
        $res = $this->reservation($a, 'P-1');
        $this->unit($a, 'u1', $res, $sku, $main, 'held', 2);          // held, no ledger rows at all
        $this->unit($a, 'u2', $res, $sku, $main, 'allocated', 1);     // allocated, nets 0/2 (wrong amount)
        $this->ledger($a, 'u2', $main, $sku, 'allocated', 2);
        $this->unit($a, 'u3', $res, $sku, $main, 'shipped', 1);       // shipped, still held 1 (should be 0/0)
        $this->ledger($a, 'u3', $main, $sku, 'held', 1);
        $this->ledger($a, 'u4', $main, $sku, 'held', 1);              // ledger rows of a unit that is not there
        $this->ledger($a, 'zz9', $main, $sku, 'allocated', 1);        // ... after the shop's last unit
        $found = self::unitNets();
        sort($found);
        self::assertSame([
            "unit {$a}:u1 is held but has no ledger rows",
            "unit {$a}:u2: ledger nets held=0 allocated=2 at {$main}:{$sku}, expected 0/1 (state allocated)",
            "unit {$a}:u3: ledger nets held=1 allocated=0 at {$main}:{$sku}, expected 0/0 (state shipped)",
            "unit {$a}:u4: ledger nets held=1 allocated=0 at {$main}:{$sku}, expected 0/0 (state no unit)",
            "unit {$a}:zz9: ledger nets held=0 allocated=1 at {$main}:{$sku}, expected 0/0 (state no unit)",
        ], $found);
        // the nightly check reports them (check() calls unitNets)
        $all = Invariants::check(self::$db);
        foreach ($found as $f) {
            self::assertContains($f, $all);
        }
    }

    public function testAtMostFiftyFindingsInAll(): void
    {
        [$a, $b] = $this->channels();
        $sku = self::makeSku('Cap item');
        $main = self::warehouseId('MAIN');
        foreach ([$a, $b] as $ch) {
            $res = $this->reservation($ch, 'CAP-' . $ch);
            for ($i = 0; $i < 40; $i++) {
                $this->unit($ch, sprintf('c%03d', $i), $res, $sku, $main, 'held', 1); // 80 held units without ledger rows
            }
        }
        self::assertCount(50, self::unitNets());
        self::assertCount(50, self::before(self::$db));
        // and with rows of units that are not there too: still 50 in all, the units' own findings first (as before; Codex review M1)
        $other = self::makeSku('Cap other');
        for ($i = 0; $i < 60; $i++) {
            $this->ledger($a, sprintf('x%03d', $i), $main, $other, 'held', 1); // 60 ledger units that are not there
        }
        $found = self::unitNets();
        self::assertCount(50, $found);
        self::assertSame([], array_values(array_filter($found, static fn (string $f): bool => !str_ends_with($f, 'but has no ledger rows'))));
    }

    public function testOneUnitWithRowsInTwoPlaces(): void
    {
        [$a] = $this->channels();
        $sku = self::makeSku('Two places');
        $main = self::warehouseId('MAIN');
        $other = (int) self::$db->value('SELECT id FROM warehouse WHERE id <> ? ORDER BY id LIMIT 1', [$main]);
        $res = $this->reservation($a, 'TWO-1');
        $this->unit($a, 's1', $res, $sku, $main, 'shipped', 1);
        $this->ledger($a, 's1', $main, $sku, 'held', 1);    // shipped: nothing may stay held at its own place
        $this->ledger($a, 's1', $other, $sku, 'held', -1);  // ... nor a minus one somewhere else
        $found = self::unitNets();
        sort($found);
        self::assertSame([
            "unit {$a}:s1: ledger nets held=-1 allocated=0 at {$other}:{$sku}, expected 0/0 (state shipped)",
            "unit {$a}:s1: ledger nets held=1 allocated=0 at {$main}:{$sku}, expected 0/0 (state shipped)",
        ], $found);
        $before = self::before(self::$db);
        sort($before);
        self::assertSame($before, $found);
    }

    public function testAHeldUnitWithOnlyAShelfRowHasNoLedgerRows(): void
    {
        [$a] = $this->channels();
        $sku = self::makeSku('Shelf only');
        $main = self::warehouseId('MAIN');
        $res = $this->reservation($a, 'SH-1');
        $this->unit($a, 'h1', $res, $sku, $main, 'held', 1);
        $this->ledger($a, 'h1', $main, $sku, 'on_hand', 1); // an on_hand row is not a held / allocated row
        self::assertSame(["unit {$a}:h1 is held but has no ledger rows"], self::unitNets());
        self::assertSame(self::before(self::$db), self::unitNets());
    }

    public function testHeldAndAllocatedRowsNameTheirShopAndUnit(): void
    {
        [$a] = $this->channels();
        $sku = self::makeSku('Keyless');
        $main = self::warehouseId('MAIN');
        self::$db->exec('INSERT IGNORE INTO stock_balance (warehouse_id, sku_id) VALUES (?, ?)', [$main, $sku]);
        $row = fn (?int $ch, ?string $unit, int $delta): int => self::$db->insert(
            'INSERT INTO stock_ledger (warehouse_id, sku_id, bucket, qty_delta, balance_after, movement_type, actor, channel_id, unit_id) '
            . "VALUES (?, ?, 'held', ?, 0, 'test', 'system:test', ?, ?)",
            [$main, $sku, $delta, $ch, $unit],
        );
        // a +1 and a -1 that name no shop: every sum still adds up (Codex review of CW-1190), so the rows themselves are reported
        $one = $row(null, 'q1', 1);
        $two = $row($a, null, -1);
        $three = $row(null, null, 1);
        self::assertSame([
            "ledger row {$one}: held at {$main}:{$sku} names no shop",
            "ledger row {$two}: held at {$main}:{$sku} names no unit",
            "ledger row {$three}: held at {$main}:{$sku} names no shop and no unit",
        ], self::unitNets());
    }

    public function testCorrectUnitsGiveNothing(): void
    {
        [$a, $b] = $this->channels();
        $sku = self::makeSku('Good item');
        $main = self::warehouseId('MAIN');
        foreach ([$a, $b] as $ch) {
            $res = $this->reservation($ch, 'OK-' . $ch);
            foreach (self::STATES as $i => $state) {
                $id = 'ok' . $i;
                $this->unit($ch, $id, $res, $sku, $main, $state, 3);
                // a unit that moved through held -> allocated -> its state: the nets are what its state says
                $this->ledger($ch, $id, $main, $sku, 'held', 3);
                $this->ledger($ch, $id, $main, $sku, 'held', -3);
                if ($state === 'held') {
                    $this->ledger($ch, $id, $main, $sku, 'held', 3);
                } elseif ($state === 'allocated') {
                    $this->ledger($ch, $id, $main, $sku, 'allocated', 3);
                }
            }
        }
        self::assertSame([], self::unitNets());
        self::assertSame([], self::before(self::$db));
    }

    /** Random but repeatable data over two shops: right, wrong and missing nets, other places, units without an item, ledger-only units. */
    private function seed(int $seed, int $perShop): void
    {
        mt_srand($seed);
        $skus = [self::makeSku('Pages A'), self::makeSku('Pages B')];
        $main = self::warehouseId('MAIN');
        $other = (int) self::$db->value('SELECT id FROM warehouse WHERE id <> ? ORDER BY id LIMIT 1', [$main]);
        $places = [[$main, $skus[0]], [$main, $skus[1]], [$other, $skus[0]]];
        foreach ($this->channels() as $ch) {
            $res = $this->reservation($ch, 'R-' . $ch);
            $ids = [];
            while (count($ids) < $perShop) {
                $ids[sprintf('%s%d', ['k', 'm', '1', 'q'][mt_rand(0, 3)], mt_rand(1, 60))] = true;
            }
            foreach (array_keys($ids) as $id) {
                $id = (string) $id;
                [$wh, $sku] = $places[mt_rand(0, 2)];
                $state = self::STATES[mt_rand(0, 5)];
                $upi = mt_rand(1, 3);
                $noItem = mt_rand(1, 10) === 1;
                $this->unit($ch, $id, $res, $noItem ? null : $sku, $wh, $state, $upi);
                $kind = mt_rand(1, 6);
                [$eh, $ea] = match ($state) { 'held' => [$upi, 0], 'allocated' => [0, $upi], default => [0, 0] };
                if ($kind <= 3) {          // right nets at its own place (half of them through a held -> allocated move)
                    if ($eh > 0) {
                        $this->ledger($ch, $id, $wh, $sku, 'held', $eh);
                    }
                    if ($ea > 0) {
                        $this->ledger($ch, $id, $wh, $sku, 'held', $ea);
                        $this->ledger($ch, $id, $wh, $sku, 'held', -$ea);
                        $this->ledger($ch, $id, $wh, $sku, 'allocated', $ea);
                    }
                } elseif ($kind === 4) {   // wrong amount at its own place
                    $this->ledger($ch, $id, $wh, $sku, mt_rand(0, 1) === 1 ? 'held' : 'allocated', mt_rand(1, 4));
                } elseif ($kind === 5) {   // rows at another place
                    [$owh, $osku] = $places[($this->placeIndex($places, $wh, $sku) + 1) % 3];
                    $this->ledger($ch, $id, $owh, $osku, 'held', 1);
                }                          // 6: no ledger rows
            }
            // ledger rows of units that are not there: before the first, between, after the last
            foreach (['0a', 'm30x', 'zz1'] as $ghost) {
                if (!isset($ids[$ghost])) {
                    $this->ledger($ch, $ghost, $main, $skus[0], 'held', 1);
                }
            }
        }
    }

    /** @param list<array{0: int, 1: int}> $places */
    private function placeIndex(array $places, int $wh, int $sku): int
    {
        foreach ($places as $i => [$w, $s]) {
            if ($w === $wh && $s === $sku) {
                return $i;
            }
        }
        return 0;
    }

    /** @return array{0: int, 1: int} two shops */
    private function channels(): array
    {
        return [self::makeChannel('pga'), self::makeChannel('pgb')];
    }

    private function reservation(int $ch, string $ref): int
    {
        return self::$db->insert("INSERT INTO reservation (channel_id, order_ref, status) VALUES (?, ?, 'committed')", [$ch, $ref]);
    }

    private function unit(int $ch, string $id, int $res, ?int $sku, int $wh, string $state, int $upi): void
    {
        self::$db->exec(
            'INSERT INTO reservation_unit (channel_id, unit_id, reservation_id, listing_id, sku_id, units_per_item, warehouse_id, state, dispatched_at) '
            . 'VALUES (?, ?, ?, 1, ?, ?, ?, ?, ?)',
            [$ch, $id, $res, $sku, $upi, $wh, $state, $state === 'shipped' || $state === 'returned' ? '2026-12-19 09:00:00' : null],
        );
    }

    private function ledger(int $ch, string $unit, int $wh, int $sku, string $bucket, int $delta): void
    {
        self::$db->exec('INSERT IGNORE INTO stock_balance (warehouse_id, sku_id) VALUES (?, ?)', [$wh, $sku]);
        self::$db->exec(
            'INSERT INTO stock_ledger (warehouse_id, sku_id, bucket, qty_delta, balance_after, movement_type, actor, channel_id, unit_id) '
            . "VALUES (?, ?, ?, ?, 0, 'test', 'system:test', ?, ?)",
            [$wh, $sku, $bucket, $delta, $ch, $unit],
        );
    }

    /** @return list<string> Invariants 4. as it is now (private: reached for the test only) */
    private static function unitNets(): array
    {
        return (new \ReflectionMethod(Invariants::class, 'unitNets'))->invoke(null, self::$db);
    }

    /**
     * Invariants 4. as it was before CW-1190 (d5083c1b, src/Invariants.php), word for word: every unit and every unit's nets read at once.
     *
     * @return list<string>
     */
    private static function before(Db $db): array
    {
        $v = [];
        $groups = [];
        foreach ($db->all(
            "SELECT channel_id, unit_id, warehouse_id, sku_id, SUM(IF(bucket = 'held', qty_delta, 0)) AS held_net, "
            . "SUM(IF(bucket = 'allocated', qty_delta, 0)) AS alloc_net FROM stock_ledger "
            . "WHERE unit_id IS NOT NULL AND channel_id IS NOT NULL AND bucket IN ('held', 'allocated') "
            . 'GROUP BY channel_id, unit_id, warehouse_id, sku_id',
        ) as $g) {
            $groups[$g['channel_id'] . "\0" . $g['unit_id']][] = $g;
        }
        $units = [];
        foreach ($db->all('SELECT channel_id, unit_id, warehouse_id, sku_id, units_per_item, state FROM reservation_unit WHERE sku_id IS NOT NULL') as $u) {
            $units[$u['channel_id'] . "\0" . $u['unit_id']] = $u;
        }
        $n = 0;
        foreach ($units + array_fill_keys(array_keys($groups), null) as $key => $u) {
            if ($n >= 50) {
                break;
            }
            $u ??= $units[$key] ?? null;
            $gs = $groups[$key] ?? [];
            $seenOwn = false;
            foreach ($gs as $g) {
                $own = $u !== null && (int) $g['warehouse_id'] === (int) $u['warehouse_id'] && (int) $g['sku_id'] === (int) $u['sku_id'];
                $seenOwn = $seenOwn || $own;
                [$eh, $ea] = $own ? match ((string) $u['state']) { 'held' => [(int) $u['units_per_item'], 0], 'allocated' => [0, (int) $u['units_per_item']], default => [0, 0] } : [0, 0];
                if ((int) $g['held_net'] !== $eh || (int) $g['alloc_net'] !== $ea) {
                    $v[] = sprintf('unit %s: ledger nets held=%d allocated=%d at %d:%d, expected %d/%d (state %s)',
                        str_replace("\0", ':', (string) $key), $g['held_net'], $g['alloc_net'], $g['warehouse_id'], $g['sku_id'],
                        $eh, $ea, $u['state'] ?? 'no unit');
                    $n++;
                }
            }
            if ($u !== null && !$seenOwn && in_array($u['state'], ['held', 'allocated'], true)) {
                $v[] = sprintf('unit %s is %s but has no ledger rows', str_replace("\0", ':', (string) $key), $u['state']);
                $n++;
            }
        }
        return $v;
    }
}
