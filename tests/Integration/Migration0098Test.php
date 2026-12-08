<?php

declare(strict_types=1);

namespace CW\Tests\Integration;

use CW\Db;
use CW\Schema\Grants;
use CW\Tests\Support\IntegrationTestCase;
use CW\Tests\Support\MigrationFixture;

/**
 * 0098 (RCF2, builder G1, 8 Dec 2026; tools/grn_price_fix/DESIGN.md): ONE new, empty table, receipt_cost_fix (a posted receipt line's
 * unit price corrected for the buying prices only, and its undo), on top of the live release's 0096; nothing else changes; a second run
 * does nothing; the app login may only add rows to it (append-only); its rules refuse a fix without a price and an undo without its fix.
 */
final class Migration0098Test extends IntegrationTestCase
{
    private const FILE = '0098_receipt_cost_fix.sql';

    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            MigrationFixture::drop('m98', $this->dir);
        }
    }

    /** @return array<string, mixed> */
    private static function state(Db $db): array
    {
        return [
            'cols' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', column_name, ':', column_type, ':', is_nullable) FROM information_schema.columns "
                . 'WHERE table_schema = DATABASE() ORDER BY 1')),
            'tables' => array_map('strval', $db->column('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY 1')),
            'keys' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', index_name, ':', column_name, ':', seq_in_index) FROM information_schema.statistics "
                . 'WHERE table_schema = DATABASE() ORDER BY 1')),
            'checks' => array_map('strval', $db->column("SELECT CONCAT(constraint_name, ':', check_clause) FROM information_schema.check_constraints "
                . 'WHERE constraint_schema = DATABASE() ORDER BY 1')),
            'settings' => (int) $db->value('SELECT COUNT(*) FROM app_setting'),
        ];
    }

    private static function mysqlError(callable $fn): int
    {
        try {
            $fn();
        } catch (\PDOException $e) {
            return (int) ($e->errorInfo[1] ?? 0);
        }
        return 0;
    }

    public function testOneNewEmptyAppendOnlyTableAndItRunsAgainCleanly(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . self::FILE);
        self::assertDoesNotMatchRegularExpression('/\bDELETE\s+FROM\b|\bUPDATE\s+\w+\s+SET\b|\bINSERT\s+INTO\b|\bDROP\s+(TABLE|COLUMN|INDEX)\b|\bALTER\s+TABLE\b/i', $sql,
            'nothing is written, changed, altered or dropped: one new table');
        self::assertStringContainsString('HOW IT IS APPLIED', $sql);
        self::assertStringContainsString('WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND', $sql);
        $files = array_map('basename', glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: []);
        sort($files, SORT_STRING);
        $at = array_search(self::FILE, $files, true);
        self::assertIsInt($at);
        self::assertSame(self::FILE, end($files), 'the newest migration');
        self::assertSame('0096_paypal_choice.sql', $files[$at - 1], 'on top of the live release\'s 0096 (38a1bdc0)');
        self::assertSame(['Select', 'Insert'], Grants::desired('receipt_cost_fix'), 'append-only for the app login');

        /** @var Db $db */
        [$db, $this->dir] = MigrationFixture::upTo('m98', $files[$at - 1]);
        $before = self::state($db);
        self::assertSame([self::FILE], MigrationFixture::migrateRest($db, $this->dir));
        $after = self::state($db);
        self::assertSame(['receipt_cost_fix'], array_values(array_diff($after['tables'], $before['tables'])), 'one new table');
        $mine = static fn (array $l): array => array_values(array_filter($l, static fn (string $c): bool => !str_starts_with($c, 'receipt_cost_fix.')));
        self::assertSame([], $mine(array_diff($after['cols'], $before['cols'])), 'no column of another table');
        self::assertSame([], $mine(array_diff($after['keys'], $before['keys'])), 'no key of another table');
        self::assertSame([], array_values(array_diff($before['checks'], $after['checks'])), 'every rule before stays');
        self::assertSame($before['settings'], $after['settings'], 'no setting added');
        self::assertSame(0, (int) $db->value('SELECT COUNT(*) FROM receipt_cost_fix'), 'empty');
        // Again: nothing more (CREATE TABLE IF NOT EXISTS).
        $db->exec($sql);
        self::assertSame($after, self::state($db));

        // Its rules: a fix has its price and no undo; an undo names its fix and has no price.
        $ins = static fn (string $kind, ?string $cost, ?int $undoes): int => $db->insert('INSERT INTO receipt_cost_fix (document_id, document_line, sku_id, kind, booked_unit_cost, '
            . "unit_cost, undoes_id, run_id, reason, actor) VALUES (1, 1, 1, ?, '0.550000', ?, ?, 'test_m98_run', 'made up', 'system:test')", [$kind, $cost, $undoes]);
        $fix = $ins('fix', '2.750000', null);
        self::assertGreaterThan(0, $ins('undo', null, $fix));
        self::assertSame(3819, self::mysqlError(static fn () => $ins('fix', null, null)), 'a fix without its price');
        self::assertSame(3819, self::mysqlError(static fn () => $ins('fix', '2.750000', $fix)), 'a fix that undoes');
        self::assertSame(3819, self::mysqlError(static fn () => $ins('undo', '2.750000', $fix)), 'an undo with a price');
        self::assertSame(3819, self::mysqlError(static fn () => $ins('undo', null, null)), 'an undo without its fix');
    }
}
