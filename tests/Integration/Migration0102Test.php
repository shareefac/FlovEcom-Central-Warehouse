<?php

declare(strict_types=1);

namespace CW\Tests\Integration;

use CW\Admin\ConfigInvariants;
use CW\Db;
use CW\Schema\SqlSplitter;
use CW\Settings;
use CW\Tests\Support\IntegrationTestCase;
use CW\Tests\Support\MigrationFixture;

/**
 * 0102 (CW-1211, docs/decisions.md PG22; the owner, CW chat 11 Dec 2026: "So Reorder should read CW's own records for all 5 every night, with no
 * file to load and no waiting on any shop"): the release switches Reorder to CW's own record for the five stores. reorder.own_sales_stores
 * (0037's empty default) names them, marked agreed, with its version 2 in config_change (the reason quotes him) and one audit row, as
 * bin/settings.php writes them, so the nightly configuration check finds nothing; only from the exact starting state (empty, only its
 * baseline); nothing else changes (no table, column or key; no other row); a second run adds nothing, and so does a run stopped after any
 * statement and started again; a value a person set first is left as it is.
 */
final class Migration0102Test extends IntegrationTestCase
{
    private const FILE = '0102_reorder_own_sales.sql';
    private const KEY = 'reorder.own_sales_stores';
    private const STORES = 'vapeandgo,electrofag,vapebig,hayativapes,eluxsalt';

    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            MigrationFixture::drop('m102', $this->dir);
        }
    }

    /** @return array<string, mixed> */
    private static function state(Db $db): array
    {
        return [
            'cols' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', column_name, ':', column_type, ':', is_nullable) FROM information_schema.columns "
                . 'WHERE table_schema = DATABASE() ORDER BY 1')),
            'tables' => array_map('strval', $db->column('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY 1')),
            'keys' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', index_name, ':', column_name, ':', seq_in_index) FROM information_schema.statistics "
                . 'WHERE table_schema = DATABASE() ORDER BY 1')),
            'other_settings' => $db->all('SELECT setting_key, CAST(value_json AS CHAR) AS v, provisional FROM app_setting WHERE setting_key <> ? ORDER BY setting_key', [self::KEY]),
            'setting' => $db->all('SELECT CAST(value_json AS CHAR) AS v, provisional, updated_actor FROM app_setting WHERE setting_key = ?', [self::KEY]),
            'history' => $db->all("SELECT version, action, CAST(state AS CHAR) AS state, CAST(before_state AS CHAR) AS before_state, reason, actor, staff_user_id "
                . "FROM config_change WHERE subject_type = 'setting' AND subject_key = ? ORDER BY version", [self::KEY]),
            'other_history' => (int) $db->value("SELECT COUNT(*) FROM config_change WHERE NOT (subject_type = 'setting' AND subject_key = ?)", [self::KEY]),
            'audit' => $db->all("SELECT actor, staff_user_id, action, entity_type, entity_id, CAST(detail AS CHAR) AS detail FROM audit_log WHERE action = 'setting.change' ORDER BY id"),
            'other_audit' => (int) $db->value("SELECT COUNT(*) FROM audit_log WHERE action <> 'setting.change'"),
        ];
    }

    /** @return array{0: Db, 1: list<string>, 2: string} the scratch schema at the file before 0102, the files, 0102's SQL */
    private function before(): array
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . self::FILE);
        $files = array_map('basename', glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: []);
        sort($files, SORT_STRING);
        $at = array_search(self::FILE, $files, true);
        self::assertIsInt($at);
        /** @var Db $db */
        [$db, $this->dir] = MigrationFixture::upTo('m102', $files[$at - 1]);
        return [$db, $files, $sql];
    }

    public function testTheFiveStoresAreNamedWithTheirVersionAndItRunsAgainCleanly(): void
    {
        [$db, , $sql] = $this->before();
        self::assertDoesNotMatchRegularExpression('/\bDELETE\s+FROM\b|\bDROP\s+(TABLE|COLUMN|INDEX)\b|\bALTER\s+TABLE\b|\bCREATE\s+TABLE\b|\bTRUNCATE\b/i', $sql,
            'nothing is deleted, altered, dropped or made: one setting, its version, its audit row');
        self::assertStringContainsString('HOW IT IS APPLIED', $sql);
        self::assertStringContainsString('WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND', $sql);
        self::assertSame(1, preg_match((string) Settings::RULES[self::KEY]['pattern'], self::STORES), 'the value passes the setting\'s own rule');
        $before = self::state($db);
        self::assertSame([['v' => '""', 'provisional' => 1, 'updated_actor' => 'system:migrate']], $before['setting'], 'empty before (0037: the import only)');
        self::assertSame([1], array_map('intval', array_column($before['history'], 'version')), 'only its baseline');
        self::assertSame([self::FILE], MigrationFixture::migrateRest($db, $this->dir, self::FILE));
        $after = self::state($db);
        self::assertSame([['v' => '"' . self::STORES . '"', 'provisional' => 0, 'updated_actor' => 'system:migrate']], $after['setting'],
            'the five stores, agreed (the owner\'s words)');
        self::assertCount(2, $after['history']);
        $v2 = $after['history'][1];
        self::assertSame([2, 'change', 'system:migrate', null], [(int) $v2['version'], $v2['action'], $v2['actor'], $v2['staff_user_id']]);
        self::assertSame(['provisional' => 0, 'value' => '"' . self::STORES . '"'], self::sorted(json_decode((string) $v2['state'], true)));
        self::assertSame(['provisional' => 1, 'value' => '""'], self::sorted(json_decode((string) $v2['before_state'], true)));
        self::assertStringStartsWith('CW-1211', (string) $v2['reason']);
        self::assertStringContainsString('So Reorder should read CW\'s own records for all 5 every night', (string) $v2['reason'], 'the reason quotes the owner');
        self::assertCount(1, $after['audit']);
        $a = $after['audit'][0];
        self::assertSame(['system:migrate', null, 'app_setting', self::KEY], [$a['actor'], $a['staff_user_id'], $a['entity_type'], $a['entity_id']]);
        $detail = json_decode((string) $a['detail'], true);
        self::assertSame([self::KEY, '', self::STORES, 2, true, self::FILE], [$detail['key'], $detail['before'], $detail['after'], $detail['version'], $detail['confirmed'],
            $detail['migration']], 'as bin/settings.php writes a change that is also agreed');
        self::assertSame($v2['reason'], $detail['reason']);
        foreach (['cols', 'tables', 'keys', 'other_settings', 'other_history', 'other_audit'] as $k) {
            self::assertSame($before[$k], $after[$k], "{$k}: nothing else changes");
        }
        // The nightly check of the configuration (K1-K4) finds nothing about it: the row equals its latest version.
        self::assertSame([], array_values(array_filter(ConfigInvariants::check($db), static fn (string $v): bool => str_contains($v, self::KEY))));
        // The code reads the five stores.
        self::assertSame(explode(',', self::STORES), \CW\Reorder\ReorderSettings::engine(new Settings($db))['own_stores']);

        // Again, and from a stop after each statement: the same end state (one version 2, one audit row).
        $statements = SqlSplitter::split($sql);
        self::assertCount(3, $statements);
        foreach ($statements as $st) {
            $db->pdo()->exec($st);
        }
        self::assertSame($after, self::state($db), 'a second run adds nothing');
        for ($stop = 1; $stop < count($statements); $stop++) {
            self::reset($db);
            for ($i = 0; $i < $stop; $i++) {
                $db->pdo()->exec($statements[$i]);
            }
            foreach ($statements as $st) {
                $db->pdo()->exec($st);
            }
            self::assertSame($after, self::state($db), "stopped after statement {$stop}, run again: the same");
        }
    }

    /** Not the exact starting state (a person named stores first, or changed it and back): the migration changes nothing; the kit's gate reads it. */
    public function testAValueAPersonSetFirstIsLeftAsItIs(): void
    {
        [$db, $files, $sql] = $this->before();
        $statements = SqlSplitter::split($sql);
        // A person named Vape and Go (version 2 by a person).
        $db->pdo()->exec("UPDATE app_setting SET value_json = CAST('\"vapeandgo\"' AS JSON), updated_actor = 'staff:1' WHERE setting_key = '" . self::KEY . "'");
        $db->pdo()->exec("INSERT INTO config_change (subject_type, subject_key, version, action, state, before_state, reason, actor) VALUES ('setting', '" . self::KEY . "', 2, "
            . "'change', JSON_OBJECT('value', '\"vapeandgo\"', 'provisional', 1), JSON_OBJECT('value', '\"\"', 'provisional', 1), 'switch day', 'staff:1')");
        $set = self::state($db);
        foreach ($statements as $st) {
            $db->pdo()->exec($st);
        }
        self::assertSame($set, self::state($db), 'a value a person set is kept');
        // Changed and set back to empty by a person (versions 2 and 3): not the starting state either.
        $db->pdo()->exec("UPDATE app_setting SET value_json = CAST('\"\"' AS JSON) WHERE setting_key = '" . self::KEY . "'");
        $db->pdo()->exec("INSERT INTO config_change (subject_type, subject_key, version, action, state, before_state, reason, actor) VALUES ('setting', '" . self::KEY . "', 3, "
            . "'change', JSON_OBJECT('value', '\"\"', 'provisional', 1), JSON_OBJECT('value', '\"vapeandgo\"', 'provisional', 1), 'back to the import', 'staff:1')");
        $back = self::state($db);
        foreach ($statements as $st) {
            $db->pdo()->exec($st);
        }
        self::assertSame($back, self::state($db), 'emptied again by a person: kept empty');
        self::assertNotEmpty($files);
    }

    /** Back to 0102's starting state on the scratch schema (the setting empty with its baseline only, no audit row). */
    private static function reset(Db $db): void
    {
        $db->pdo()->exec("DELETE FROM config_change WHERE subject_type = 'setting' AND subject_key = '" . self::KEY . "' AND version > 1");
        $db->pdo()->exec("UPDATE app_setting SET value_json = CAST('\"\"' AS JSON), provisional = 1 WHERE setting_key = '" . self::KEY . "'");
        $db->pdo()->exec("DELETE FROM audit_log WHERE action = 'setting.change'");
    }

    /** @param mixed $a @return array<string, mixed> */
    private static function sorted(mixed $a): array
    {
        self::assertIsArray($a);
        ksort($a);
        return $a;
    }
}
