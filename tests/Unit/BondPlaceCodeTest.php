<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use CW\Bond\BondService;
use CW\Bond\PlaceCode;
use PHPUnit\Framework\TestCase;

/**
 * CW-1283 (0108; docs/decisions.md BW3, BW68-): the bond's place names, pure. The owner (CW chat, 20-21 Dec 2026): each BAY between two blue
 * uprights gets letters A, B ... Z, then "AA, Ab then ba, bb, bc" (stored in capitals); "A1 will be the bottom A2 will be the upper"; "A1-1,
 * A1-2 for each lines"; bay A is the first on the left inside the door ("yes start from the door on the left"), so the walking order is the
 * bays' order: by their number (Z before AA), then the level, then the line (A1-2 before A1-10), a level just before its lines.
 */
final class BondPlaceCodeTest extends TestCase
{
    public function testBayLettersAndTheirNumbersBothWays(): void
    {
        foreach (['A' => 1, 'B' => 2, 'Z' => 26, 'AA' => 27, 'AB' => 28, 'AZ' => 52, 'BA' => 53, 'BB' => 54, 'BC' => 55, 'ZY' => 701, 'ZZ' => 702] as $bay => $n) {
            self::assertSame($n, PlaceCode::bayNumber($bay), $bay);
            self::assertSame($bay, PlaceCode::bayLetters($n), (string) $n);
        }
        for ($n = 1; $n <= PlaceCode::BAYS_ALLOWED; $n++) {
            self::assertSame($n, PlaceCode::bayNumber(PlaceCode::bayLetters($n)), "{$n} and back");
        }
        foreach (['', 'a', 'ab', 'Ab', 'AAA', 'A1', '1', 'A-', ' A', 'A ', 'Ä', '@', '['] as $bad) {
            self::assertNull(PlaceCode::bayNumber($bad), "'{$bad}' is no bay");
        }
        foreach ([0, -1, 703, 1000] as $bad) {
            try {
                PlaceCode::bayLetters($bad);
                self::fail("{$bad} is no bay");
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame(702, PlaceCode::BAYS_ALLOWED);
        self::assertSame([9, 99, 702, 52], [BondService::LEVELS_MAX, BondService::LINES_MAX, BondService::BAYS_ALLOWED, BondService::BAYS_DEFAULT]);
        self::assertFalse(defined(BondService::class . '::SHELVES_MAX'), 'no shelves any more');
        self::assertFalse(defined(BondService::class . '::LETTERS'), 'no fixed list of row letters any more');
    }

    public function testACodeIsABayALevelAndMaybeALine(): void
    {
        self::assertSame(['bay' => 'A', 'bay_no' => 1, 'level' => 1, 'line' => null], PlaceCode::parse('A1'));
        self::assertSame(['bay' => 'AB', 'bay_no' => 28, 'level' => 3, 'line' => 12], PlaceCode::parse('AB3-12'));
        self::assertSame(['bay' => 'ZZ', 'bay_no' => 702, 'level' => 9, 'line' => 99], PlaceCode::parse('ZZ9-99'));
        self::assertSame(['bay' => 'Z', 'bay_no' => 26, 'level' => 9, 'line' => 1], PlaceCode::parse('Z9-1'));
        // the old naming, the edges and lower case are no code (0108's check refuses the same: Migration0108Test)
        foreach (['B3-02', 'B3-02-01', 'A0', 'A1-0', 'A1-01', 'a1-1', 'aa1', 'AAA1', 'A10', 'A1-100', 'A1-1-1', 'A', '1', 'A-1', 'A1-', ' A1', 'A1 ', 'A1-1 '] as $bad) {
            self::assertNull(PlaceCode::parse($bad), "'{$bad}' is no code");
        }
        self::assertSame('A1', PlaceCode::level('A', 1));
        self::assertSame('AA9', PlaceCode::level('AA', 9));
        self::assertSame('A1-3', PlaceCode::line('A1', 3));
        self::assertSame('ZZ9-99', PlaceCode::line('ZZ9', 99));
        foreach ([static fn () => PlaceCode::level('A', 0), static fn () => PlaceCode::level('A', 10), static fn () => PlaceCode::level('a', 1),
            static fn () => PlaceCode::level('AAA', 1), static fn () => PlaceCode::line('A1', 0), static fn () => PlaceCode::line('A1', 100),
            static fn () => PlaceCode::line('A1-1', 1)] as $i => $bad) {
            try {
                $bad();
                self::fail("builder {$i} made a code that is none");
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testTheWalkingOrder(): void
    {
        $walk = ['A1', 'A1-1', 'A1-2', 'A1-9', 'A1-10', 'A1-99', 'A2', 'A9', 'B1', 'Z1', 'Z9-99', 'AA1', 'AA1-1', 'AZ1', 'BA1', 'ZZ9', 'ZZ9-99'];
        $keys = array_map(PlaceCode::sortKey(...), $walk);
        $sorted = $keys;
        sort($sorted);
        self::assertSame($sorted, $keys, 'Z before AA, A1-2 before A1-10, A9 before AA1, a level just before its lines');
        self::assertSame(count($walk), count(array_unique($keys)), 'no two codes share a place in the walk');
        self::assertSame([1100, 1101, 1199, 1200, 26900, 27100, 702999], array_map(PlaceCode::sortKey(...), ['A1', 'A1-1', 'A1-99', 'A2', 'Z9', 'AA1', 'ZZ9-99']));
        $shuffled = $walk;
        mt_srand(1283);
        shuffle($shuffled);
        usort($shuffled, static fn (string $a, string $b): int => PlaceCode::sortKey($a) <=> PlaceCode::sortKey($b));
        self::assertSame($walk, $shuffled);
        $this->expectException(\InvalidArgumentException::class);
        PlaceCode::sortKey('B3-02');
    }
}
