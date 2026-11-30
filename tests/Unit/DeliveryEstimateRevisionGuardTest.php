<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The delivery estimate's MUST-MATCH revision guard (CW-1197, docs/decisions.md DE18; the lead's decision after the Codex review of 7ef6aadd,
 * High 1 and High 2). Every INSERT, UPDATE, DELETE or REPLACE written in src/ and bin/ on a must-match table must be inside a function that moves
 * the revision on in the same write (DeliveryEstimateRevision::bump, ::inOne, ::ifChanged), or inside a helper whose every caller does, or be
 * listed here with the reason it changes nothing the estimate reads. A new writer fails this test until it is one of the three.
 *
 * DELIBERATELY NOT HERE (lag-allowed under DE17, so a later reader knows it is a choice): three writes of the order flow can change WHICH parcels
 * count as billed, not only add or remove one: (1) the shop API's tracking number on sale_parcel (OrderSnapshots), which can make a parcel match a
 * priced label or a DPD consignment; (2) Parcel2Go's API filling a tracking number on a share already priced (Parcel2Go::fillTracking with
 * 'tracking_api'); (3) Parcel2Go's API raising a priced line's parcel count or adding its parcels (the shares stop fitting until place(), which
 * bumps). Each moves no revision: a parcel's charge and its estimate can both show until the next refresh, about 5 minutes (15 at worst).
 *
 * Read statically (PHP's tokens): the SQL text of each string inside each function (closures count as their function's).
 */
final class DeliveryEstimateRevisionGuardTest extends TestCase
{
    /** The tables the estimate reads whose every change must move the revision on (DE17's must-match inputs). */
    public const TABLES = ['carrier_invoice', 'carrier_invoice_line', 'carrier_bill_row', 'carrier_allocation', 'carrier_day_cover', 'carrier_report_import',
        'p2g_import', 'p2g_charge', 'carrier_account', 'carrier_account_party', 'delivery_party', 'carrier_product', 'channel', 'app_setting'];

    /** Helpers that write but never alone: "file|function" => their callers in the same file must each move the revision on. */
    public const HELPERS = [
        'src/Profit/RoyalMailBills.php|apply' => 'its callers write a plan in their own transaction (store B, undo, replan)',
        'src/Profit/RoyalMailBills.php|insert' => 'its callers write a plan in their own transaction (apply, load)',
        'src/Profit/Parcel2Go.php|endAllocations' => 'its callers place, store or undo a bill in their own transaction',
        'src/Profit/Parcel2Go.php|insertAllocations' => 'its callers place, store or undo a bill in their own transaction',
    ];

    /** "file|function" => why its write changes nothing the estimate counts (checked by hand; a new one is a decision). */
    public const ALLOWED = [
        'src/Profit/RoyalMailBills.php|load' => 'step A of a bill: the bill as "loading", its rows and allocations: they count nowhere until step B makes it live '
            . '(store, which moves the revision on); a failed step B undoes it (abandon, sweep: they move it on)',
        'src/Profit/RoyalMailBills.php|setHold' => 'app_setting rm_writes_held (the Royal Mail go-live kit\'s hold): not an estimate setting',
        'src/Ai/AiSettings.php|restoreKeyRow' => 'app_setting of the AI reader (its key row): not an estimate setting',
        'src/ChannelAdmin.php|create' => 'a new channel: the estimate reads channel id and code only; the stamp\'s belt (shops) moves with a new one',
        'src/ChannelAdmin.php|rotateKey' => 'channel api_key_hash: not read by the estimate',
        'src/ChannelAdmin.php|configure' => 'channel mode, allowed IPs, site writer, movement types: not read by the estimate',
        'src/Mapping/ListingIngestService.php|recordFirstLoad' => 'channel first_load_at: not read by the estimate',
    ];

