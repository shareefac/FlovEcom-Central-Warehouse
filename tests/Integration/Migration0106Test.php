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
 * that came back to the shop not delivered), in ONE ALTER, ALGORITHM = COPY, LOCK = SHARED (MySQL 8.4 refuses INSTANT and INPLACE for it, 1845:
 * reads go on, writes wait for the copy), on top of the staff chat's 0105 (main 5031924e).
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
    private ?string $dir2 = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            MigrationFixture::drop('m106', $this->dir);
        }
        if ($this->dir2 !== null) {
            MigrationFixture::drop('m106b', $this->dir2);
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

    /** sha256 of every sale_order row, EVERY column (as the server returns it, JSON per row: no two rows can read alike), in key order, a page at a time. */
    private static function rowsHash(Db $db): string
    {
        $h = hash_init('sha256');
        $after = [0, ''];
        do {
            $rows = $db->all('SELECT * FROM sale_order WHERE (channel_id, order_ref) > (?, ?) ORDER BY channel_id, order_ref LIMIT 5000', $after);
            foreach ($rows as $r) {
                hash_update($h, json_encode($r, JSON_THROW_ON_ERROR) . "\n");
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
        self::assertStringContainsString('ALGORITHM = COPY, LOCK = SHARED', $code, 'one copy: reads go on, writes wait for it');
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
        $t = hrtime(true);
        self::assertSame([self::FILE], MigrationFixture::migrateRest($db, $this->dir, self::FILE));
        $ms = intdiv(hrtime(true) - $t, 1_000_000);
        fwrite(STDERR, '[0106] applied to ' . self::ROWS . " orders in {$ms} ms\n");
        self::assertLessThan(20_000, $ms, 'the copy\'s own time, measured (CW is paused for an install with --migrate: install_cron.sh)');
        $after = self::state($db);
        self::assertSame($rows, self::rowsHash($db), 'every row kept exactly, its reason with it');
        self::assertSame([self::AFTER], array_values(array_diff($after['cols'], $before['cols'])), 'the one column\'s list, nothing else');
        self::assertSame([self::BEFORE], array_values(array_diff($before['cols'], $after['cols'])));
        self::assertSame($before['col_meta'], $after['col_meta'], 'its default, character set, collation and comment kept');
        self::assertSame($before['tables'], $after['tables'], 'no table');
        self::assertSame($before['keys'], $after['keys'], 'no key');
        self::assertSame($before['checks'], $after['checks'], 'no rule');
        self::assertSame($before['settings'], $after['settings'], 'no setting');
        // Again, statement by statement as the migrator runs it: the second of the three ways (nothing) is the one taken.
        foreach (SqlSplitter::split($sql) as $st) {
            $db->pdo()->exec($st);
        }
        self::assertSame('DO 0', $db->value('SELECT @cw_0106_reason'), 'a second run does nothing');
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

    /**
     * Any other column than 0104's (another list, or 0104's list in another collation): through the MIGRATOR, 0106 STOPS (error 1054 naming
     * why), nothing changes and 0106 is NOT recorded, so the release before itself still runs on the schema; with the column put back to 0104's
     * definition the migrator then applies it.
     */
    public function testAnyOtherColumnStopsAtTheMigratorUnrecordedAndThe0104OneThenMigrates(): void
    {
        $files = array_map('basename', glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: []);
        sort($files, SORT_STRING);
        /** @var Db $db */
        [$db, $this->dir2] = MigrationFixture::upTo('m106b', '0105_staff_chat.sql');
        $ch = $db->insert("INSERT INTO channel (code, name, mode) VALUES ('vapeandgo', 'Vape and Go', 'live')");
        $db->exec("INSERT INTO sale_order (channel_id, order_ref, vat_bp, snapshot_version, first_at, updated_at, repl_kind, repl_reason) VALUES "
            . "(?, '1', 2000, 1, '2026-12-18', '2026-12-18', 'free', 'lost'), (?, '2', 2000, 1, '2026-12-18', '2026-12-18', 'paid', 'other')", [$ch, $ch]);
        $comment = "COMMENT 'CW-1147: why, as the shop sent it (any other word = other); NULL: none sent'";
        $odd = [
            'another list' => "ENUM('other','lost','damaged','faulty','wrong_item','missing','goodwill') NULL {$comment}",
            '0104\'s list, another collation' => "ENUM('lost','damaged','faulty','wrong_item','missing','goodwill','other') CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL {$comment}",
        ];
        foreach ($odd as $what => $def) {
            $db->exec("ALTER TABLE sale_order MODIFY COLUMN repl_reason {$def}");
            $before = self::state($db);
            $rows = self::rowsHash($db);
            $err = null;
            try {
                MigrationFixture::migrateRest($db, $this->dir2, self::FILE);
            } catch (\Throwable $e) {
                $err = $e->getMessage();
            }
            self::assertNotNull($err, "{$what}: stopped");
            self::assertStringContainsString('cw_0106_stops_sale_order_repl_reason_is_not_0104s_list', (string) $err, $what);
            self::assertStringContainsString('1054', (string) $err, $what);
            self::assertSame(0, (int) $db->value("SELECT COUNT(*) FROM schema_migrations WHERE version = ?", [self::FILE]), "{$what}: 0106 not recorded");
            self::assertSame('0105_staff_chat.sql', $db->value('SELECT MAX(version) FROM schema_migrations'), "{$what}: the release before's schema still");
            self::assertSame($before, self::state($db), "{$what}: nothing changed");
            self::assertSame($rows, self::rowsHash($db));
        }
        // put back to 0104's definition: the migrator applies 0106
        $db->exec("ALTER TABLE sale_order MODIFY COLUMN repl_reason ENUM('lost','damaged','faulty','wrong_item','missing','goodwill','other') NULL {$comment}");
        $rows = self::rowsHash($db);
        self::assertSame([self::FILE], MigrationFixture::migrateRest($db, $this->dir2, self::FILE));
        self::assertContains(self::AFTER, self::state($db)['cols']);
        self::assertSame(1, (int) $db->value("SELECT COUNT(*) FROM schema_migrations WHERE version = ?", [self::FILE]));
        self::assertSame($rows, self::rowsHash($db), 'the two rows kept');
    }
}
