<?php

declare(strict_types=1);

namespace CW\Tests\Integration;

use CW\Db;
use CW\Profit\SnapshotBody;
use CW\Schema\Grants;
use CW\Schema\SqlSplitter;
use CW\Tests\Support\IntegrationTestCase;
use CW\Tests\Support\MigrationFixture;

/**
 * 0106 (CW-1278, docs/decisions.md RPL13-RPL16): sale_order.repl_reason gains one word at the END of its list, returned_undelivered (a parcel
 * that came back to the shop not delivered), in ONE ALTER, ALGORITHM = INPLACE, LOCK = NONE, metadata only (the same InnoDB table: not rebuilt;
 * MySQL 8.4 refuses INSTANT for it), on top of the staff chat's 0105 (main 5031924e).
 * Nothing else changes (no table, no other column, key, rule, setting or grant); every existing row is kept exactly, the 0104 words with it; a
 * second run does nothing; the release before's own writes (its seven words) still pass; timed at production's size (76,339 orders on 18 Dec
 * 2026; 80,000 here).
 */
final class Migration0106Test extends IntegrationTestCase
{
    private const FILE = '0106_replacement_returned_undelivered.sql';
    private const ROWS = 80_000;
    private const BEFORE = "sale_order.repl_reason:enum('lost','damaged','faulty','wrong_item','missing','goodwill','other'):YES";
    private const AFTER = "sale_order.repl_reason:enum('lost','damaged','faulty','wrong_item','missing','goodwill','other','returned_undelivered'):YES";

    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            MigrationFixture::drop('m106', $this->dir);
        }
    }

    /** @return array<string, mixed> */
    private static function state(Db $db): array
    {
        return [
            'cols' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', column_name, ':', column_type, ':', is_nullable) "
                . 'FROM information_schema.columns WHERE table_schema = DATABASE() ORDER BY 1')),
            'col_meta' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', column_name, ':', IFNULL(column_default, '-'), ':', "
                . "IFNULL(character_set_name, '-'), ':', IFNULL(collation_name, '-'), ':', column_comment) FROM information_schema.columns "
                . 'WHERE table_schema = DATABASE() ORDER BY 1')),
            'tables' => array_map('strval', $db->column('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY 1')),
            'keys' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', index_name, ':', column_name, ':', seq_in_index) FROM information_schema.statistics "
                . 'WHERE table_schema = DATABASE() ORDER BY 1')),
            'checks' => array_map('strval', $db->column("SELECT CONCAT(constraint_name, ':', check_clause) FROM information_schema.check_constraints "
                . 'WHERE constraint_schema = DATABASE() ORDER BY 1')),
            'settings' => (int) $db->value('SELECT COUNT(*) FROM app_setting'),
        ];
    }

    /** InnoDB's id of sale_order: a rebuilt (or copied) table gets a new one. */
    private static function tableId(Db $db): int
    {
        return (int) $db->value("SELECT table_id FROM information_schema.innodb_tables WHERE name = CONCAT(DATABASE(), '/sale_order')");
    }

    /** sha256 of every sale_order row (the repl columns with them), in key order, worked out in PHP a page at a time. */
    private static function rowsHash(Db $db): string
    {
        $h = hash_init('sha256');
        $after = [0, ''];
        do {
            $rows = $db->all('SELECT channel_id, order_ref, order_no, paid_at, day, parent_ref, units, cost, sale_ex, delivery_ex, resends, resend_cost, margin_bp, '
                . 'snapshot_version, first_at, updated_at, repl_kind, repl_reason, repl_of FROM sale_order WHERE (channel_id, order_ref) > (?, ?) '
                . 'ORDER BY channel_id, order_ref LIMIT 5000', $after);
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

    public function testOneWordAtTheEndOfTheReasonListInstantlyTheRowsKeptAndItRunsAgainCleanly(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . self::FILE);
        $code = (string) preg_replace('/^--.*$/m', '', $sql);
        self::assertDoesNotMatchRegularExpression('/\bDELETE\s+FROM\b|\bUPDATE\s+\w+\s+SET\b|\bINSERT\s+INTO\b|\bDROP\s+(TABLE|COLUMN|INDEX)\b|\bCREATE\s+TABLE\b|\bADD\s+(COLUMN|INDEX|KEY)\b/i',
            $code, 'nothing written, deleted, dropped, added or made');
        self::assertStringContainsString('HOW IT IS APPLIED', $sql);
        self::assertStringContainsString('WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND', $sql);
        self::assertSame(1, preg_match_all('/\bALTER TABLE\b/', $code), 'one ALTER');
        self::assertSame(1, preg_match_all('/\bALTER TABLE sale_order MODIFY COLUMN repl_reason\b/', $code), 'of sale_order.repl_reason');
        self::assertStringContainsString('ALGORITHM = INPLACE, LOCK = NONE', $code, 'reads and writes go on; never a copy');
        self::assertStringNotContainsString('ALGORITHM = COPY', $code);
        $files = array_map('basename', glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: []);
        sort($files, SORT_STRING);
        $at = array_search(self::FILE, $files, true);
        self::assertIsInt($at);
        self::assertSame('0105_staff_chat.sql', $files[$at - 1], 'on top of the staff chat\'s 0105 (main 5031924e)');
        self::assertSame(['Select', 'Insert', 'Update'], Grants::desired('sale_order'), 'no grant change: never deleted');
        // the snapshot's list is the column's list, in the same order (SnapshotBody::REPLACEMENT_REASONS)
        self::assertSame("enum('" . implode("','", SnapshotBody::REPLACEMENT_REASONS) . "')", explode(':', self::AFTER)[1]);

        /** @var Db $db */
        [$db, $this->dir] = MigrationFixture::upTo('m106', $files[$at - 1]);
        $ch = $db->insert("INSERT INTO channel (code, name, mode) VALUES ('vapeandgo', 'Vape and Go', 'live')");
        $db->exec('SET SESSION cte_max_recursion_depth = ' . (self::ROWS + 10));
        $db->exec('INSERT INTO sale_order (channel_id, order_ref, order_no, paid_at, day, parent_ref, vat_bp, units, cost, sale_ex, snapshot_version, first_at, updated_at, '
            . 'repl_kind, repl_reason, repl_of) '
            . 'WITH RECURSIVE n AS (SELECT 1 AS i UNION ALL SELECT i + 1 FROM n WHERE i < ' . self::ROWS . ') '
            . "SELECT ?, CAST(1500000 + i AS CHAR), CAST(1500000 + i AS CHAR), TIMESTAMP('2026-10-28 10:00:00') + INTERVAL (i * 60) SECOND, "
            . "DATE(TIMESTAMP('2026-10-28 10:00:00') + INTERVAL (i * 60) SECOND), IF(i % 300 = 0, CAST(1500000 + i - 1 AS CHAR), NULL), 2000, 1, i % 900, i % 2000, 1, "
            . "'2026-12-18 10:00:00', '2026-12-18 10:00:00', IF(i % 500 = 0, IF(i % 1000 = 0, 'paid', 'free'), NULL), "
            . "IF(i % 500 = 0, ELT(1 + (i DIV 500) % 7, 'lost', 'damaged', 'faulty', 'wrong_item', 'missing', 'goodwill', 'other'), NULL), "
            . 'IF(i % 500 = 0, CAST(1500000 + i - 1 AS CHAR), NULL) FROM n', [$ch]);
        self::assertSame(self::ROWS, (int) $db->value('SELECT COUNT(*) FROM sale_order'));
        self::assertSame(7, (int) $db->value('SELECT COUNT(DISTINCT repl_reason) FROM sale_order'), 'every 0104 word on some row');
        $rows = self::rowsHash($db);
        $before = self::state($db);
        self::assertContains(self::BEFORE, $before['cols']);
        $tableId = self::tableId($db);
        self::assertGreaterThan(0, $tableId, 'InnoDB\'s table id is readable here');
        $t = hrtime(true);
        self::assertSame([self::FILE], MigrationFixture::migrateRest($db, $this->dir, self::FILE));
        $ms = intdiv(hrtime(true) - $t, 1_000_000);
        fwrite(STDERR, '[0106] applied to ' . self::ROWS . " orders in {$ms} ms\n");
        self::assertLessThan(20_000, $ms, 'well under the migrator\'s 30 s metadata-lock wait');
        $after = self::state($db);
        self::assertSame($tableId, self::tableId($db), 'metadata only: the same InnoDB table, never rebuilt');
        self::assertSame($rows, self::rowsHash($db), 'every row kept exactly, its reason with it');
        self::assertSame([self::AFTER], array_values(array_diff($after['cols'], $before['cols'])), 'the one column\'s list, nothing else');
        self::assertSame([self::BEFORE], array_values(array_diff($before['cols'], $after['cols'])));
        self::assertSame($before['col_meta'], $after['col_meta'], 'its default, character set, collation and comment kept');
        self::assertSame($before['tables'], $after['tables'], 'no table');
        self::assertSame($before['keys'], $after['keys'], 'no key');
        self::assertSame($before['checks'], $after['checks'], 'no rule');
        self::assertSame($before['settings'], $after['settings'], 'no setting');
        // Again, statement by statement as the migrator runs it: nothing more.
        foreach (SqlSplitter::split($sql) as $st) {
            $db->pdo()->exec($st);
        }
        self::assertSame($after, self::state($db));
        self::assertSame($rows, self::rowsHash($db));
        // The release before's writes (its seven words) pass; the new word is kept; a word outside the list is refused (strict mode).
        $db->exec("INSERT INTO sale_order (channel_id, order_ref, vat_bp, snapshot_version, first_at, updated_at) VALUES (?, '9', 2000, 1, '2026-12-18', '2026-12-18')", [$ch]);
        $db->exec("UPDATE sale_order SET repl_kind = 'free', repl_reason = 'goodwill', repl_of = '1500001' WHERE channel_id = ? AND order_ref = '9'", [$ch]);
        self::assertSame(['free', 'goodwill', '1500001'], array_values((array) $db->one("SELECT repl_kind, repl_reason, repl_of FROM sale_order WHERE order_ref = '9'")));
        $db->exec("UPDATE sale_order SET repl_reason = 'returned_undelivered' WHERE channel_id = ? AND order_ref = '9'", [$ch]);
        self::assertSame('returned_undelivered', $db->value("SELECT repl_reason FROM sale_order WHERE order_ref = '9'"));
        self::assertSame(1265, self::mysqlError(static fn () => $db->exec("UPDATE sale_order SET repl_reason = 'customer_paid' WHERE channel_id = ? AND order_ref = '9'", [$ch])),
            'customer_paid and none are the page\'s own, never stored');
    }
}
