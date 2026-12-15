<?php

declare(strict_types=1);

namespace CW\Tests\Integration;

use CW\Db;
use CW\Schema\Grants;
use CW\Schema\SqlSplitter;
use CW\Tests\Support\IntegrationTestCase;
use CW\Tests\Support\MigrationFixture;

/**
 * 0104 (CW-1147 part 1, docs/decisions.md RPL2b, RPL8, RPL9): sale_order gains repl_kind, repl_reason and repl_of (NULL on every row there is) in ONE
 * ALTER, ALGORITHM = INSTANT, and the index ix_sale_order_repl (repl_kind, day) INPLACE with no lock; on top of CW-1267's 0103 (main 9390c583).
 * Nothing else changes (no table, no other column or key, no setting, no grant: sale_order stays select, insert, update); every existing row is
 * kept exactly; a second run does nothing; the release before's own insert (naming none of them) still passes; timed at production's size
 * (70,710 orders on 15 Dec 2026; 72,000 here).
 */
final class Migration0104Test extends IntegrationTestCase
{
    private const FILE = '0104_replacement_info.sql';
    private const ROWS = 72_000;

    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            MigrationFixture::drop('m104', $this->dir);
        }
    }

    /** @return array<string, mixed> */
    private static function state(Db $db): array
    {
        return [
            'cols' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', column_name, ':', column_type, ':', is_nullable) "
                . 'FROM information_schema.columns WHERE table_schema = DATABASE() ORDER BY 1')),
            'tables' => array_map('strval', $db->column('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY 1')),
            'keys' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', index_name, ':', column_name, ':', seq_in_index) FROM information_schema.statistics "
                . 'WHERE table_schema = DATABASE() ORDER BY 1')),
            'checks' => array_map('strval', $db->column("SELECT CONCAT(constraint_name, ':', check_clause) FROM information_schema.check_constraints "
                . 'WHERE constraint_schema = DATABASE() ORDER BY 1')),
            'settings' => (int) $db->value('SELECT COUNT(*) FROM app_setting'),
        ];
    }

    /**
     * sha256 of every sale_order row's columns before 0104, in key order (the old rows kept exactly), worked out in PHP a page at a time (the final
     * review C7: GROUP_CONCAT stops at group_concat_max_len, 1,024 bytes by default, so it held only the first rows).
     */
    private static function rowsHash(Db $db): string
    {
        $h = hash_init('sha256');
        $after = [0, ''];
        do {
            $rows = $db->all('SELECT channel_id, order_ref, order_no, paid_at, day, parent_ref, units, cost, sale_ex, delivery_ex, resends, resend_cost, margin_bp, '
                . 'snapshot_version, first_at, updated_at FROM sale_order WHERE (channel_id, order_ref) > (?, ?) ORDER BY channel_id, order_ref LIMIT 5000', $after);
            foreach ($rows as $r) {
                hash_update($h, implode('|', array_map(static fn (mixed $v): string => $v === null ? '-' : (string) $v, $r)) . "\n");
            }
            $last = end($rows);
            if ($last !== false) {
                $after = [(int) $last['channel_id'], (string) $last['order_ref']];
            }
        } while (count($rows) === 5000);
        return hash_final($h);
    }

    public function testThreeColumnsAndAnIndexOnTopOf0103TheRowsKeptAndItRunsAgainCleanly(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . self::FILE);
        $code = (string) preg_replace('/^--.*$/m', '', $sql);
        self::assertDoesNotMatchRegularExpression('/\bDELETE\s+FROM\b|\bUPDATE\s+\w+\s+SET\b|\bINSERT\s+INTO\b|\bDROP\s+(TABLE|COLUMN|INDEX)\b|\bCREATE\s+TABLE\b/i', $code,
            'nothing written, deleted, dropped or made');
        self::assertStringContainsString('HOW IT IS APPLIED', $sql);
        self::assertStringContainsString('WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND', $sql);
        self::assertSame(2, preg_match_all('/\bALTER TABLE sale_order\b/', $code), 'two ALTERs, both of sale_order');
        self::assertStringContainsString('ALGORITHM = INSTANT', $code, 'the columns: metadata only, or the statement fails');
        self::assertStringContainsString('ALGORITHM = INPLACE, LOCK = NONE', $code, 'the index: reads and writes go on');
        $files = array_map('basename', glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: []);
        sort($files, SORT_STRING);
        $at = array_search(self::FILE, $files, true);
        self::assertIsInt($at);
        self::assertSame('0103_receipt_cost_fix_invoice.sql', $files[$at - 1], 'on top of CW-1267\'s 0103 (main 9390c583)');
        self::assertSame(['Select', 'Insert', 'Update'], Grants::desired('sale_order'), 'no grant change: never deleted');

        /** @var Db $db */
        [$db, $this->dir] = MigrationFixture::upTo('m104', $files[$at - 1]);
        $ch = $db->insert("INSERT INTO channel (code, name, mode) VALUES ('vapeandgo', 'Vape and Go', 'live')");
        $db->exec('SET SESSION cte_max_recursion_depth = ' . (self::ROWS + 10));
        $db->exec('INSERT INTO sale_order (channel_id, order_ref, order_no, paid_at, day, parent_ref, vat_bp, units, cost, sale_ex, snapshot_version, first_at, updated_at) '
            . 'WITH RECURSIVE n AS (SELECT 1 AS i UNION ALL SELECT i + 1 FROM n WHERE i < ' . self::ROWS . ') '
            . "SELECT ?, CAST(1500000 + i AS CHAR), CAST(1500000 + i AS CHAR), TIMESTAMP('2026-10-28 10:00:00') + INTERVAL (i * 60) SECOND, "
            . "DATE(TIMESTAMP('2026-10-28 10:00:00') + INTERVAL (i * 60) SECOND), IF(i % 300 = 0, CAST(1500000 + i - 1 AS CHAR), NULL), 2000, 1, i % 900, i % 2000, 1, "
            . "'2026-12-15 10:00:00', '2026-12-15 10:00:00' FROM n", [$ch]);
        self::assertSame(self::ROWS, (int) $db->value('SELECT COUNT(*) FROM sale_order'));
        $rows = self::rowsHash($db);
        // the final review C7 (Codex L2): the fingerprint holds EVERY row (GROUP_CONCAT stops at group_concat_max_len): a change of the last row moves it
        $last = (string) $db->value('SELECT order_ref FROM sale_order ORDER BY channel_id DESC, order_ref DESC LIMIT 1');
        $db->exec('UPDATE sale_order SET cost = cost + 1 WHERE channel_id = ? AND order_ref = ?', [$ch, $last]);
        self::assertNotSame($rows, self::rowsHash($db), 'the last row is in the fingerprint');
        $db->exec('UPDATE sale_order SET cost = cost - 1 WHERE channel_id = ? AND order_ref = ?', [$ch, $last]);
        self::assertSame($rows, self::rowsHash($db));
        $before = self::state($db);
        $t = hrtime(true);
        self::assertSame([self::FILE], MigrationFixture::migrateRest($db, $this->dir, self::FILE));
        $ms = intdiv(hrtime(true) - $t, 1_000_000);
        fwrite(STDERR, '[0104] applied to ' . self::ROWS . " orders in {$ms} ms\n");
        self::assertLessThan(20_000, $ms, 'well under the migrator\'s 30 s metadata-lock wait');
        $after = self::state($db);
        self::assertSame($rows, self::rowsHash($db), 'every row kept exactly');
        self::assertSame(self::ROWS, (int) $db->value('SELECT COUNT(*) FROM sale_order WHERE repl_kind IS NULL AND repl_reason IS NULL AND repl_of IS NULL'), 'NULL on every row');
        self::assertSame($before['tables'], $after['tables'], 'no table');
        self::assertSame($before['checks'], $after['checks'], 'no rule');
        self::assertSame($before['settings'], $after['settings'], 'no setting');
        self::assertSame(["sale_order.repl_kind:enum('free','paid'):YES", 'sale_order.repl_of:varchar(64):YES',
            "sale_order.repl_reason:enum('lost','damaged','faulty','wrong_item','missing','goodwill','other'):YES"],
            array_values(array_diff($after['cols'], $before['cols'])), 'the three columns, nothing else');
        self::assertSame([], array_values(array_diff($before['cols'], $after['cols'])));
        self::assertSame(['sale_order.ix_sale_order_repl:day:2', 'sale_order.ix_sale_order_repl:repl_kind:1'], array_values(array_diff($after['keys'], $before['keys'])),
            'the one index');
        self::assertSame([], array_values(array_diff($before['keys'], $after['keys'])));
        // Again, statement by statement as the migrator runs it: nothing more.
        foreach (SqlSplitter::split($sql) as $st) {
            $db->pdo()->exec($st);
        }
        self::assertSame($after, self::state($db));
        self::assertSame($rows, self::rowsHash($db));
        // The release before's insert (naming none of the columns) passes; a value outside the lists is refused (strict mode).
        $db->exec("INSERT INTO sale_order (channel_id, order_ref, vat_bp, snapshot_version, first_at, updated_at) VALUES (?, '9', 2000, 1, '2026-12-15', '2026-12-15')", [$ch]);
        self::assertSame(1265, self::mysqlError(static fn () => $db->exec("UPDATE sale_order SET repl_kind = 'customer_paid' WHERE channel_id = ? AND order_ref = '9'", [$ch])),
            'only free or paid');
        $db->exec("UPDATE sale_order SET repl_kind = 'paid', repl_reason = 'wrong_item', repl_of = '1500001' WHERE channel_id = ? AND order_ref = '9'", [$ch]);
        self::assertSame(['paid', 'wrong_item', '1500001'], array_values((array) $db->one("SELECT repl_kind, repl_reason, repl_of FROM sale_order WHERE order_ref = '9'")));
    }
}
