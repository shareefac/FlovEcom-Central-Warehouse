<?php

declare(strict_types=1);

namespace CW\Bond;

/**
 * The names of the bond's places (CW-1283, 0108; docs/decisions.md BW3, BW68-): BAY + LEVEL [- LINE], pure (no database).
 *
 * The owner (CW chat, 20 and 21 Dec 2026, "Yes change it"): each BAY, the space between two blue uprights, gets letters: A, B ... Z, then "AA, Ab
 * then ba, bb, bc. aa1 , aa2,etc. aa1-1 like that" (stored in capitals: AA .. AZ, BA .. ZZ, as a spreadsheet's columns); the LEVEL is one digit
 * from the floor ("A1 will be the bottom A2 will be the upper , A3 will be the third if there is"); a LINE is a stack of boxes on a level, counted
 * left to right facing the bay ("A1-1, A1-2 for each lines"). Bay A is the first on the left inside the door and the letters run along the left
 * side, then back down the right ("yes start from the door on the left"): the walking order is the bays' order, nothing else is stored.
 *
 *   a level  A1, AA3, ZZ9          bay 1-2 capitals (A = 1 .. Z = 26, AA = 27 .. ZZ = 702), level 1-9 (no 0)
 *   a line   A1-1, A1-12, AA3-6    its level's code, '-', the line 1-99 (no 0, no leading 0)
 *
 * The walking order (sortKey): bay number x 1000 + level x 100 + line (0 for the level itself): Z before AA, A9 before AA1, A1-2 before A1-10, a
 * level just before its lines. bond_place.sort_key (0108) is the same figure, generated from the code by the database (Migration0108Test checks
 * both agree), so every list of places reads in this order in SQL.
 */
final class PlaceCode
{
    /** Bays A .. ZZ. */
    public const BAYS_ALLOWED = 702;
    /** The code rule (0108's ck_bond_place_code, case-sensitive): bay, level, and the line when there is one. */
    public const PATTERN = '/^([A-Z]{1,2})([1-9])(?:-([1-9][0-9]?))?$/D';

    /** A=1 .. Z=26, AA=27 .. AZ=52, BA=53 .. ZZ=702; null when $bay is not 1-2 capitals. */
    public static function bayNumber(string $bay): ?int
    {
        if (preg_match('/^[A-Z]{1,2}$/D', $bay) !== 1) {
            return null;
        }
        $n = 0;
        foreach (str_split($bay) as $c) {
            $n = $n * 26 + (ord($c) - 64);
        }
        return $n;
    }

    /** 1 => A .. 26 => Z, 27 => AA .. 702 => ZZ. @throws \InvalidArgumentException outside 1 .. 702 */
    public static function bayLetters(int $n): string
    {
        if ($n < 1 || $n > self::BAYS_ALLOWED) {
            throw new \InvalidArgumentException("a bay is 1 to " . self::BAYS_ALLOWED . ", not {$n}");
        }
        return $n <= 26 ? chr(64 + $n) : chr(64 + intdiv($n - 1, 26)) . chr(65 + ($n - 1) % 26);
    }

    /** A level's code: "A1". @throws \InvalidArgumentException */
    public static function level(string $bay, int $level): string
    {
        if (self::bayNumber($bay) === null || $level < 1 || $level > BondService::LEVELS_MAX) {
            throw new \InvalidArgumentException("no level {$bay}{$level}");
        }
        return $bay . $level;
    }

    /** A line's code: "A1-3". @throws \InvalidArgumentException */
    public static function line(string $levelCode, int $line): string
    {
        $p = self::parse($levelCode);
        if ($p === null || $p['line'] !== null || $line < 1 || $line > BondService::LINES_MAX) {
            throw new \InvalidArgumentException("no line {$line} of {$levelCode}");
        }
        return $levelCode . '-' . $line;
    }

    /** @return array{bay: string, bay_no: int, level: int, line: ?int}|null the parts of a code; null when it is no code (the old naming included) */
    public static function parse(string $code): ?array
    {
        if (preg_match(self::PATTERN, $code, $m) !== 1) {
            return null;
        }
        return ['bay' => $m[1], 'bay_no' => (int) self::bayNumber($m[1]), 'level' => (int) $m[2], 'line' => isset($m[3]) ? (int) $m[3] : null];
    }

    /** The walking order's figure (bond_place.sort_key). @throws \InvalidArgumentException when $code is no code */
    public static function sortKey(string $code): int
    {
        $p = self::parse($code) ?? throw new \InvalidArgumentException("no bond place code {$code}");
        return $p['bay_no'] * 1000 + $p['level'] * 100 + ($p['line'] ?? 0);
    }
}