    /**
     * Every write of a must-match table in src/ and bin/, with where it is and whether its function moves the revision on.
     *
     * @return list<array{file: string, fn: string, table: string, line: int, bumps: bool}>
     */
    public static function writers(): array
    {
        $root = dirname(__DIR__, 2);
        $out = [];
        $files = [];
        foreach (['src', 'bin'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$root}/{$dir}", \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile() && str_ends_with($f->getFilename(), '.php')) {
                    $files[] = substr($f->getPathname(), strlen($root) + 1);
                }
            }
        }
        sort($files);
        $tables = implode('|', self::TABLES);
        $write = '/\b(?:INSERT\s+(?:IGNORE\s+)?INTO|REPLACE\s+INTO|UPDATE(?:\s+IGNORE)?|DELETE\s+(?:\w+\s+)?FROM)\s+`?(' . $tables . ')`?(?:\s|\(|$)/i';
        foreach ($files as $file) {
            if ($file === 'src/Profit/DeliveryEstimateRevision.php') {
                continue;
            }
            foreach (self::functions((string) file_get_contents("{$root}/{$file}")) as $fn => $f) {
                foreach ($f['strings'] as [$text, $line]) {
                    if (preg_match_all($write, $text, $m) > 0) {
                        foreach (array_unique(array_map('strtolower', $m[1])) as $t) {
                            $out[] = ['file' => $file, 'fn' => $fn, 'table' => $t, 'line' => $line, 'bumps' => $f['bumps']];
                        }
                    }
                }
            }
        }
        return $out;
    }

    /**
     * The named functions of a file (closures and arrow functions are their function's; code outside any is "(file)"): their strings, whether they
     * move the revision on, and the functions they call by name.
     *
     * @return array<string, array{strings: list<array{0: string, 1: int}>, bumps: bool, calls: list<string>}>
     */
    public static function functions(string $code): array
    {
        $tokens = token_get_all($code);
        $out = [];
        $stack = []; // [name, depth at which its body opened]
        $depth = 0;
        $pendingName = null;
        $n = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            if (is_array($t) && $t[0] === T_FUNCTION) {
                // a named function: the next T_STRING before "(" (a closure has none)
                for ($j = $i + 1; $j < $n; $j++) {
                    $u = $tokens[$j];
                    if ($u === '(') {
                        break;
                    }
                    if (is_array($u) && $u[0] === T_STRING) {
                        $pendingName = $u[1];
                        break;
                    }
                }
                continue;
            }
            if ($t === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
                if ($pendingName !== null) {
                    $stack[] = [$pendingName, $depth];
                    $out[$pendingName] ??= ['strings' => [], 'bumps' => false, 'calls' => []];
                    $pendingName = null;
                }
                continue;
            }
            if ($t === ';' && $pendingName !== null) {
                $pendingName = null; // an abstract or interface method: no body
                continue;
            }
            if ($t === '}') {
                if ($stack !== [] && end($stack)[1] === $depth) {
                    array_pop($stack);
                }
                $depth--;
                continue;
            }
            $fn = $stack === [] ? '(file)' : end($stack)[0];
            $out[$fn] ??= ['strings' => [], 'bumps' => false, 'calls' => []];
            if (is_array($t) && in_array($t[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                $out[$fn]['strings'][] = [$t[1], $t[2]];
                continue;
            }
            if (is_array($t) && in_array($t[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                $name = ltrim($t[1], '\\');
                // DeliveryEstimateRevision::bump( / ::inOne( / ::ifChanged(
                if ((str_ends_with($name, 'DeliveryEstimateRevision')) && ($tokens[$i + 1] ?? null) !== null && is_array($tokens[$i + 1]) && $tokens[$i + 1][0] === T_DOUBLE_COLON
                    && is_array($tokens[$i + 2] ?? null) && in_array($tokens[$i + 2][1], ['bump', 'inOne', 'ifChanged'], true)) {
                    $out[$fn]['bumps'] = true;
                }
                // a call of the class's own: self::x( static::x( $this->x( (a declaration's name, or another object's method, is none)
                $next = $tokens[$i + 1] ?? null;
                $op = $tokens[$i - 1] ?? null;
                $of = $tokens[$i - 2] ?? null;
                if ($t[0] === T_STRING && $next === '(' && is_array($op) && is_array($of)
                    && (($op[0] === T_DOUBLE_COLON && in_array(strtolower($of[1]), ['self', 'static'], true)) || ($op[0] === T_OBJECT_OPERATOR && $of[1] === '$this'))) {
                    $out[$fn]['calls'][] = $t[1];
                }
            }
        }
        return $out;
    }

    public function test_every_must_match_write_moves_the_revision_on(): void
    {
        $root = dirname(__DIR__, 2);
        $bad = [];
        $helpersSeen = [];
        $allowedSeen = [];
        foreach (self::writers() as $w) {
            $key = $w['file'] . '|' . $w['fn'];
            if ($w['bumps']) {
                continue;
            }
            if (isset(self::HELPERS[$key])) {
                $helpersSeen[$key] = true;
                continue;
            }
            if (isset(self::ALLOWED[$key])) {
                $allowedSeen[$key] = true;
                continue;
            }
            $bad[] = "{$w['file']}:{$w['line']} {$w['fn']}() writes {$w['table']} without moving the revision on";
        }
        self::assertSame([], $bad, "every write of a must-match table moves the estimate's revision on in the same write (DE18):\n" . implode("\n", $bad));
        // each helper's callers in its file move it on (or are themselves a helper, or step A)
        foreach (array_keys(self::HELPERS) as $key) {
            [$file, $helper] = explode('|', $key);
            $fns = self::functions((string) file_get_contents("{$root}/{$file}"));
            self::assertArrayHasKey($helper, $fns, "{$key}: still there");
            $callers = array_keys(array_filter($fns, static fn (array $f, string $name): bool => $name !== $helper && in_array($helper, $f['calls'], true), ARRAY_FILTER_USE_BOTH));
            self::assertNotSame([], $callers, "{$key}: called");
            foreach ($callers as $c) {
                self::assertTrue($fns[$c]['bumps'] || isset(self::HELPERS["{$file}|{$c}"]) || isset(self::ALLOWED["{$file}|{$c}"]),
                    "{$file}: {$c}() calls the writing helper {$helper}() without moving the revision on");
            }
        }
        // the lists name only what is there (a writer gone or changed: the list is cut too)
        self::assertSame([], array_values(array_diff(array_keys(self::ALLOWED), array_keys($allowedSeen))), 'an allowed writer that no longer writes: take it off the list');
    }

    /** The scan itself finds what it must: a write in a closure is its function's; a bump call is seen in any of the three forms. */
    public function test_the_scan_reads_closures_and_bumps(): void
    {
        $f = self::functions('<?php final class X { public function a(Db $db): void { $db->transaction(static function (Db $db): void { '
            . '$db->exec("UPDATE carrier_invoice SET status = \'live\' WHERE id = 1"); \CW\Profit\DeliveryEstimateRevision::bump($db, "x"); }); } '
            . 'private function b(Db $db): void { $db->exec(\'DELETE FROM carrier_day_cover WHERE day = ?\', [1]); } '
            . 'private function c(Db $db): int { return DeliveryEstimateRevision::ifChanged($db, "y", fn (Db $db): int => $db->exec(\'INSERT INTO p2g_import (a) VALUES (1)\')); } }');
        self::assertTrue($f['a']['bumps']);
        self::assertSame([], $f['b']['calls'], 'another object\'s method is no call of the class\'s own');
        self::assertFalse($f['b']['bumps']);
        self::assertTrue($f['c']['bumps']);
        self::assertStringContainsString('UPDATE carrier_invoice', $f['a']['strings'][0][0]);
        self::assertStringContainsString('DELETE FROM carrier_day_cover', $f['b']['strings'][0][0]);
    }
}
