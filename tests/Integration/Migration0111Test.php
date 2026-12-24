<?php

declare(strict_types=1);

namespace CW\Tests\Integration;

use CW\Schema\Grants;
use CW\Schema\SqlSplitter;
use CW\Tests\Support\IntegrationTestCase;
use CW\Tests\Support\MigrationFixture;

/** 0111 (CW-1313, docs/decisions.md OI1, OI2, OI6): one new table and nothing else; run again it changes nothing. */
final class Migration0111Test extends IntegrationTestCase
{
    private const FILE = '0111_orders_only_items.sql';

    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            MigrationFixture::drop('m111', $this->dir);
            $this->dir = null;
        }
        parent::tearDown();
    }

    public function testOneTableWithoutAForeignKeyAndItRunsAgainCleanly(): void
    {
        [$db, $this->dir] = MigrationFixture::upTo('m111', '0110_reorder_five.sql');
        $schema = static fn (): array => [
            $db->column("SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME, ':', COLUMN_TYPE, ':', IS_NULLABLE) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY 1"),
            $db->column("SELECT CONCAT(TABLE_NAME, '.', INDEX_NAME, ':', SEQ_IN_INDEX, ':', COALESCE(COLUMN_NAME, EXPRESSION)) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() ORDER BY 1"),
            $db->column("SELECT CONCAT(TABLE_NAME, '.', CONSTRAINT_NAME, ':', CONSTRAINT_TYPE) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() ORDER BY 1"),
        ];
        $before = $schema();
        self::assertSame([self::FILE], MigrationFixture::migrateRest($db, (string) $this->dir, self::FILE));
        $after = $schema();
        $new = array_map(static fn (int $k): array => array_values(array_diff($after[$k], $before[$k])), [0, 1, 2]);
        self::assertSame([[], [], []], array_map(static fn (int $k): array => array_values(array_diff($before[$k], $after[$k])), [0, 1, 2]), 'nothing taken away or changed');
        self::assertSame([
            ['orders_only_item.channel_id:smallint unsigned:NO', 'orders_only_item.first_asked_at:datetime(6):NO', 'orders_only_item.last_asked_at:datetime(6):NO', 'orders_only_item.sku_id:int unsigned:NO'],
            ['orders_only_item.ix_orders_only_item_sku:1:sku_id', 'orders_only_item.ix_orders_only_item_sku:2:channel_id', 'orders_only_item.ix_orders_only_item_sku:3:last_asked_at',
                'orders_only_item.PRIMARY:1:channel_id', 'orders_only_item.PRIMARY:2:sku_id'],
            ['orders_only_item.PRIMARY:PRIMARY KEY'],
        ], $new, 'no foreign key: a shop\'s question never waits for an item someone holds');
        self::assertSame(0, (int) $db->value('SELECT COUNT(*) FROM orders_only_item'), 'filled by the shops\' own questions');
        foreach (SqlSplitter::split((string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . self::FILE)) as $st) {
            $db->pdo()->exec($st);
        }
        self::assertSame($after, $schema());
        self::assertSame(['Select', 'Insert', 'Update'], Grants::desired('orders_only_item'), 'never deleted by the app');
    }
}
