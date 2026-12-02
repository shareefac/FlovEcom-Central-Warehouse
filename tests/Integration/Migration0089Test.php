<?php

declare(strict_types=1);

namespace CW\Tests\Integration;

use CW\Db;
use CW\Schema\SqlSplitter;
use CW\Tests\Support\IntegrationTestCase;
use CW\Tests\Support\MigrationFixture;

/**
 * 0089 (CW-1145, Hayati Vapes' orders hold and take stock; docs/decisions.md HY1, HY5), applied to a scratch schema at 0088 that holds a
 * channel: channel.kind is added with every existing channel a `site` (its default), the table orders_only_exception is made (empty, its
 * keys and checks), nothing else changes (no channel made, no row of any table written or changed); run twice = once; stopped after
 * each statement in turn then run again from the start, the same end state.
 */
final class Migration0089Test extends IntegrationTestCase
{
    private const FILE = '0089_orders_only_channel.sql';
    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            MigrationFixture::drop('m89', $this->dir);
        }
    }

    /** @return array{cols: list<string>, tables: list<string>, keys: list<string>, channels: list<array<string, mixed>>, settings: int} */
    private static function state(Db $db): array
    {
        return [
            'cols' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', column_name, ':', column_type, ':', is_nullable, ':', COALESCE(column_default, 'NULL')) "
                . 'FROM information_schema.columns WHERE table_schema = DATABASE() ORDER BY 1')),
            'tables' => array_map('strval', $db->column('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY 1')),
            'keys' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', constraint_name, ':', constraint_type) FROM information_schema.table_constraints "
                . 'WHERE constraint_schema = DATABASE() ORDER BY 1')),
            'channels' => $db->all('SELECT * FROM channel ORDER BY id'),
            'settings' => (int) $db->value('SELECT COUNT(*) FROM app_setting'),
        ];
    }

    public function testTheKindAndTheExceptionTableAndItRunsAgainCleanlyFromAnyStop(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . self::FILE);
        self::assertDoesNotMatchRegularExpression('/\bDELETE\s+FROM\b|\bUPDATE\s+\w+\s+SET\b|\bINSERT\s+INTO\b|\bDROP\s+(TABLE|COLUMN|INDEX)\b/i', $sql,
            'nothing is written, changed or dropped: structure only');
        $files = array_map('basename', glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: []);
        sort($files, SORT_STRING);
        $at = array_search(self::FILE, $files, true);
        self::assertIsInt($at);
        // (0090, CW-1204, and 0091, CW-1193, come after it - one release, combined-0421: the newest-migration check moved to Migration0091Test)
        self::assertSame('0088_owner_view.sql', $files[$at - 1], 'on top of CW-1198\'s 0088');
        /** @var Db $db */
        [$db, $this->dir] = MigrationFixture::upTo('m89', $files[$at - 1]);
        $db->exec("INSERT INTO channel (code, name, mode) VALUES ('vapeandgo', 'Vape and Go', 'live')");
        $before = self::state($db);

        self::assertSame([self::FILE], MigrationFixture::migrateRest($db, $this->dir, self::FILE));
        $after = self::state($db);
        self::assertSame(["channel.kind:enum('site','orders_only'):NO:site"],
            array_values(array_filter(array_diff($after['cols'], $before['cols']), static fn (string $c): bool => str_starts_with($c, 'channel.'))));
        self::assertSame(['orders_only_exception'], array_values(array_diff($after['tables'], $before['tables'])));
        self::assertEqualsCanonicalizing(['orders_only_exception.ck_orders_only_exception_closed:CHECK', 'orders_only_exception.ck_orders_only_exception_units:CHECK',
            'orders_only_exception.fk_orders_only_exception_channel:FOREIGN KEY', 'orders_only_exception.fk_orders_only_exception_by:FOREIGN KEY',
            'orders_only_exception.PRIMARY:PRIMARY KEY', 'orders_only_exception.uq_orders_only_exception_open:UNIQUE'], array_values(array_diff($after['keys'], $before['keys'])));
        self::assertSame(['site'], array_column($after['channels'], 'kind'), 'an existing channel is a site');
        self::assertSame($before['settings'], $after['settings'], 'no setting');
        self::assertSame(0, (int) $db->value('SELECT COUNT(*) FROM orders_only_exception'));
        // the checks hold: units above 0; open = no closed time
        $ch = (int) $db->value('SELECT id FROM channel');
        foreach (["INSERT INTO orders_only_exception (channel_id, order_key, order_ref, item_code, reason, units) VALUES ({$ch}, 'W1', 'W1.1', 'CW-000001', 'unknown_item', 0)",
            "INSERT INTO orders_only_exception (channel_id, order_key, order_ref, item_code, reason, units, status) VALUES ({$ch}, 'W1', 'W1.1', 'CW-000001', 'unknown_item', 1, 'closed')",
            "INSERT INTO orders_only_exception (channel_id, order_key, order_ref, item_code, reason, units, status, closed_at, closed_how) VALUES ({$ch}, 'W1', 'W1.1', "
                . "'CW-000001', 'unknown_item', 1, 'closed', NOW(6), 'person')"] as $bad) {
            self::assertSame(3819, self::mysqlError(static fn () => $db->exec($bad)), $bad);
        }
        // one OPEN row per (channel, code, ORDER) whatever the ref (A3); closed ones never collide (a new problem opens a new row)
        $open = static fn (string $ref): string => "INSERT INTO orders_only_exception (channel_id, order_key, order_ref, item_code, reason, units) VALUES ({$ch}, 'W1', '{$ref}', "
            . "'CW-000001', 'unknown_item', 1)";
        $db->exec($open('W1.1'));
        self::assertSame(1062, self::mysqlError(static fn () => $db->exec($open('W1.2'))), 'a second open row of the same code and order (another ref)');
        $db->exec("UPDATE orders_only_exception SET status = 'closed', closed_at = NOW(6), closed_how = 'linked', closed_note = 'linked by W1.3'");
        $db->exec($open('W1.2'));
        self::assertSame([['closed', null], ['open', 'W1']], array_map(static fn (array $r): array => [$r['status'], $r['open_order_key']],
            $db->all('SELECT status, open_order_key FROM orders_only_exception ORDER BY id')));
        $db->exec('DELETE FROM orders_only_exception');

        // Run twice = once.
        $statements = SqlSplitter::split($sql);
        foreach ($statements as $st) {
            $db->pdo()->exec($st);
        }
        self::assertSame($after, self::state($db), 'every statement again changes nothing');

        // Stopped after each statement in turn, then run again from the start: the same end state (back to 0088's shape for each stop).
        for ($stop = 0; $stop < count($statements); $stop++) {
            $db->pdo()->exec('DROP TABLE IF EXISTS orders_only_exception');
            // COPY: dropping and adding INSTANT columns again and again would reach InnoDB's row-version limit on the scratch table
            $db->pdo()->exec('ALTER TABLE channel DROP COLUMN kind, ALGORITHM = COPY');
            for ($i = 0; $i <= $stop; $i++) {
                $db->pdo()->exec($statements[$i]);
            }
            foreach ($statements as $st) {
                $db->pdo()->exec($st);
            }
            self::assertSame($after['cols'], self::state($db)['cols'], "stopped after statement {$stop}: the same columns");
            self::assertSame($after['keys'], self::state($db)['keys'], "stopped after statement {$stop}: the same keys");
            self::assertSame($after['channels'], self::state($db)['channels'], "stopped after statement {$stop}");
        }
    }
}
