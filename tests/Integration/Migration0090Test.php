<?php

declare(strict_types=1);

namespace CW\Tests\Integration;

use CW\Db;
use CW\Schema\SqlSplitter;
use CW\Tests\Support\IntegrationTestCase;
use CW\Tests\Support\MigrationFixture;

/**
 * 0090 (CW-1204, each shop order's points spent and coupon codes; docs/decisions.md PC1-PC11), applied to a scratch schema at 0089 that holds
 * a channel and a waiting snapshot: the two tables sale_discount and sale_discount_entry are made (empty, their keys and checks) and (F1, the
 * final review) order_snapshot_queue gets its two columns history and discounts_from (INSTANT; the waiting row: 0 and NULL), nothing else
 * changes (no other column, no row written or changed); run twice = once; stopped after each statement in turn then run again from the start,
 * the same end state. The newest-migration check (moved here from Migration0089Test).
 */
final class Migration0090Test extends IntegrationTestCase
{
    private const FILE = '0090_discount_split.sql';
    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            MigrationFixture::drop('m90', $this->dir);
        }
    }

    /** @return array{cols: list<string>, tables: list<string>, keys: list<string>, indexes: list<string>, channels: list<array<string, mixed>>, settings: int} */
    private static function state(Db $db): array
    {
        return [
            'cols' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', column_name, ':', column_type, ':', is_nullable, ':', COALESCE(column_default, 'NULL')) "
                . 'FROM information_schema.columns WHERE table_schema = DATABASE() ORDER BY 1')),
            'tables' => array_map('strval', $db->column('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY 1')),
            'keys' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', constraint_name, ':', constraint_type) FROM information_schema.table_constraints "
                . 'WHERE constraint_schema = DATABASE() ORDER BY 1')),
            'indexes' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', index_name, ':', GROUP_CONCAT(column_name ORDER BY seq_in_index)) "
                . 'FROM information_schema.statistics WHERE table_schema = DATABASE() GROUP BY table_name, index_name ORDER BY 1')),
            'channels' => $db->all('SELECT * FROM channel ORDER BY id'),
            'settings' => (int) $db->value('SELECT COUNT(*) FROM app_setting'),
        ];
    }

    public function testTheTwoTablesAndNothingElseAndItRunsAgainCleanlyFromAnyStop(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . self::FILE);
        self::assertDoesNotMatchRegularExpression('/\bDELETE\s+FROM\b|\bUPDATE\s+\w+\s+SET\b|\bINSERT\s+INTO\b|\bDROP\s+(TABLE|COLUMN|INDEX)\b/i', $sql,
            'nothing is written, changed or dropped');
        // the only ALTERs: the two queue columns, INSTANT
        preg_match_all('/\bALTER\s+TABLE\s+(\w+)\s+ADD\s+COLUMN\s+(\w+)\b[^\n]*ALGORITHM\s*=\s*INSTANT/i', $sql, $alters, PREG_SET_ORDER);
        self::assertSame([['order_snapshot_queue', 'history'], ['order_snapshot_queue', 'discounts_from']],
            array_map(static fn (array $a): array => [$a[1], $a[2]], $alters), 'F1: two INSTANT columns on the money job\'s queue');
        self::assertSame(2, preg_match_all('/\bALTER\s+TABLE\b/i', $sql), 'no other ALTER');
        $files = array_map('basename', glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: []);
        sort($files, SORT_STRING);
        $at = array_search(self::FILE, $files, true);
        self::assertIsInt($at);
        self::assertSame(self::FILE, end($files), 'the newest migration');
        self::assertSame('0089_orders_only_channel.sql', $files[$at - 1], 'on top of CW-1145\'s 0089');
        /** @var Db $db */
        [$db, $this->dir] = MigrationFixture::upTo('m90', $files[$at - 1]);
        $db->exec("INSERT INTO channel (code, name, mode) VALUES ('vapeandgo', 'Vape and Go', 'live')");
        $ch0 = (int) $db->value('SELECT id FROM channel');
        $db->exec("INSERT INTO order_snapshot_queue (channel_id, order_ref, version, body_hash, body, source, first_at, queued_at) VALUES (?, 'Q1', 1, ?, '{}', 'api', NOW(6), NOW(6))",
            [$ch0, str_repeat('a', 64)]);
        $before = self::state($db);

        self::assertSame([self::FILE], MigrationFixture::migrateRest($db, $this->dir, self::FILE));
        $after = self::state($db);
        self::assertSame(['sale_discount', 'sale_discount_entry'], array_values(array_diff($after['tables'], $before['tables'])));
        $own = static fn (string $c): bool => str_starts_with($c, 'sale_discount.') || str_starts_with($c, 'sale_discount_entry.');
        self::assertSame(['order_snapshot_queue.discounts_from:bigint unsigned:YES:NULL', 'order_snapshot_queue.history:tinyint(1):NO:0'],
            array_values(array_filter(array_diff($after['cols'], $before['cols']), static fn (string $c): bool => !$own($c))),
            'F1: the queue\'s two columns, no other column of another table');
        $q1 = $db->one("SELECT history, discounts_from FROM order_snapshot_queue WHERE order_ref = 'Q1'") ?? [];
        self::assertSame([0, true, null], [(int) ($q1['history'] ?? -1), array_key_exists('discounts_from', $q1), $q1['discounts_from'] ?? null],
            'F1: the snapshot waiting before: live (0), its own list (NULL)');
        self::assertSame([], array_values(array_diff($before['cols'], $after['cols'])), 'no column changed or gone');
        self::assertEqualsCanonicalizing(['sale_discount.PRIMARY:PRIMARY KEY', 'sale_discount.fk_sale_discount_order:FOREIGN KEY', 'sale_discount.ck_sale_discount_figures:CHECK',
            'sale_discount_entry.PRIMARY:PRIMARY KEY', 'sale_discount_entry.fk_sale_discount_entry_order:FOREIGN KEY', 'sale_discount_entry.ck_sale_discount_entry_shape:CHECK'],
            array_values(array_diff($after['keys'], $before['keys'])));
        self::assertEqualsCanonicalizing(['sale_discount.PRIMARY:channel_id,order_ref', 'sale_discount.ix_sale_discount_day:channel_id,day',
            'sale_discount.ix_sale_discount_differs:channel_id,differs,day', 'sale_discount_entry.PRIMARY:channel_id,order_ref,pos',
            'sale_discount_entry.ix_sale_discount_entry_day:channel_id,kind,day,code,amount_inc'], array_values(array_diff($after['indexes'], $before['indexes'])),
            'the indexes the Dashboard and the invariant read (measured: tests/perf/discount_split_bench.php)');
        self::assertSame([], array_values(array_diff($before['indexes'], $after['indexes'])), 'no index of another table changed or gone');
        self::assertSame($before['channels'], $after['channels'], 'the channel untouched');
        $db->exec("DELETE FROM order_snapshot_queue WHERE order_ref = 'Q1'");
        $after = self::state($db);
        self::assertSame($before['settings'], $after['settings'], 'no setting');
        self::assertSame([0, 0], [(int) $db->value('SELECT COUNT(*) FROM sale_discount'), (int) $db->value('SELECT COUNT(*) FROM sale_discount_entry')], 'both empty');
        // the checks hold (the scratch session without foreign key checks: no sale_order is made here)
        $ch = (int) $db->value('SELECT id FROM channel');
        $db->exec('SET FOREIGN_KEY_CHECKS = 0');
        $db->exec("INSERT INTO sale_discount (channel_id, order_ref, snapshot_version, updated_at) VALUES ({$ch}, 'T1', 1, NOW(6))");
        foreach (["INSERT INTO sale_discount (channel_id, order_ref, points_inc, snapshot_version, updated_at) VALUES ({$ch}, 'T2', -1, 1, NOW(6))",
            "INSERT INTO sale_discount (channel_id, order_ref, differs, snapshot_version, updated_at) VALUES ({$ch}, 'T3', 2, 1, NOW(6))",
            "INSERT INTO sale_discount_entry (channel_id, order_ref, pos, kind, code, points, amount_inc) VALUES ({$ch}, 'T1', 0, 'coupon', 'ZZTEST', 10, 100)",
            "INSERT INTO sale_discount_entry (channel_id, order_ref, pos, kind, code, points, amount_inc) VALUES ({$ch}, 'T1', 1, 'points', 'ZZTEST', 10, 100)",
            "INSERT INTO sale_discount_entry (channel_id, order_ref, pos, kind, code, points, amount_inc) VALUES ({$ch}, 'T1', 2, 'points', NULL, NULL, 100)",
            "INSERT INTO sale_discount_entry (channel_id, order_ref, pos, kind, code, points, amount_inc) VALUES ({$ch}, 'T1', 3, 'coupon', 'ZZTEST', NULL, -1)"] as $bad) {
            self::assertSame(3819, self::mysqlError(static fn () => $db->exec($bad)), $bad);
        }
        $db->exec("INSERT INTO sale_discount_entry (channel_id, order_ref, pos, kind, code, points, amount_inc) VALUES ({$ch}, 'T1', 0, 'coupon', 'ZZTEST', NULL, 320)");
        $db->exec("INSERT INTO sale_discount_entry (channel_id, order_ref, pos, kind, code, points, amount_inc) VALUES ({$ch}, 'T1', 1, 'points', NULL, 1250, 1250)");
        $db->exec('SET FOREIGN_KEY_CHECKS = 1');
        self::assertSame(1452, self::mysqlError(static fn () => $db->exec("INSERT INTO sale_discount (channel_id, order_ref, snapshot_version, updated_at) VALUES ({$ch}, 'T9', 1, NOW(6))")),
            'a row needs its sale_order');
        $db->exec('DELETE FROM sale_discount_entry');
        $db->exec('DELETE FROM sale_discount');

        // Run twice = once.
        $statements = SqlSplitter::split($sql);
        self::assertCount(10, $statements, 'two CREATE TABLE, then twice SET / PREPARE / EXECUTE / DEALLOCATE');
        foreach ($statements as $st) {
            $db->pdo()->exec($st);
        }
        self::assertSame($after, self::state($db), 'every statement again changes nothing');

        // Stopped after each statement in turn, then run again from the start: the same end state (back to 0089's shape for each stop).
        for ($stop = 0; $stop < count($statements); $stop++) {
            $db->pdo()->exec('DROP TABLE IF EXISTS sale_discount_entry');
            $db->pdo()->exec('DROP TABLE IF EXISTS sale_discount');
            foreach (['history', 'discounts_from'] as $col) {
                if ((int) $db->value('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                    ['order_snapshot_queue', $col]) === 1) {
                    // COPY: dropping and adding INSTANT columns again and again would reach InnoDB's row-version limit on the scratch table
                    $db->pdo()->exec("ALTER TABLE order_snapshot_queue DROP COLUMN {$col}, ALGORITHM = COPY");
                }
            }
            self::assertSame([$before['tables'], $before['cols']], [self::state($db)['tables'], self::state($db)['cols']], 'back to 0089\'s shape');
            for ($i = 0; $i <= $stop; $i++) {
                $db->pdo()->exec($statements[$i]);
            }
            foreach ($statements as $st) {
                $db->pdo()->exec($st);
            }
            $now = self::state($db);
            self::assertSame([$after['cols'], $after['keys'], $after['indexes'], $after['tables']], [$now['cols'], $now['keys'], $now['indexes'], $now['tables']],
                "stopped after statement {$stop}: the same end state");
        }
    }
}
