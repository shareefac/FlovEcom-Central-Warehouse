<?php

declare(strict_types=1);

namespace CW\Tests\Integration;

use CW\Admin\ConfigInvariants;
use CW\Db;
use CW\Reorder\ReorderSettings;
use CW\Schema\SqlSplitter;
use CW\Settings;
use CW\Tests\Support\IntegrationTestCase;
use CW\Tests\Support\MigrationFixture;

/**
 * 0109 (CW-1301, docs/decisions.md SP4, SP6): `reorder.draft_skip_no_price` is switched off, agreed, with its version 2 and one audit row, as
 * bin/settings.php writes them, so the nightly configuration check finds nothing; ONE transaction, only from the exact 0037 baseline: a stop
 * anywhere inside leaves the start state; a value or a history a person touched is left as it is. Nothing else changes, nothing is deleted; a second
 * run adds nothing; back to true through the settings code is a version 3.
 */
final class Migration0109Test extends IntegrationTestCase
{
    private const FILE = '0109_reorder_draft_no_price.sql';
    private const KEY = 'reorder.draft_skip_no_price';

    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            MigrationFixture::drop('m109', $this->dir);
        }
    }

    /** @return array{0: Db, 1: list<string>} the scratch schema at the file before 0109, and 0109's statements */
    private function before(): array
    {
        $files = array_map('basename', glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: []);
        sort($files, SORT_STRING);
        $at = array_search(self::FILE, $files, true);
        self::assertIsInt($at);
        /** @var Db $db */
        [$db, $this->dir] = MigrationFixture::upTo('m109', $files[$at - 1]);
        return [$db, SqlSplitter::split((string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . self::FILE))];
    }

    /** @return array<string, mixed> */
    private static function state(Db $db): array
    {
        return [
            'setting' => $db->all('SELECT CAST(value_json AS CHAR) AS v, provisional, updated_actor FROM app_setting WHERE setting_key = ?', [self::KEY]),
            'history' => $db->all("SELECT version, action, CAST(state AS CHAR) AS state, CAST(before_state AS CHAR) AS before_state, reason, actor, staff_user_id FROM config_change "
                . "WHERE subject_type = 'setting' AND subject_key = ? ORDER BY version", [self::KEY]),
            'audit' => $db->all("SELECT actor, staff_user_id, entity_type, entity_id, CAST(detail AS CHAR) AS detail FROM audit_log WHERE action = 'setting.change' AND entity_id = ? ORDER BY id", [self::KEY]),
            'others' => [$db->all('SELECT setting_key, CAST(value_json AS CHAR) AS v, provisional, updated_actor FROM app_setting WHERE setting_key <> ? ORDER BY setting_key', [self::KEY]),
                (int) $db->value("SELECT COUNT(*) FROM config_change WHERE NOT (subject_type = 'setting' AND subject_key = ?)", [self::KEY]),
                (int) $db->value("SELECT COUNT(*) FROM audit_log WHERE action <> 'setting.change' OR entity_id <> ?", [self::KEY]),
                $db->column("SELECT CONCAT(table_name, '.', column_name, ':', column_type) FROM information_schema.columns WHERE table_schema = DATABASE() ORDER BY 1")],
        ];
    }

    /** Runs $statements on one connection; a "stop" after $stop of them is the connection's end: its open transaction rolls back. @param list<string> $statements */
    private static function runSql(Db $db, array $statements, ?int $stop = null): void
    {
        foreach ($stop === null ? $statements : array_slice($statements, 0, $stop) as $st) {
            $db->pdo()->exec($st);
        }
        if ($stop !== null) {
            $db->pdo()->exec('ROLLBACK');
        }
    }

    public function testTheSettingIsSwitchedOffWithItsVersionAndItRunsAgainCleanly(): void
    {
        [$db, $statements] = $this->before();
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . self::FILE);
        self::assertSame(1, preg_match('/^0109_/', self::FILE));
        self::assertDoesNotMatchRegularExpression('/\bDELETE\s+FROM\b|\bDROP\b|\bTRUNCATE\b|\bALTER\s+TABLE\b/i', (string) preg_replace('/^--.*$/m', '', $sql));
        self::assertStringContainsString('WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND', $sql);
        self::assertSame(['START TRANSACTION', 'COMMIT'], [trim($statements[0]), trim((string) end($statements))]);
        self::assertStringStartsWith('UPDATE app_setting', trim($statements[1]), 'the transaction opens with the setting row\'s update');
        $before = self::state($db);
        self::assertSame([['v' => 'true', 'provisional' => 1, 'updated_actor' => 'system:migrate']], $before['setting'], '0037: on');
        // Stopped after any statement: the start state; then run.
        for ($stop = 1; $stop < count($statements); $stop++) {
            self::runSql($db, $statements, $stop);
            self::assertSame($before, self::state($db), "stopped after statement {$stop}");
        }
        self::assertSame([self::FILE], MigrationFixture::migrateRest($db, (string) $this->dir, self::FILE));
        $after = self::state($db);
        self::assertSame([['v' => 'false', 'provisional' => 0, 'updated_actor' => 'system:migrate']], $after['setting']);
        self::assertSame([[1, 'baseline'], [2, 'change']], array_map(static fn (array $h): array => [(int) $h['version'], $h['action']], $after['history']));
        $v2 = $after['history'][1];
        self::assertEquals([['value' => 'false', 'provisional' => 0], ['value' => 'true', 'provisional' => 1]],
            [json_decode((string) $v2['state'], true), json_decode((string) $v2['before_state'], true)]);
        self::assertStringContainsString('"Yes, build it"', (string) $v2['reason']);
        self::assertCount(1, $after['audit']);
        $d = json_decode((string) $after['audit'][0]['detail'], true);
        self::assertSame([self::KEY, true, false, 2, true, self::FILE, $v2['reason']], [$d['key'], $d['before'], $d['after'], $d['version'], $d['confirmed'], $d['migration'], $d['reason']],
            'as bin/settings.php writes a change that is also agreed');
        self::assertSame($before['others'], $after['others'], 'nothing else changes');
        self::assertSame([], array_values(array_filter(ConfigInvariants::check($db), static fn (string $v): bool => str_contains($v, self::KEY))));
        self::assertFalse(ReorderSettings::engine(new Settings($db))['skip_no_price']);
        self::runSql($db, $statements);
        self::assertSame($after, self::state($db), 'a second run adds nothing');
    }

    public function testAValueOrAHistoryAPersonTouchedIsLeft(): void
    {
        [$db, $statements] = $this->before();
        $key = self::KEY;
        // Off already, by a person.
        $db->pdo()->exec("UPDATE app_setting SET value_json = CAST('false' AS JSON), updated_actor = 'staff:1' WHERE setting_key = '{$key}'");
        $db->pdo()->exec("INSERT INTO config_change (subject_type, subject_key, version, action, state, before_state, reason, actor) VALUES ('setting', '{$key}', 2, 'change', "
            . "JSON_OBJECT('value', 'false', 'provisional', 1), JSON_OBJECT('value', 'true', 'provisional', 1), 'tried', 'staff:1')");
        $was = self::state($db);
        self::runSql($db, $statements);
        self::assertSame($was, self::state($db));
        // Switched on again by that person: theirs, too.
        $db->pdo()->exec("UPDATE app_setting SET value_json = CAST('true' AS JSON) WHERE setting_key = '{$key}'");
        $db->pdo()->exec("INSERT INTO config_change (subject_type, subject_key, version, action, state, before_state, reason, actor) VALUES ('setting', '{$key}', 3, 'change', "
            . "JSON_OBJECT('value', 'true', 'provisional', 1), JSON_OBJECT('value', 'false', 'provisional', 1), 'back', 'staff:1')");
        $was = self::state($db);
        self::runSql($db, $statements);
        self::assertSame($was, self::state($db));
    }
}
