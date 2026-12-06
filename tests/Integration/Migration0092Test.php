<?php

declare(strict_types=1);

namespace CW\Tests\Integration;

use CW\Db;
use CW\Schema\SqlSplitter;
use CW\Tests\Support\IntegrationTestCase;
use CW\Tests\Support\MigrationFixture;

/**
 * 0092 and 0093 (the swap release; docs/decisions.md SW9, SW13, SW24), applied to a scratch schema at 0091 (the live release 1ebf6492's last) that
 * holds an order with a line and a day row: 0092 adds the table sale_swap, sale_line.swap_kept, five sale_order columns and profit_day.swaps (every
 * existing row reads 0) and the setting profit.swap_rule "on" with its baseline; 0093 the setting stock.cancel_reason_rule "on" with its baseline.
 * No row is changed; run twice = once; stopped after each statement in turn and run again from the start: the same end state.
 */
final class Migration0092Test extends IntegrationTestCase
{
    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            MigrationFixture::drop('m92', $this->dir);
        }
    }

    /** @return array<string, mixed> */
    private static function state(Db $db): array
    {
        return [
            'cols' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', column_name, ':', column_type, ':', is_nullable, ':', COALESCE(column_default, 'NULL')) "
                . 'FROM information_schema.columns WHERE table_schema = DATABASE() ORDER BY 1')),
            'tables' => array_map('strval', $db->column('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY 1')),
            'keys' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', index_name, ':', column_name, ':', seq_in_index) FROM information_schema.statistics "
                . 'WHERE table_schema = DATABASE() ORDER BY 1')),
            'settings' => $db->all("SELECT setting_key, CAST(value_json AS CHAR) AS v, provisional, decision FROM app_setting WHERE setting_key IN ('profit.swap_rule', "
                . "'stock.cancel_reason_rule') ORDER BY setting_key"),
            'baselines' => $db->all("SELECT subject_key, version, action FROM config_change WHERE subject_type = 'setting' AND subject_key IN ('profit.swap_rule', "
                . "'stock.cancel_reason_rule') ORDER BY subject_key, version"),
            'orders' => $db->all('SELECT * FROM sale_order ORDER BY order_ref'),
            'lines' => $db->all('SELECT * FROM sale_line ORDER BY line_id'),
            'days' => $db->all('SELECT * FROM profit_day ORDER BY day'),
        ];
    }

    /** Back to the schema at 0091 (structure and the two settings), the rows kept. */
    private static function undo(Db $db): void
    {
        $db->pdo()->exec('DROP TABLE IF EXISTS sale_swap');
        // COPY: dropping and adding INSTANT columns again and again would reach InnoDB's row-version limit on the scratch tables
        foreach (['sale_line' => ['swap_kept'], 'sale_order' => ['swap_kept', 'swaps', 'swap_cost', 'swap_open', 'swap_own_cost', 'swap_own_open', 'swap_out_cost',
            'swap_out_own_cost', 'swap_out_nc', 'swap_out_own_nc', 'swap_out_wait', 'swap_out_own_wait', 'swap_only'], 'profit_day' => ['swaps']] as $t => $cols) {
            $have = array_map('strval', $db->column('SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ?', [$t]));
            $drop = array_values(array_intersect($cols, $have));
            if ($drop !== []) {
                $db->pdo()->exec("ALTER TABLE {$t} " . implode(', ', array_map(static fn (string $c): string => "DROP COLUMN {$c}", $drop)) . ', ALGORITHM = COPY');
            }
        }
        $db->pdo()->exec("DELETE FROM config_change WHERE subject_type = 'setting' AND subject_key IN ('profit.swap_rule', 'stock.cancel_reason_rule')");
        $db->pdo()->exec("DELETE FROM app_setting WHERE setting_key IN ('profit.swap_rule', 'stock.cancel_reason_rule')");
    }

    public function testTheSwapReleasesTwoFilesAndTheyRunAgainCleanlyFromAnyStop(): void
    {
        $files = array_map('basename', glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: []);
        sort($files, SORT_STRING);
        $at = array_search('0092_swap_links.sql', $files, true);
        self::assertIsInt($at);
        // (CW-1230's 0094 and 0095 come after them: the next release, docs/decisions.md MC19)
        self::assertSame(['0091_reservation_revision.sql', '0092_swap_links.sql', '0093_cancel_reason.sql'], array_slice($files, $at - 1, 3),
            'on top of the live release\'s 0091');
        foreach (['0092_swap_links.sql', '0093_cancel_reason.sql'] as $f) {
            self::assertDoesNotMatchRegularExpression('/\bDELETE\s+FROM\b|\bUPDATE\s+\w+\s+SET\b|\bDROP\s+(TABLE|COLUMN|INDEX)\b/i',
                (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . $f), "{$f}: nothing is changed or dropped");
        }
        /** @var Db $db */
        [$db, $this->dir] = MigrationFixture::upTo('m92', '0091_reservation_revision.sql');
        $db->exec("INSERT INTO channel (code, name, mode) VALUES ('vapeandgo', 'Vape and Go', 'live')");
        $ch = (int) $db->value('SELECT id FROM channel');
        $db->exec("INSERT INTO sale_order (channel_id, order_ref, vat_bp, snapshot_version, paid_at, day, units, sale_ex, first_at, updated_at) VALUES "
            . "({$ch}, '9300001', 2000, 1, '2026-11-28 10:00:00', '2026-11-28', 1, 833, NOW(6), NOW(6))");
        $db->exec("INSERT INTO sale_line (channel_id, line_id, order_ref, variant_id, qty, units, price_inc, sale_inc, sale_ex, updated_at) VALUES "
            . "({$ch}, '9400001', '9300001', '9200001', 1, 1, 1000, 1000, 833, NOW(6))");
        $db->exec("INSERT INTO profit_day (channel_id, day, orders, units, sale_ex) VALUES ({$ch}, '2026-11-28', 1, 1, 833)");
        $before = self::state($db);
        self::assertSame(['0092_swap_links.sql', '0093_cancel_reason.sql'], MigrationFixture::migrateRest($db, $this->dir, '0093_cancel_reason.sql'));
        $after = self::state($db);
        self::assertSame(['sale_swap'], array_values(array_diff($after['tables'], $before['tables'])));
        self::assertSame(['profit_day.swaps:int:NO:0', 'sale_line.swap_kept:tinyint(1):NO:0', 'sale_order.swap_cost:bigint:NO:0', 'sale_order.swap_kept:int:NO:0',
            'sale_order.swap_only:tinyint(1):NO:0', 'sale_order.swap_open:int:NO:0', 'sale_order.swap_out_cost:bigint:NO:0', 'sale_order.swap_out_nc:int:NO:0',
            'sale_order.swap_out_own_cost:bigint:NO:0', 'sale_order.swap_out_own_nc:int:NO:0', 'sale_order.swap_out_own_wait:int:NO:0', 'sale_order.swap_out_wait:int:NO:0',
            'sale_order.swap_own_cost:bigint:NO:0', 'sale_order.swap_own_open:int:NO:0', 'sale_order.swaps:int:NO:0'],
            array_values(array_filter(array_diff($after['cols'], $before['cols']), static fn (string $c): bool => !str_starts_with($c, 'sale_swap.'))));
        self::assertSame([['setting_key' => 'profit.swap_rule', 'v' => '"on"', 'provisional' => 1, 'decision' => 'SW24'],
            ['setting_key' => 'stock.cancel_reason_rule', 'v' => '"on"', 'provisional' => 1, 'decision' => 'SW13']], $after['settings']);
        self::assertSame([['subject_key' => 'profit.swap_rule', 'version' => 1, 'action' => 'baseline'], ['subject_key' => 'stock.cancel_reason_rule', 'version' => 1,
            'action' => 'baseline']], $after['baselines']);
        $strip = static fn (array $rows, array $cols): array => array_map(static fn (array $r): array => array_diff_key($r, array_flip($cols)), $rows);
        self::assertSame($before['orders'], $strip($after['orders'], ['swap_kept', 'swaps', 'swap_cost', 'swap_open', 'swap_own_cost', 'swap_own_open', 'swap_out_cost',
            'swap_out_own_cost', 'swap_out_nc', 'swap_out_own_nc', 'swap_out_wait', 'swap_out_own_wait', 'swap_only']), 'no order changed');
        self::assertSame($before['lines'], $strip($after['lines'], ['swap_kept']), 'no line changed');
        self::assertSame($before['days'], $strip($after['days'], ['swaps']), 'no day changed');
        self::assertSame([0, 0, 0, 0, 0, 0, 0], array_map('intval', [$after['orders'][0]['swap_kept'], $after['orders'][0]['swaps'], $after['orders'][0]['swap_cost'],
            $after['orders'][0]['swap_open'], $after['orders'][0]['swap_only'], $after['lines'][0]['swap_kept'], $after['days'][0]['swaps']]), 'every existing row reads 0');

        // Run twice = once; stopped after each statement in turn, then run again from the start: the same end state.
        $statements = [];
        foreach (['0092_swap_links.sql', '0093_cancel_reason.sql'] as $f) {
            $statements = [...$statements, ...SqlSplitter::split((string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . $f))];
        }
        foreach ($statements as $st) {
            $db->pdo()->exec($st);
        }
        self::assertSame($after, self::state($db), 'every statement again changes nothing');
        for ($stop = 0; $stop < count($statements); $stop++) {
            self::undo($db);
            for ($i = 0; $i <= $stop; $i++) {
                $db->pdo()->exec($statements[$i]);
            }
            foreach ($statements as $st) {
                $db->pdo()->exec($st);
            }
            self::assertSame($after, self::state($db), "stopped after statement {$stop}: the same end");
        }
    }
}
