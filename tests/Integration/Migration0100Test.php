<?php

declare(strict_types=1);

namespace CW\Tests\Integration;

use CW\Db;
use CW\Schema\Grants;
use CW\Schema\SqlSplitter;
use CW\Tests\Support\IntegrationTestCase;
use CW\Tests\Support\MigrationFixture;

/**
 * 0100 (CW-1247, docs/decisions.md MC39): carrier_label_placed, one table on top of CW-1237's 0099 (the live release e0dbffe8's last); nothing
 * else changes (no other table, column, key or row); a second run does nothing; at most one live placement a label; a placement is ended, never
 * removed (the app login: SELECT, INSERT and UPDATE of ended_at / ended_actor only).
 */
final class Migration0100Test extends IntegrationTestCase
{
    private const FILE = '0100_carrier_label_placed.sql';

    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            MigrationFixture::drop('m100', $this->dir);
        }
    }

    /** @return array<string, mixed> */
    private static function state(Db $db): array
    {
        return [
            'cols' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', column_name, ':', column_type, ':', is_nullable) FROM information_schema.columns "
                . "WHERE table_schema = DATABASE() AND table_name <> 'carrier_label_placed' ORDER BY 1")),
            'tables' => array_map('strval', $db->column("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name <> 'carrier_label_placed' "
                . 'ORDER BY 1')),
            'keys' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', index_name, ':', column_name, ':', seq_in_index) FROM information_schema.statistics "
                . "WHERE table_schema = DATABASE() AND table_name <> 'carrier_label_placed' ORDER BY 1")),
            'settings' => $db->all('SELECT setting_key, CAST(value_json AS CHAR) AS v FROM app_setting ORDER BY setting_key'),
            'history' => (int) $db->value('SELECT COUNT(*) FROM config_change'),
            'placed' => array_map('strval', $db->column("SELECT CONCAT(column_name, ':', column_type, ':', is_nullable) FROM information_schema.columns "
                . "WHERE table_schema = DATABASE() AND table_name = 'carrier_label_placed' ORDER BY ordinal_position")),
        ];
    }

    public function testOneTableOnTopOf0099AndItRunsAgainCleanly(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . self::FILE);
        self::assertDoesNotMatchRegularExpression('/\bDELETE\s+FROM\b|\bUPDATE\s+\w+\s+SET\b|\bDROP\s+(TABLE|COLUMN|INDEX)\b|\bALTER\s+TABLE\b|\bINSERT\s+INTO\b/i', $sql,
            'nothing is changed, altered, dropped or added: one table');
        self::assertStringContainsString('HOW IT IS APPLIED', $sql);
        self::assertStringContainsString('WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND', $sql);
        $files = array_map('basename', glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: []);
        sort($files, SORT_STRING);
        $at = array_search(self::FILE, $files, true);
        self::assertIsInt($at);
        self::assertSame('0101_handover_takeback.sql', $files[$at + 1] ?? null, 'followed by CW-1259\'s 0101');
        self::assertSame('0099_receiving_price_gap.sql', $files[$at - 1], 'on top of CW-1237\'s 0099 (the live e0dbffe8)');

        /** @var Db $db */
        [$db, $this->dir] = MigrationFixture::upTo('m100', $files[$at - 1]);
        $before = self::state($db);
        self::assertSame([], $before['placed'], 'not there before');
        self::assertSame([self::FILE], MigrationFixture::migrateRest($db, $this->dir, self::FILE));
        $after = self::state($db);
        self::assertSame(['id:bigint unsigned:NO', 'label_id:bigint unsigned:NO', 'channel_id:smallint unsigned:NO', 'order_ref:varchar(64):NO', 'ticket:varchar(16):NO',
            'placed_actor:varchar(64):NO', 'placed_at:datetime(6):NO', 'ended_actor:varchar(64):YES', 'ended_at:datetime(6):YES', 'live_label:bigint unsigned:YES'], $after['placed']);
        foreach (['cols', 'tables', 'keys', 'settings', 'history'] as $k) {
            self::assertSame($before[$k], $after[$k], "{$k}: nothing else changes");
        }
        $statements = SqlSplitter::split($sql);
        self::assertCount(1, $statements);
        $db->pdo()->exec($statements[0]);
        self::assertSame($after, self::state($db), 'a second run does nothing');

        // its rules: one live placement a label, a ticket's shape, an end with who and when (never before the placement)
        $party = (int) $db->insert("INSERT INTO delivery_party (code, name) VALUES ('m100party', 'M100 party')");
        $acct = (int) $db->insert("INSERT INTO carrier_account (carrier, account_no, name, bill_format, label_source, main_party_id, state) VALUES ('royal_mail', "
            . "'M100TEST', 'x', 'rm_oba_page', 'click_and_drop', ?, 'active')", [$party]);
        $ch = (int) $db->insert("INSERT INTO channel (code, name) VALUES ('m100shop', 'M100 shop')");
        $db->exec("INSERT INTO carrier_label (account_id, tracking_no, source, first_at, updated_at) VALUES (?, 'JV000000001GB', 'report', NOW(6), NOW(6))", [$acct]);
        $label = (int) $db->value("SELECT id FROM carrier_label WHERE tracking_no = 'JV000000001GB' AND account_id = ?", [$acct]);
        $place = static fn (string $ticket = 'CW-1247'): int => $db->exec("INSERT INTO carrier_label_placed (label_id, channel_id, order_ref, ticket, placed_actor, placed_at) "
            . "VALUES (?, ?, '80446', ?, 'system:t', '2026-12-11 12:00:00')", [$label, $ch, $ticket]);
        $place();
        self::assertSame(1062, self::code(static fn () => $place()), 'a second live placement of the label');
        $db->exec("UPDATE carrier_label_placed SET ended_at = '2026-12-11 12:05:00', ended_actor = 'system:t'");
        $place();
        self::assertSame(2, (int) $db->value('SELECT COUNT(*) FROM carrier_label_placed'), 'ended, then placed again: both kept');
        self::assertSame(3819, self::code(static fn () => $place('cw1247')), 'a ticket of its shape only');
        self::assertSame(3819, self::code(static fn () => $db->exec("UPDATE carrier_label_placed SET ended_at = '2026-12-11 12:06:00' WHERE ended_at IS NULL")),
            'an end says who');
        self::assertSame(3819, self::code(static fn () => $db->exec("UPDATE carrier_label_placed SET ended_at = '2026-12-10 00:00:00', ended_actor = 'system:t' "
            . 'WHERE ended_at IS NULL')), 'never ended before it was placed');
        self::assertSame(1452, self::code(static fn () => $db->exec("INSERT INTO carrier_label_placed (label_id, channel_id, order_ref, ticket, placed_actor, placed_at) "
            . "VALUES (999999, ?, '1', 'CW-1247', 'system:t', NOW(6))", [$ch])), 'only a label CW holds');

        self::assertSame(['Select', 'Insert'], Grants::desired('carrier_label_placed'), 'never removed by the app login');
        self::assertSame(['ended_at' => ['Update'], 'ended_actor' => ['Update']], Grants::desiredColumns('carrier_label_placed'), 'only its end is written later');
    }

    private static function code(callable $fn): ?int
    {
        try {
            $fn();
        } catch (\PDOException $e) {
            return Db::driverCode($e);
        }
        return null;
    }
}
