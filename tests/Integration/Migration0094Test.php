<?php

declare(strict_types=1);

namespace CW\Tests\Integration;

use CW\Db;
use CW\Schema\SqlSplitter;
use CW\Tests\Support\IntegrationTestCase;
use CW\Tests\Support\MigrationFixture;

/**
 * 0094 and 0095 (CW-1230, the two WooCommerce shops' money; docs/decisions.md MC1, MC10, MC12, MC19), applied to a scratch schema at 0093 (the
 * live release 059e5310's last) that holds an order of a shop and a Royal Mail allocation on its parcel: 0094 adds sale_order.pay_fee,
 * pay_fee_est (0) and pay_fee_rate_e4 (NULL) and the five settings ("" each: off) with their baselines; 0095 lets an order allocation name no
 * parcel and changes nothing else of the check; no existing row changes; run twice = once; stopped after each statement, then run again, the
 * same end state.
 */
final class Migration0094Test extends IntegrationTestCase
{
    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            MigrationFixture::drop('m94', $this->dir);
        }
    }

    /** @return array<string, mixed> */
    private static function state(Db $db): array
    {
        return [
            'cols' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', column_name, ':', column_type, ':', is_nullable, ':', COALESCE(column_default, 'NULL')) "
                . 'FROM information_schema.columns WHERE table_schema = DATABASE() ORDER BY 1')),
            'checks' => array_map('strval', $db->column("SELECT CONCAT(c.constraint_name, ':', REPLACE(c.check_clause, ' ', '')) FROM information_schema.check_constraints c "
                . "JOIN information_schema.table_constraints t ON t.constraint_schema = c.constraint_schema AND t.constraint_name = c.constraint_name "
                . "WHERE c.constraint_schema = DATABASE() AND t.table_name = 'carrier_allocation' ORDER BY 1")),
            'settings' => $db->all("SELECT setting_key, CAST(value_json AS CHAR) AS v, value_type, provisional, decision FROM app_setting WHERE decision LIKE 'MC%' ORDER BY setting_key"),
            'baselines' => $db->all("SELECT subject_key, version, action FROM config_change WHERE subject_type = 'setting' AND subject_key IN (SELECT setting_key FROM app_setting "
                . "WHERE decision LIKE 'MC%') ORDER BY subject_key"),
            'orders' => $db->all('SELECT * FROM sale_order ORDER BY channel_id, order_ref'),
            'allocations' => $db->all('SELECT * FROM carrier_allocation ORDER BY id'),
            'other_settings' => (int) $db->value("SELECT COUNT(*) FROM app_setting WHERE decision NOT LIKE 'MC%'"),
        ];
    }

    public function testTheFeeColumnsTheSettingsAndTheWiderAllocationCheckAndTheyRunAgainCleanlyFromAnyStop(): void
    {
        $files = array_map('basename', glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: []);
        sort($files, SORT_STRING);
        $at = array_search('0094_money_channels.sql', $files, true);
        self::assertIsInt($at);
        // (CW-1177's 0096, the PayPal choice, follows them: the next release; the newest-migration check is Migration0096Test's)
        self::assertSame(['0093_cancel_reason.sql', '0094_money_channels.sql', '0095_order_allocation_by_reference.sql'], array_slice($files, $at - 1, 3),
            'on top of the live release\'s 0093, CW-1230\'s two');
        foreach (['0094_money_channels.sql', '0095_order_allocation_by_reference.sql'] as $f) {
            self::assertDoesNotMatchRegularExpression('/\bDELETE\s+FROM\b|\bUPDATE\s+\w+\s+SET\b|\bDROP\s+(TABLE|COLUMN|INDEX)\b/i',
                (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . $f), "{$f}: no row changed or deleted, no table, column or index dropped");
        }
        /** @var Db $db */
        [$db, $this->dir] = MigrationFixture::upTo('m94', '0093_cancel_reason.sql');
        $db->exec("INSERT INTO channel (code, name, mode) VALUES ('vapeandgo', 'Vape and Go', 'live')");
        $ch = (int) $db->value('SELECT id FROM channel');
        $db->exec("INSERT INTO sale_order (channel_id, order_ref, vat_bp, snapshot_version, paid_at, day, units, sale_ex, first_at, updated_at) VALUES "
            . "({$ch}, '9300001', 2000, 1, '2026-11-28 10:00:00', '2026-11-28', 1, 833, NOW(6), NOW(6))");
        $before = self::state($db);
        // (through 0095: CW-1177's 0096 follows; its own test is Migration0096Test)
        self::assertSame(['0094_money_channels.sql', '0095_order_allocation_by_reference.sql'], MigrationFixture::migrateRest($db, $this->dir,
            '0095_order_allocation_by_reference.sql'));
        $after = self::state($db);
        self::assertSame(['sale_order.pay_fee:bigint:NO:0', 'sale_order.pay_fee_est:bigint:NO:0', 'sale_order.pay_fee_rate_e4:int:YES:NULL',
            'sale_order.pay_fee_unknown:tinyint(1):NO:0'],
            array_values(array_diff($after['cols'], $before['cols'])));
        self::assertSame([], array_values(array_diff($before['cols'], $after['cols'])), 'no column changed or gone');
        self::assertSame(['profit.card_rate_eluxsalt', 'profit.money_from_eluxsalt', 'profit.money_from_hayativapes', 'profit.real_from_eluxsalt', 'profit.real_from_hayativapes'],
            array_column($after['settings'], 'setting_key'));
        self::assertSame(['""'], array_values(array_unique(array_column($after['settings'], 'v'))), 'each off');
        self::assertSame(5, count($after['baselines']));
        self::assertSame($before['other_settings'], $after['other_settings'], 'no other setting');
        $strip = static fn (array $rows): array => array_map(static fn (array $r): array => array_diff_key($r, array_flip(['pay_fee', 'pay_fee_est', 'pay_fee_rate_e4', 'pay_fee_unknown'])), $rows);
        self::assertSame($before['orders'], $strip($after['orders']), 'no order changed');
        self::assertSame(['0', '0', null], [(string) $after['orders'][0]['pay_fee'], (string) $after['orders'][0]['pay_fee_est'], $after['orders'][0]['pay_fee_rate_e4']]);
        // the check: only the order line lost its "parcel_ref IS NOT NULL"
        self::assertCount(1, array_filter($before['checks'], static fn (string $c): bool => str_starts_with($c, 'ck_carrier_allocation_dest:')));
        self::assertSame([], array_values(array_filter($after['checks'], static fn (string $c): bool => str_starts_with($c, 'ck_carrier_allocation_dest:'))));
        $new = array_values(array_filter($after['checks'], static fn (string $c): bool => str_starts_with($c, 'ck_carrier_allocation_dest_ref:')));
        self::assertCount(1, $new);
        $old = array_values(array_filter($before['checks'], static fn (string $c): bool => str_starts_with($c, 'ck_carrier_allocation_dest:')))[0];
        // (MySQL's own text of a clause: lower case, no spaces here) the order line named its parcel; now no line asks for one, every other part the same
        self::assertSame([1, 0], [substr_count(strtolower($old), '`parcel_ref`isnotnull'), substr_count(strtolower($new[0]), '`parcel_ref`isnotnull')]);
        self::assertSame(substr_count(strtolower($old), '`parcel_ref`isnull'), substr_count(strtolower($new[0]), '`parcel_ref`isnull'));
        self::assertSame(substr_count(strtolower($old), 'isnotnull') - 1, substr_count(strtolower($new[0]), 'isnotnull'));

        // Run twice = once; stopped after each statement in turn, then run again from the start: the same end state.
        $statements = [];
        foreach (['0094_money_channels.sql', '0095_order_allocation_by_reference.sql'] as $f) {
            $statements = [...$statements, ...SqlSplitter::split((string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . $f))];
        }
        foreach ($statements as $st) {
            $db->pdo()->exec($st);
        }
        self::assertSame($after, self::state($db), 'every statement again changes nothing');
    }
}
