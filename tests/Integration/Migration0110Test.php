<?php

declare(strict_types=1);

namespace CW\Tests\Integration;

use CW\Admin\ConfigInvariants;
use CW\Db;
use CW\Reorder\ReorderSettings;
use CW\Schema\Grants;
use CW\Schema\SqlSplitter;
use CW\Settings;
use CW\Tests\Support\IntegrationTestCase;
use CW\Tests\Support\MigrationFixture;

/**
 * 0110 (CW-1303, docs/decisions.md RF1-RF5) on a schema that already holds reorder lines: two columns at the end of reorder_line (INSTANT, each only
 * while it is missing), the table reorder_later, the setting reorder.round_to with its baseline. A run stopped after any statement runs again cleanly,
 * a second run changes nothing, and a setting a person made or changed is left as it is and never claimed.
 */
final class Migration0110Test extends IntegrationTestCase
{
    private const FILE = '0110_reorder_five.sql';
    private const KEY = 'reorder.round_to';

    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            MigrationFixture::drop('m110', $this->dir);
            $this->dir = null;
        }
        parent::tearDown();
    }

    /** @return array{0: Db, 1: list<string>} the schema at 0109 with two stored lines, and 0110's statements */
    private function before(): array
    {
        /** @var Db $db */
        [$db, $this->dir] = MigrationFixture::upTo('m110', '0109_reorder_draft_no_price.sql');
        foreach (['one', 'two'] as $k => $name) {
            $id = $db->insert('INSERT INTO sku (name) VALUES (?)', ["Reorder {$name}"]);
            $db->exec('INSERT INTO reorder_line (sku_id, listed, need, urgent, below_safety, never_suggested, no_demand, cover_now_e1, value_e4, safety_stock, available, '
                . "line_hash, read_at, changed_at, d_e6) VALUES (?, 1, 1, 0, 0, 0, 0, 10, 100, 0, ?, ?, '2026-12-23 10:00:00', '2026-12-23 10:00:00', 5000000)", [$id, $k, sha1($name)]);
        }
        return [$db, SqlSplitter::split((string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . self::FILE))];
    }

    /** @return array<string, mixed> */
    private static function state(Db $db): array
    {
        return [
            'columns' => $db->column("SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME, ':', COLUMN_TYPE, ':', IS_NULLABLE, ':', ORDINAL_POSITION) FROM information_schema.COLUMNS "
                . 'WHERE TABLE_SCHEMA = DATABASE() ORDER BY 1'),
            'indexes' => $db->column("SELECT CONCAT(TABLE_NAME, '.', INDEX_NAME, ':', SEQ_IN_INDEX, ':', COALESCE(COLUMN_NAME, EXPRESSION)) FROM information_schema.STATISTICS "
                . 'WHERE TABLE_SCHEMA = DATABASE() ORDER BY 1'),
            'lines' => $db->all('SELECT * FROM reorder_line ORDER BY sku_id'),
            'settings' => $db->all('SELECT setting_key, value_type, CAST(value_json AS CHAR) AS v, provisional, decision, updated_actor FROM app_setting ORDER BY setting_key'),
            'history' => $db->all('SELECT subject_type, subject_key, version, action, CAST(state AS CHAR) AS state, actor FROM config_change ORDER BY id'),
        ];
    }

    public function testTheColumnsTheTableAndTheSettingAndItRunsAgainCleanly(): void
    {
        [$db, $statements] = $this->before();
        $sql = (string) preg_replace('/^--.*$/m', '', (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . self::FILE));
        self::assertDoesNotMatchRegularExpression('/\bDELETE\s+FROM\b|\bDROP\b(?!\s+PREPARE)|\bTRUNCATE\b|\bINDEX\b|\bUPDATE\b/i', $sql, 'nothing dropped, no index touched, no row filled in');
        self::assertSame(2, substr_count($sql, 'ALGORITHM = INSTANT'));
        $before = self::state($db);
        self::assertSame([self::FILE], MigrationFixture::migrateRest($db, (string) $this->dir, self::FILE));
        $after = self::state($db);
        $cols = $db->all("SELECT COLUMN_NAME AS c, COLUMN_TYPE AS t, IS_NULLABLE AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reorder_line' "
            . 'ORDER BY ORDINAL_POSITION');
        self::assertSame([['c' => 'round_to', 't' => 'smallint unsigned', 'n' => 'YES'], ['c' => 'last_supplier_id', 't' => 'int unsigned', 'n' => 'YES']], array_slice($cols, -2), 'at the end');
        self::assertSame([null, null, null, null], array_merge(...array_map(static fn (array $l): array => [$l['round_to'], $l['last_supplier_id']], $after['lines'])), 'nothing filled in');
        self::assertSame($before['lines'], array_map(static fn (array $l): array => array_diff_key($l, ['round_to' => 1, 'last_supplier_id' => 1]), $after['lines']), 'the rows as they were');
        $isNew = static fn (string $c): bool => !str_starts_with($c, 'reorder_later.');
        self::assertSame($before['indexes'], array_values(array_filter($after['indexes'], $isNew)), 'every index as it was');
        self::assertSame(['days', 'hidden_actor', 'hidden_at', 'hidden_by', 'seen_at', 'sku_id', 'supplier_id', 'until_on'], array_map('strval', $db->column(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reorder_later' ORDER BY COLUMN_NAME")));
        // The setting: 5, agreed, version 1; the nightly configuration check finds nothing; nothing else of the settings changed.
        $new = array_values(array_filter($after['settings'], static fn (array $s): bool => $s['setting_key'] === self::KEY));
        self::assertEquals([['setting_key' => self::KEY, 'value_type' => 'int', 'v' => '5', 'provisional' => 0, 'decision' => 'RF2', 'updated_actor' => 'system:migrate']], $new);
        self::assertSame($before['settings'], array_values(array_filter($after['settings'], static fn (array $s): bool => $s['setting_key'] !== self::KEY)));
        self::assertCount(count($before['history']) + 1, $after['history']);
        self::assertSame([self::KEY, 1, 'baseline', 'system:migrate'], [end($after['history'])['subject_key'], (int) end($after['history'])['version'], end($after['history'])['action'],
            end($after['history'])['actor']]);
        self::assertSame([], array_values(array_filter(ConfigInvariants::check($db), static fn (string $v): bool => str_contains($v, self::KEY))));
        self::assertSame(5, ReorderSettings::params(new Settings($db))['round_to']);
        // Every statement again: nothing.
        foreach ($statements as $st) {
            $db->pdo()->exec($st);
        }
        self::assertSame($after, self::state($db), 'a second run changes nothing');
        // The table holds one row for a product and a supplier; only 3, 7 or 14 days.
        self::assertSame(['Select', 'Insert', 'Update'], Grants::desired('reorder_later'), 'never deleted by the app');
        self::assertContains('reorder_later', Grants::NO_DELETE);
    }

    /** A run stopped after any statement (the connection's end) and run again ends as one whole run does. */
    public function testARunStoppedAnywhereRunsAgainCleanly(): void
    {
        [$db, $statements] = $this->before();
        foreach ($statements as $st) {
            $db->pdo()->exec($st);
        }
        $whole = self::state($db);
        MigrationFixture::drop('m110', (string) $this->dir);
        for ($stop = 1; $stop < count($statements); $stop++) {
            if (!preg_match('/^\s*(EXECUTE|CREATE|INSERT)/i', $statements[$stop - 1])) {
                continue; // a stop after SET, PREPARE or DEALLOCATE left nothing behind that the stop before did not
            }
            [$db] = $this->before();
            foreach (array_slice($statements, 0, $stop) as $st) {
                $db->pdo()->exec($st);
            }
            self::assertNull($db->value('SELECT version FROM schema_migrations WHERE version = ?', [self::FILE]), 'stopped, not recorded');
            self::assertSame([self::FILE], MigrationFixture::migrateRest($db, (string) $this->dir, self::FILE), "stopped after statement {$stop}");
            self::assertSame($whole, self::state($db), "stopped after statement {$stop}");
            MigrationFixture::drop('m110', (string) $this->dir);
        }
        $this->dir = null;
    }

    /** A setting somebody made already (its own value and history): left as it is, no version written over it. */
    public function testASettingAPersonMadeIsNotClaimed(): void
    {
        [$db] = $this->before();
        $db->exec("INSERT INTO app_setting (setting_key, value_type, value_json, provisional, decision, description, updated_actor) VALUES (?, 'int', '10', 0, 'x', 'by hand', 'staff:9')", [self::KEY]);
        $db->exec("INSERT INTO config_change (subject_type, subject_key, version, action, state, actor) VALUES ('setting', ?, 1, 'baseline', JSON_OBJECT('value', '10', 'provisional', 0), 'staff:9')",
            [self::KEY]);
        $was = self::state($db);
        self::assertSame([self::FILE], MigrationFixture::migrateRest($db, (string) $this->dir, self::FILE));
        $now = self::state($db);
        self::assertSame([$was['settings'], $was['history']], [$now['settings'], $now['history']]);
        self::assertSame(10, ReorderSettings::params(new Settings($db))['round_to']);
    }
}
