<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The delivery estimate's MUST-MATCH revision guard (CW-1197, docs/decisions.md DE18; the lead's decisions after the Codex reviews of 7ef6aadd and
 * 7bbd8bd1). Every INSERT, UPDATE, DELETE or REPLACE written in src/ and bin/ on a must-match table must be inside THE TRANSACTION that moves the
 * revision on: its innermost closure (or function) calls DeliveryEstimateRevision::bump itself, or the write is inside the closure handed to
 * ::inOne / ::ifChanged; or it is inside a helper whose every call site is so; or it is listed here, with the reason it changes nothing the estimate
 * reads (ALLOWED) or why DE17 lets it lag (LAG). A write beside a bumping closure in the same function, committed on its own, fails (the final
 * review of 7bbd8bd1, astra Medium); so does a new writer of Parcel2Go's parcels (their tracking numbers decide what is billed).
 *
 * LAG (accepted under DE17, listed so a later reader knows it is a choice): three writes of the order flow can change WHICH parcels count as
 * billed, not only add or remove one: (1) the shop API's tracking number on sale_parcel (OrderSnapshots), which can make a parcel match a priced
 * label or a DPD consignment; (2) Parcel2Go's API filling a tracking number on a share already priced (Parcel2Go::tracking, fillTracking with
 * 'tracking_api'); (3) Parcel2Go's API raising a priced line's parcel count or adding its parcels (Parcel2Go::takeLines; the shares stop fitting
 * until place(), which bumps). Each moves no revision: a parcel's charge and its estimate can both show until the next refresh, about 5 minutes
 * (15 at worst).
 *
 * Read statically (PHP's tokens): each string's SQL, the closure or function it is written in, the regions handed to inOne / ifChanged.
 */
final class DeliveryEstimateRevisionGuardTest extends TestCase
{
    /** The tables the estimate reads whose every change must move the revision on (DE17's must-match inputs), and Parcel2Go's parcels and the shop's. */
    public const TABLES = ['carrier_invoice', 'carrier_invoice_line', 'carrier_bill_row', 'carrier_allocation', 'carrier_day_cover', 'carrier_report_import',
        'p2g_import', 'p2g_charge', 'p2g_parcel', 'carrier_account', 'carrier_account_party', 'delivery_party', 'carrier_product', 'channel', 'app_setting',
        'sale_parcel'];

    /** Helpers that write but never alone: "file|function" => their every call site (in the same file) must be in a bumping transaction. */
    public const HELPERS = [
        'src/Profit/RoyalMailBills.php|apply' => 'its callers write a plan in their own transaction (store B, undo, replan)',
        'src/Profit/RoyalMailBills.php|insert' => 'its callers write a plan in their own transaction (apply, load)',
        'src/Profit/Parcel2Go.php|endAllocations' => 'its callers place, store or undo a bill in their own transaction',
        'src/Profit/Parcel2Go.php|insertAllocations' => 'its callers place, store or undo a bill in their own transaction',
        'src/Profit/Parcel2Go.php|parcelRows' => 'a line\'s parcels: from a bill or the staff\'s import (they bump) or the API listing (LAG)',
        'src/Profit/Parcel2Go.php|fillTracking' => 'tracking numbers: the staff\'s import (it bumps) or the API (LAG)',
        'src/Profit/Parcel2Go.php|fillEmpty' => 'fillTracking\'s own part',
        'src/Profit/Parcel2Go.php|pin' => 'a share pinned to its CW parcel: by place() or a bill\'s store (they bump)',
    ];

    /** "file|function" => why its write changes nothing the estimate counts (checked by hand; a new one is a decision). */
    public const ALLOWED = [
        'src/Profit/RoyalMailBills.php|load' => 'step A of a bill: the bill as "loading", its rows and allocations: they count nowhere until step B makes it live '
            . '(store, which moves the revision on); a failed step B undoes it (abandon, sweep: they move it on)',
        'src/Profit/RoyalMailBills.php|setHold' => 'app_setting rm_writes_held (the Royal Mail go-live kit\'s hold): not an estimate setting',
        'src/Ai/AiSettings.php|restoreKeyRow' => 'app_setting of the AI reader (its key row): not an estimate setting',
        'src/Bond/BondSwitch.php|set' => 'app_setting bond.shown_on_shops (CW-1279: whether the websites show the bond\'s stock): not an estimate setting',
        'src/ChannelAdmin.php|create' => 'a new channel: the estimate reads channel id and code only; the stamp\'s belt (shops) moves with a new one',
        'src/ChannelAdmin.php|rotateKey' => 'channel api_key_hash: not read by the estimate',
        'src/ChannelAdmin.php|configure' => 'channel mode, allowed IPs, site writer, movement types: not read by the estimate',
        'src/Mapping/ListingIngestService.php|recordFirstLoad' => 'channel first_load_at: not read by the estimate',
    ];

    /** "file|function" => the order flow's writes DE17 lets lag (above): no revision; the refresh picks them up within about 5 minutes. */
    public const LAG = [
        'src/Profit/Parcel2Go.php|takeLines' => 'Parcel2Go\'s API listing: new lines, a priced line\'s parcel count raised and its parcels added (parcelRows)',
        'src/Profit/Parcel2Go.php|tracking' => 'Parcel2Go\'s API tracking numbers (fillTracking with \'tracking_api\')',
        'src/Profit/OrderSnapshots.php|*' => 'the shop API\'s orders and parcels: a parcel, its tracking number, its removal (sale_parcel)',
    ];

    /**
     * Every write of a guarded table in src/ and bin/ (or the given code), where it is and whether it is covered.
     *
     * @param array<string, string>|null $code "file" => PHP code (the tests' fixtures); null: src/ and bin/
     * @return list<array{file: string, fn: string, table: string, line: int, covered: bool, how: string}>
     */
    public static function writers(?array $code = null): array
    {
        $root = dirname(__DIR__, 2);
        if ($code === null) {
            $code = [];
            foreach (['src', 'bin'] as $dir) {
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$root}/{$dir}", \FilesystemIterator::SKIP_DOTS));
                foreach ($it as $f) {
                    if ($f->isFile() && str_ends_with($f->getFilename(), '.php')) {
                        $code[substr($f->getPathname(), strlen($root) + 1)] = (string) file_get_contents($f->getPathname());
                    }
                }
            }
            ksort($code);
        }
        $tables = implode('|', self::TABLES);
        $write = '/\b(?:INSERT\s+(?:IGNORE\s+)?INTO|REPLACE\s+INTO|UPDATE(?:\s+IGNORE)?|DELETE\s+(?:\w+\s+)?FROM)\s+`?(' . $tables . ')`?(?:\s|\(|$)/i';
        $out = [];
        foreach ($code as $file => $php) {
            if ($file === 'src/Profit/DeliveryEstimateRevision.php') {
                continue;
            }
            $scan = self::scan($php);
            $named = static fn (string $fn): bool => isset(self::ALLOWED["{$file}|{$fn}"]) || isset(self::LAG["{$file}|{$fn}"]) || isset(self::LAG["{$file}|*"]);
            foreach ($scan['strings'] as [$text, $line, $fn, $scope, $region]) {
                if (preg_match_all($write, $text, $m) === 0) {
                    continue;
                }
                foreach (array_unique(array_map('strtolower', $m[1])) as $t) {
                    $how = match (true) {
                        $region => 'inside inOne / ifChanged',
                        $scan['bumps'][$scope] ?? false => 'its transaction bumps',
                        isset(self::HELPERS["{$file}|{$fn}"]) => 'helper',
                        $named($fn) => 'listed',
                        default => '',
                    };
                    $out[] = ['file' => $file, 'fn' => $fn, 'table' => $t, 'line' => $line, 'covered' => $how !== '', 'how' => $how];
                }
            }
        }
        return $out;
    }

    /**
     * The call sites of each helper in its file, whether each is covered (its transaction bumps, inside inOne / ifChanged, another helper, a listed
     * function).
     *
     * @param array<string, string>|null $code as writers()
     * @return list<array{helper: string, caller: string, line: int, covered: bool}>
     */
    public static function helperCalls(?array $code = null): array
    {
        $root = dirname(__DIR__, 2);
        $out = [];
        foreach (array_keys(self::HELPERS) as $key) {
            [$file, $helper] = explode('|', $key);
            $php = $code[$file] ?? (is_file("{$root}/{$file}") ? (string) file_get_contents("{$root}/{$file}") : '');
            $scan = self::scan($php);
            foreach ($scan['calls'] as [$name, $line, $fn, $scope, $region]) {
                if ($name !== $helper || $fn === $helper) {
                    continue;
                }
                $ok = $region || ($scan['bumps'][$scope] ?? false) || isset(self::HELPERS["{$file}|{$fn}"]) || isset(self::ALLOWED["{$file}|{$fn}"])
                    || isset(self::LAG["{$file}|{$fn}"]);
                $out[] = ['helper' => $key, 'caller' => $fn, 'line' => $line, 'covered' => $ok];
            }
        }
        return $out;
    }

    /**
     * One file's tokens read: each string with its line, its named function, its innermost scope (a closure, an explicit transaction
     * ->beginTransaction() .. ->commit() / ->rollBack() inside it, or the function) and whether it is in a region handed to inOne / ifChanged;
     * which scopes call bump themselves; the calls of the class's own methods. Each transaction is its own scope (the re-check of e9ab77bd, astra
     * Medium 16: a bump in a function's first transaction never covers a write in its second).
     *
     * @return array{strings: list<array{0: string, 1: int, 2: string, 3: int, 4: bool}>, bumps: array<int, bool>, calls: list<array{0: string, 1: int, 2: string, 3: int, 4: bool}>}
     */
    public static function scan(string $php): array
    {
        $tokens = token_get_all($php);
        $n = count($tokens);
        $stack = []; // each: [scope id, depth its body opened at, named function]; an explicit transaction: [scope id, -1, named function, depth it began at]
        $depth = 0;
        $paren = 0;
        $regions = []; // paren depths of open inOne / ifChanged calls
        $pending = null; // ['name' => string|null] a function or closure whose body opens at the next "{"
        $nextId = 0;
        $out = ['strings' => [], 'bumps' => [], 'calls' => []];
        $line = 1;
        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            if (is_array($t)) {
                $line = $t[2];
            }
            $fn = $stack === [] ? '(file)' : end($stack)[2];
            $scope = $stack === [] ? -1 : end($stack)[0];
            $inRegion = $regions !== [];
            if (is_array($t) && $t[0] === T_FUNCTION) {
                $name = null;
                for ($j = $i + 1; $j < $n; $j++) {
                    $u = $tokens[$j];
                    if ($u === '(') {
                        break;
                    }
                    if (is_array($u) && $u[0] === T_STRING) {
                        $name = $u[1];
                        break;
                    }
                }
                $pending = ['name' => $name];
                continue;
            }
            if ($t === '(') {
                $paren++;
                continue;
            }
            if ($t === ')') {
                if ($regions !== [] && end($regions) === $paren) {
                    array_pop($regions);
                }
                $paren--;
                continue;
            }
            if ($t === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
                if ($pending !== null) {
                    $stack[] = [$nextId++, $depth, $pending['name'] ?? $fn];
                    $pending = null;
                }
                continue;
            }
            if ($t === ';' && $pending !== null) {
                $pending = null; // an abstract method or an interface's: no body
                continue;
            }
            if ($t === '}') {
                while ($stack !== [] && count(end($stack)) === 4 && end($stack)[3] >= $depth) {
                    array_pop($stack); // an explicit transaction still open where its block ends
                }
                if ($stack !== [] && end($stack)[1] === $depth) {
                    array_pop($stack);
                }
                $depth--;
                continue;
            }
            if (is_array($t) && in_array($t[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                $out['strings'][] = [$t[1], $t[2], $fn, $scope, $inRegion];
                continue;
            }
            // an explicit transaction: ->beginTransaction( opens its own scope, ->commit( / ->rollBack( closes it
            $prev = $tokens[$i - 1] ?? null;
            if (is_array($t) && $t[0] === T_STRING && ($tokens[$i + 1] ?? null) === '(' && is_array($prev) && in_array($prev[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)) {
                if (strcasecmp($t[1], 'beginTransaction') === 0) {
                    $stack[] = [$nextId++, -1, $fn, $depth];
                    continue;
                }
                if ((strcasecmp($t[1], 'commit') === 0 || strcasecmp($t[1], 'rollBack') === 0) && $stack !== [] && count(end($stack)) === 4) {
                    array_pop($stack);
                    continue;
                }
            }
            if (is_array($t) && in_array($t[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                $name = ltrim($t[1], '\\');
                $dc = $tokens[$i + 1] ?? null;
                $m = $tokens[$i + 2] ?? null;
                if (str_ends_with($name, 'DeliveryEstimateRevision') && is_array($dc) && $dc[0] === T_DOUBLE_COLON && is_array($m)) {
                    if ($m[1] === 'bump') {
                        $out['bumps'][$scope] = true;
                    } elseif (in_array($m[1], ['inOne', 'ifChanged'], true) && ($tokens[$i + 3] ?? null) === '(') {
                        $regions[] = $paren + 1; // the call's own parentheses: everything written inside them is in its transaction
                    }
                }
                // a call of the class's own: self::x( static::x( $this->x(
                $op = $tokens[$i - 1] ?? null;
                $of = $tokens[$i - 2] ?? null;
                if ($t[0] === T_STRING && ($tokens[$i + 1] ?? null) === '(' && is_array($op) && is_array($of)
                    && (($op[0] === T_DOUBLE_COLON && in_array(strtolower($of[1]), ['self', 'static'], true)) || ($op[0] === T_OBJECT_OPERATOR && $of[1] === '$this'))) {
                    $out['calls'][] = [$t[1], $t[2], $fn, $scope, $inRegion];
                }
            }
        }
        return $out;
    }

    public function test_every_must_match_write_is_in_the_transaction_that_moves_the_revision_on(): void
    {
        $bad = [];
        $seen = [];
        foreach (self::writers() as $w) {
            if (!$w['covered']) {
                $bad[] = "{$w['file']}:{$w['line']} {$w['fn']}() writes {$w['table']} outside the transaction that moves the revision on";
            }
            if ($w['how'] === 'listed') {
                $seen[$w['file'] . '|' . $w['fn']] = true;
                $seen[$w['file'] . '|*'] = true;
            }
        }
        self::assertSame([], $bad, "every write of a must-match table moves the estimate's revision on in ITS transaction (DE18):\n" . implode("\n", $bad));
        $calls = self::helperCalls();
        foreach (array_keys(self::HELPERS) as $key) {
            self::assertNotSame([], array_filter($calls, static fn (array $c): bool => $c['helper'] === $key), "{$key}: still called");
        }
        $uncovered = array_map(static fn (array $c): string => "{$c['helper']} called by {$c['caller']}() at line {$c['line']} outside a bumping transaction",
            array_values(array_filter($calls, static fn (array $c): bool => !$c['covered'])));
        foreach ($calls as $c) {
            $seen[explode('|', $c['helper'])[0] . '|' . $c['caller']] = true; // a listed function that writes through a helper
        }
        self::assertSame([], $uncovered, implode("\n", $uncovered));
        // the lists name only what is there (a writer gone: the list is cut too)
        self::assertSame([], array_values(array_diff([...array_keys(self::ALLOWED), ...array_keys(self::LAG)], array_keys($seen))),
            'a listed writer that no longer writes: take it off the list');
    }

    /** The scan itself: a write in a closure is its transaction's; a bump in the same closure covers it; inOne / ifChanged regions; the NEGATIVE cases. */
    public function test_the_scan_reads_transactions_regions_and_refuses_the_negative_fixtures(): void
    {
        $ok = '<?php final class X {'
            . ' public function a(Db $db): void { $db->transaction(static function (Db $db): void { $db->exec("UPDATE carrier_invoice SET status = \'live\' WHERE id = 1"); '
            . '\CW\Profit\DeliveryEstimateRevision::bump($db, "x"); }); }'
            . ' private function c(Db $db): int { return DeliveryEstimateRevision::ifChanged($db, "y", fn (Db $db): int => $db->exec(\'INSERT INTO p2g_import (a) VALUES (1)\')); } }';
        $w = self::writers(['src/Fixture/Ok.php' => $ok]);
        self::assertSame([true, true], array_column($w, 'covered'), json_encode($w));
        // NEGATIVE 1: a second write committed on its own beside the bumping transaction, in the same function
        $twoTx = '<?php final class Y { public function a(Db $db): void { $db->transaction(static function (Db $db): void { '
            . '$db->exec("UPDATE carrier_invoice SET status = \'live\' WHERE id = 1"); DeliveryEstimateRevision::bump($db, "x"); }); '
            . '$db->exec(\'UPDATE carrier_allocation SET ended_at = NOW() WHERE invoice_id = 1\'); } }';
        $w = self::writers(['src/Fixture/TwoTx.php' => $twoTx]);
        self::assertSame(['carrier_invoice' => true, 'carrier_allocation' => false], array_column($w, 'covered', 'table'), 'the write beside the transaction is refused');
        // NEGATIVE 2: a new staff writer of Parcel2Go's parcels' tracking numbers, no bump
        $staff = '<?php final class Z { public function fix(Db $db): void { $db->transaction(static function (Db $db): void { '
            . '$db->exec(\'UPDATE p2g_parcel SET tracking_no = ? WHERE account_id = 1\', ["X"]); }); } }';
        $w = self::writers(['src/Fixture/Staff.php' => $staff]);
        self::assertSame([false], array_column($w, 'covered'), 'a new p2g_parcel tracking writer is refused');
        // NEGATIVE 3 (the re-check of e9ab77bd, astra Medium 16): two explicit transactions in one function, the bump in the first only
        $twoBegin = '<?php final class W { public function a(Db $db): void { $db->pdo()->beginTransaction(); '
            . '$db->exec("UPDATE carrier_invoice SET status = \'live\' WHERE id = 1"); DeliveryEstimateRevision::bump($db, "x"); $db->pdo()->commit(); '
            . '$db->pdo()->beginTransaction(); $db->exec(\'UPDATE carrier_allocation SET ended_at = NOW() WHERE invoice_id = 1\'); $db->pdo()->commit(); } }';
        $w = self::writers(['src/Fixture/TwoBegin.php' => $twoBegin]);
        self::assertSame(['carrier_invoice' => true, 'carrier_allocation' => false], array_column($w, 'covered', 'table'),
            'the second transaction\'s write is refused (the first one\'s bump does not cover it)');
        // ... and the same with two Db::transaction() closures (each closure its own scope already)
        $twoClosures = '<?php final class V { public function a(Db $db): void { $db->transaction(static function (Db $db): void { '
            . '$db->exec("UPDATE carrier_invoice SET status = \'live\' WHERE id = 1"); DeliveryEstimateRevision::bump($db, "x"); }); '
            . '$db->transaction(static function (Db $db): void { $db->exec(\'UPDATE carrier_allocation SET ended_at = NOW() WHERE invoice_id = 1\'); }); } }';
        $w = self::writers(['src/Fixture/TwoClosures.php' => $twoClosures]);
        self::assertSame(['carrier_invoice' => true, 'carrier_allocation' => false], array_column($w, 'covered', 'table'), 'the second closure\'s write is refused');
        // a helper called outside a bumping transaction is refused; inside one, accepted
        $calls = self::helperCalls(['src/Profit/Parcel2Go.php' => '<?php final class P { private static function fillTracking(Db $db): int { return 0; } '
            . 'public function staff(Db $db): void { self::fillTracking($db); } '
            . 'public function import(Db $db): void { $db->transaction(function (Db $db): void { self::fillTracking($db); DeliveryEstimateRevision::bump($db, "i"); }); } }']);
        self::assertSame(['staff' => false, 'import' => true], array_column(array_filter($calls, static fn (array $c): bool => $c['helper'] === 'src/Profit/Parcel2Go.php|fillTracking'),
            'covered', 'caller'));
    }
}
