<?php

declare(strict_types=1);

namespace CW\Tests\Integration;

use CW\Db;
use CW\Schema\Grants;
use CW\Schema\SqlSplitter;
use CW\Tests\Support\IntegrationTestCase;
use CW\Tests\Support\MigrationFixture;

/**
 * 0103 (CW-1267, docs/decisions.md RCF8): receipt_cost_fix gains the kind `fix_invoice` (at the end of the list) and the invoice line it overrides
 * (sinv_document_id, sinv_line_no: NULL for the old kinds), and its CHECK says so; on top of CW-1211's 0102 (the live 84f2dc2d). The old rows
 * (115 `fix` on production) are kept exactly; nothing else changes; a second run does nothing; the old release's inserts (a `fix` or an `undo`
 * naming no invoice) still pass; ONE ALTER, ALGORITHM = COPY (MySQL 8.4 refuses INSTANT for a column a CHECK names), timed at the real size.
 */
final class Migration0103Test extends IntegrationTestCase
{
    private const FILE = '0103_receipt_cost_fix_invoice.sql';

    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            MigrationFixture::drop('m103', $this->dir);
        }
    }

    /** @return array<string, mixed> */
    private static function state(Db $db): array
    {
        return [
            'cols' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', column_name, ':', column_type, ':', is_nullable, ':', ordinal_position) "
                . 'FROM information_schema.columns WHERE table_schema = DATABASE() ORDER BY 1')),
            'tables' => array_map('strval', $db->column('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY 1')),
            'keys' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', index_name, ':', column_name, ':', seq_in_index) FROM information_schema.statistics "
                . 'WHERE table_schema = DATABASE() ORDER BY 1')),
            'checks' => array_map('strval', $db->column("SELECT CONCAT(constraint_name, ':', check_clause) FROM information_schema.check_constraints "
                . 'WHERE constraint_schema = DATABASE() ORDER BY 1')),
            'settings' => (int) $db->value('SELECT COUNT(*) FROM app_setting'),
            'migrations' => (int) $db->value('SELECT COUNT(*) FROM schema_migrations'),
        ];
    }

    /** @return list<string> the old rows, every column 0098 made, as text */
    private static function oldRows(Db $db): array
    {
        return array_map(static fn (array $r): string => implode('|', array_map(static fn (mixed $v): string => $v === null ? '-' : (string) $v, $r)),
            $db->all('SELECT id, document_id, document_line, sku_id, kind, booked_unit_cost, unit_cost, undoes_id, po_document_id, po_line_no, run_id, reason, actor, '
                . 'created_at FROM receipt_cost_fix ORDER BY id'));
    }

    public function testTheKindTheInvoiceColumnsAndTheRuleOnTopOf0102TheOldRowsKeptAndItRunsAgainCleanly(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . self::FILE);
        self::assertDoesNotMatchRegularExpression('/\bDELETE\s+FROM\b|\bUPDATE\s+\w+\s+SET\b|\bINSERT\s+INTO\b|\bDROP\s+(TABLE|COLUMN|INDEX)\b/i', $sql,
            'nothing written, deleted or dropped (the CHECK is dropped and made again in the same ALTER)');
        self::assertStringContainsString('HOW IT IS APPLIED', $sql);
        self::assertStringContainsString('WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND', $sql);
        self::assertSame(1, preg_match_all('/\bALTER TABLE\b/', (string) preg_replace('/^--.*$/m', '', $sql)), 'one ALTER (comments aside)');
        self::assertStringContainsString('ALGORITHM = COPY, LOCK = SHARED', $sql);
        $files = array_map('basename', glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: []);
        sort($files, SORT_STRING);
        $at = array_search(self::FILE, $files, true);
        self::assertIsInt($at);
        self::assertSame('0102_reorder_own_sales.sql', $files[$at - 1], 'on top of CW-1211\'s 0102 (the live 84f2dc2d)');
        self::assertSame(['Select', 'Insert'], Grants::desired('receipt_cost_fix'), 'still append-only for the app login: no grant change');

        /** @var Db $db */
        [$db, $this->dir] = MigrationFixture::upTo('m103', $files[$at - 1]);
        // The real size: 115 fix rows (production, 14 Dec 2026) and an undo of one, as the release before writes them.
        for ($i = 1; $i <= 115; $i++) {
            $db->exec("INSERT INTO receipt_cost_fix (document_id, document_line, sku_id, kind, booked_unit_cost, unit_cost, po_document_id, po_line_no, run_id, reason, actor) "
                . "VALUES (?, 1, ?, 'fix', '0.550000', '2.750000', 7, 1, 'test_m103_fix', 'made up', 'system:grn_price_fix')", [1000 + $i, 2000 + $i]);
        }
        $db->exec("INSERT INTO receipt_cost_fix (document_id, document_line, sku_id, kind, booked_unit_cost, unit_cost, undoes_id, run_id, reason, actor) "
            . "SELECT document_id, document_line, sku_id, 'undo', booked_unit_cost, NULL, id, 'test_m103_undo', 'made up', 'system:grn_price_fix' FROM receipt_cost_fix WHERE id = "
            . '(SELECT MIN(id) FROM (SELECT id FROM receipt_cost_fix) x)');
        $rows = self::oldRows($db);
        self::assertCount(116, $rows);
        $before = self::state($db);
        $t = hrtime(true);
        self::assertSame([self::FILE], MigrationFixture::migrateRest($db, $this->dir, self::FILE));
        $ms = intdiv(hrtime(true) - $t, 1_000_000);
        fwrite(STDERR, "[0103] applied to 116 rows in {$ms} ms\n");
        self::assertLessThan(10_000, $ms, 'a tiny table: well under the migrator\'s wait');
        $after = self::state($db);
        self::assertSame($rows, self::oldRows($db), 'every old row kept exactly');
        self::assertSame(116, (int) $db->value('SELECT COUNT(*) FROM receipt_cost_fix WHERE sinv_document_id IS NULL AND sinv_line_no IS NULL'), 'NULL for the old kinds');
        self::assertSame($before['tables'], $after['tables'], 'no table');
        $mine = static fn (array $l): array => array_values(array_filter($l, static fn (string $c): bool => !str_starts_with($c, 'receipt_cost_fix.')));
        self::assertSame($mine($before['cols']), $mine($after['cols']), 'no column of another table');
        self::assertSame($before['keys'], $after['keys'], 'no key changed or added');
        self::assertSame(array_values(array_filter($before['checks'], static fn (string $c): bool => !str_starts_with($c, 'ck_receipt_cost_fix_kind:'))),
            array_values(array_filter($after['checks'], static fn (string $c): bool => !str_starts_with($c, 'ck_receipt_cost_fix_kind:'))), 'every other rule stays');
        self::assertSame($before['settings'], $after['settings'], 'no setting added');
        self::assertSame("enum('fix','undo','fix_invoice')", (string) $db->value("SELECT column_type FROM information_schema.columns WHERE table_schema = DATABASE() "
            . "AND table_name = 'receipt_cost_fix' AND column_name = 'kind'"), 'the new kind at the END: the stored fix and undo keep their values');
        self::assertSame(['receipt_cost_fix.sinv_document_id:bigint unsigned:YES', 'receipt_cost_fix.sinv_line_no:int unsigned:YES'],
            array_map('strval', $db->column("SELECT CONCAT(table_name, '.', column_name, ':', column_type, ':', is_nullable) FROM information_schema.columns "
                . "WHERE table_schema = DATABASE() AND table_name = 'receipt_cost_fix' AND column_name IN ('sinv_document_id', 'sinv_line_no') ORDER BY ordinal_position")));
        // Again, statement by statement as the migrator runs it: nothing more (the ALTER only while the kind is missing).
        foreach (SqlSplitter::split($sql) as $st) {
            $db->pdo()->exec($st);
        }
        self::assertSame($after, self::state($db));
        self::assertSame($rows, self::oldRows($db));

        // Its rules. The release before's inserts (no invoice columns) still pass.
        $ins = static fn (string $kind, ?string $cost, ?int $undoes, ?int $inv, ?int $line): int => $db->insert('INSERT INTO receipt_cost_fix (document_id, document_line, sku_id, '
            . "kind, booked_unit_cost, unit_cost, undoes_id, sinv_document_id, sinv_line_no, run_id, reason, actor) VALUES (9, 1, 9, ?, '0.580000', ?, ?, ?, ?, 'test_m103_run', "
            . "'made up', 'system:test')", [$kind, $cost, $undoes, $inv, $line]);
        $old = $db->insert("INSERT INTO receipt_cost_fix (document_id, document_line, sku_id, kind, booked_unit_cost, unit_cost, run_id, reason, actor) "
            . "VALUES (8, 1, 8, 'fix', '0.550000', '2.750000', 'test_m103_old', 'made up', 'system:test')");
        self::assertGreaterThan(0, $db->insert("INSERT INTO receipt_cost_fix (document_id, document_line, sku_id, kind, booked_unit_cost, undoes_id, run_id, reason, actor) "
            . "VALUES (8, 1, 8, 'undo', '0.550000', ?, 'test_m103_old2', 'made up', 'system:test')", [$old]), 'the old undo, as the release before writes it');
        $fi = $ins('fix_invoice', '2.900000', null, 4410, 32);
        self::assertGreaterThan(0, $ins('undo', null, $fi, null, null), 'an undo of a fix_invoice');
        self::assertSame(3819, self::mysqlError(static fn () => $ins('fix_invoice', null, null, 4410, 32)), 'a fix_invoice without its price');
        self::assertSame(3819, self::mysqlError(static fn () => $ins('fix_invoice', '2.900000', null, null, null)), 'a fix_invoice naming no invoice');
        self::assertSame(3819, self::mysqlError(static fn () => $ins('fix_invoice', '2.900000', null, 4410, null)), 'a fix_invoice naming no invoice line');
        self::assertSame(3819, self::mysqlError(static fn () => $ins('fix_invoice', '2.900000', $fi, 4410, 32)), 'a fix_invoice that undoes');
        self::assertSame(3819, self::mysqlError(static fn () => $ins('fix_invoice', '-0.010000', null, 4410, 32)), 'a fix_invoice below nothing');
        self::assertSame(3819, self::mysqlError(static fn () => $ins('fix', '2.900000', null, 4410, 32)), 'a fix naming an invoice');
        self::assertSame(3819, self::mysqlError(static fn () => $ins('undo', null, $fi, 4410, 32)), 'an undo naming an invoice');
        self::assertSame(3819, self::mysqlError(static fn () => $ins('undo', '2.900000', $fi, null, null)), 'an undo with a price');
        self::assertSame(3819, self::mysqlError(static fn () => $ins('fix', null, null, null, null)), 'a fix without its price (as 0098)');
    }
}
