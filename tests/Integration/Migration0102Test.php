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
 * 0102 (CW-1211, docs/decisions.md PG22, PG25-PG28; round 1 D1, D2, D7, D10): CW's own out-of-stock days (reorder_stock_day, reorder_stock_fold),
 * the record's warehouse units and fold rule (two columns, INSTANT, only while missing), the two new settings with their baselines, and the switch:
 * reorder.own_sales_stores names the five, agreed, with its version 2 and one audit row, as bin/settings.php writes them, so the nightly
 * configuration check finds nothing. The switch is ONE transaction opened by the setting row's update and only from the EXACT 0037 baseline
 * (D10): a stop anywhere inside it leaves the start state; a baseline that is not 0037's, or any later version, changes nothing. Nothing is
 * deleted or dropped; a second run adds nothing.
 */
final class Migration0102Test extends IntegrationTestCase
{
    private const FILE = '0102_reorder_own_sales.sql';
    private const KEY = 'reorder.own_sales_stores';
    private const STORES = 'vapeandgo,electrofag,vapebig,hayativapes,eluxsalt';
    private const NEW_TABLES = ['reorder_stock_day', 'reorder_stock_fold'];
    private const NEW_SETTINGS = ['reorder.own_store_silent_days', 'reorder.own_stock_from'];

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
        $mine = "('" . implode("', '", self::NEW_TABLES) . "')";
        $keys = "('" . implode("', '", [self::KEY, ...self::NEW_SETTINGS]) . "')";
        return [
            'other_cols' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', column_name, ':', column_type, ':', is_nullable) FROM information_schema.columns "
                . "WHERE table_schema = DATABASE() AND table_name NOT IN {$mine} AND NOT (table_name = 'reorder_sales_day' AND column_name = 'central') "
                . "AND NOT (table_name = 'reorder_fold_day' AND column_name = 'fold_rule') ORDER BY 1")),
            'new_cols' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', column_name, ':', column_type, ':', is_nullable, ':', COALESCE(column_default, '-')) "
                . "FROM information_schema.columns WHERE table_schema = DATABASE() AND (table_name IN {$mine} OR (table_name = 'reorder_sales_day' AND column_name = 'central') "
                . "OR (table_name = 'reorder_fold_day' AND column_name = 'fold_rule')) ORDER BY table_name, ordinal_position")),
            'other_tables' => array_map('strval', $db->column("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name NOT IN {$mine} ORDER BY 1")),
            'keys' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', index_name, ':', column_name, ':', seq_in_index) FROM information_schema.statistics "
                . 'WHERE table_schema = DATABASE() ORDER BY 1')),
            'other_settings' => $db->all("SELECT setting_key, CAST(value_json AS CHAR) AS v, provisional FROM app_setting WHERE setting_key NOT IN {$keys} ORDER BY setting_key"),
            'setting' => $db->all('SELECT CAST(value_json AS CHAR) AS v, provisional, updated_actor FROM app_setting WHERE setting_key = ?', [self::KEY]),
            'new_settings' => $db->all("SELECT setting_key, value_type, CAST(value_json AS CHAR) AS v, provisional, decision FROM app_setting WHERE setting_key IN {$keys} "
                . 'AND setting_key <> ? ORDER BY setting_key', [self::KEY]),
            'history' => $db->all("SELECT subject_key, version, action, CAST(state AS CHAR) AS state, CAST(before_state AS CHAR) AS before_state, reason, actor, staff_user_id "
                . "FROM config_change WHERE subject_type = 'setting' AND subject_key IN {$keys} ORDER BY subject_key, version"),
            'other_history' => (int) $db->value("SELECT COUNT(*) FROM config_change WHERE NOT (subject_type = 'setting' AND subject_key IN {$keys})"),
            'audit' => $db->all("SELECT actor, staff_user_id, action, entity_type, entity_id, CAST(detail AS CHAR) AS detail FROM audit_log WHERE action = 'setting.change' ORDER BY id"),
            'other_audit' => (int) $db->value("SELECT COUNT(*) FROM audit_log WHERE action <> 'setting.change'"),
        ];
    }

    /**
     * @return array{0: Db, 1: string} the scratch schema at the file before 0102, CW-1259's 0101 (the live 0104a5a3, 14 Dec 2026: the re-cut, PG37),
     * with 0101's own rows there (its kind of record TRB, doc.TRB.post, their baselines: the switch's exact-baseline check reads only the setting's
     * own history, so they change nothing), and 0102's SQL
     */
    private function before(): array
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . self::FILE);
        $files = array_map('basename', glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: []);
        sort($files, SORT_STRING);
        $at = array_search(self::FILE, $files, true);
        self::assertIsInt($at);
        self::assertSame('0101_handover_takeback.sql', $files[$at - 1], 'on top of CW-1259\'s 0101 (the live 0104a5a3)');
        /** @var Db $db */
        [$db, $this->dir] = MigrationFixture::upTo('m102', $files[$at - 1]);
        self::assertSame(['document_rule:TRB', 'permission:doc.TRB.post'], array_map('strval', $db->column("SELECT CONCAT(subject_type, ':', subject_key) FROM config_change "
            . "WHERE subject_key IN ('TRB', 'doc.TRB.post') ORDER BY 1")), '0101 ran first: its baselines are there');
        return [$db, $sql];
    }

    /** Back to 0102's starting state on the scratch schema (no new table, column or setting; the switch's setting empty with its baseline only). */
    private static function reset(Db $db): void
    {
        foreach (self::NEW_TABLES as $t) {
            $db->pdo()->exec("DROP TABLE IF EXISTS {$t}");
        }
        foreach ([['reorder_sales_day', 'central'], ['reorder_fold_day', 'fold_rule']] as [$t, $c]) {
            if ((int) $db->value('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?', [$t, $c]) === 1) {
                $db->pdo()->exec("ALTER TABLE {$t} DROP COLUMN {$c}");
            }
        }
        $db->pdo()->exec("DELETE FROM config_change WHERE subject_type = 'setting' AND ((subject_key = '" . self::KEY . "' AND version > 1) OR subject_key IN ('"
            . implode("', '", self::NEW_SETTINGS) . "'))");
        $db->pdo()->exec("DELETE FROM app_setting WHERE setting_key IN ('" . implode("', '", self::NEW_SETTINGS) . "')");
        $db->pdo()->exec("UPDATE app_setting SET value_json = CAST('\"\"' AS JSON), provisional = 1, updated_actor = 'system:migrate' WHERE setting_key = '" . self::KEY . "'");
        $db->pdo()->exec("DELETE FROM audit_log WHERE action = 'setting.change'");
    }

    /** Runs $statements as the migrator does, on one connection; a "stop" after $stop of them is the connection's end: its open transaction rolls back. */
    private static function runSql(Db $db, array $statements, ?int $stop = null): void
    {
        foreach ($statements as $i => $st) {
            if ($stop !== null && $i >= $stop) {
                break;
            }
            $db->pdo()->exec($st);
        }
        if ($stop !== null) {
            $db->pdo()->exec('ROLLBACK'); // the connection ends: an open transaction rolls back (outside one, nothing happens)
        }
    }

    public function testTheTablesColumnsSettingsAndTheFiveStoresWithTheirVersionAndItRunsAgainCleanly(): void
    {
        [$db, $sql] = $this->before();
        self::assertDoesNotMatchRegularExpression('/\bDELETE\s+FROM\b|\bDROP\s+(TABLE|COLUMN|INDEX)\b|\bTRUNCATE\b|\bMODIFY\b|\bCHANGE\s+COLUMN\b/i', $sql,
            'nothing is deleted, dropped or rewritten');
        self::assertStringContainsString('HOW IT IS APPLIED', $sql);
        self::assertStringContainsString('WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND', $sql);
        self::assertStringContainsString('cw1211-rollback', $sql, 'the undo names the rollback build (D3)');
        self::assertSame(1, preg_match((string) Settings::RULES[self::KEY]['pattern'], self::STORES), 'the value passes the setting\'s own rule');
        $statements = SqlSplitter::split($sql);
        $start = array_search('START TRANSACTION', array_map('trim', $statements), true);
        self::assertIsInt($start);
        self::assertStringStartsWith('UPDATE app_setting', trim($statements[$start + 1]), 'the transaction opens with the setting row\'s update (its row lock, D10)');
        self::assertSame('COMMIT', trim((string) end($statements)));
        $before = self::state($db);
        self::assertSame([['v' => '""', 'provisional' => 1, 'updated_actor' => 'system:migrate']], $before['setting'], 'empty before (0037: the import only)');
        self::assertSame([], $before['new_cols']);
        self::assertSame([self::FILE], MigrationFixture::migrateRest($db, $this->dir, self::FILE));
        $after = self::state($db);
        self::assertSame([
            'reorder_fold_day.fold_rule:tinyint unsigned:NO:1', 'reorder_sales_day.central:int:NO:0',
            'reorder_stock_day.warehouse_id:smallint unsigned:NO:-', 'reorder_stock_day.sku_id:int unsigned:NO:-', 'reorder_stock_day.stock_date:date:NO:-',
            'reorder_stock_day.oos:tinyint(1):NO:1', 'reorder_stock_day.available:int:NO:-', 'reorder_stock_day.folded_at:datetime(6):NO:-',
            'reorder_stock_fold.stock_date:date:NO:-', 'reorder_stock_fold.folded_at:datetime(6):NO:-', 'reorder_stock_fold.times:smallint unsigned:NO:1',
            'reorder_stock_fold.balances:int unsigned:NO:0', 'reorder_stock_fold.oos_rows:int unsigned:NO:0', 'reorder_stock_fold.rows_read:int unsigned:NO:0',
            'reorder_stock_fold.ms:int unsigned:NO:0'], $after['new_cols']);
        self::assertSame([['setting_key' => 'reorder.own_stock_from', 'value_type' => 'date', 'v' => '"2026-11-16"', 'provisional' => 1, 'decision' => 'PG25'],
            ['setting_key' => 'reorder.own_store_silent_days', 'value_type' => 'int', 'v' => '2', 'provisional' => 1, 'decision' => 'PG24']], $after['new_settings']);
        self::assertSame([['v' => '"' . self::STORES . '"', 'provisional' => 0, 'updated_actor' => 'system:migrate']], $after['setting'], 'the five stores, agreed');
        $hist = [];
        foreach ($after['history'] as $h) {
            $hist[] = [$h['subject_key'], (int) $h['version'], $h['action'], $h['actor'], $h['staff_user_id']];
        }
        self::assertSame([[self::KEY, 1, 'baseline', 'system:migrate', null], [self::KEY, 2, 'change', 'system:migrate', null],
            ['reorder.own_stock_from', 1, 'baseline', 'system:migrate', null], ['reorder.own_store_silent_days', 1, 'baseline', 'system:migrate', null]], $hist);
        $v2 = $after['history'][1];
        self::assertSame(['provisional' => 0, 'value' => '"' . self::STORES . '"'], self::sorted(json_decode((string) $v2['state'], true)));
        self::assertSame(['provisional' => 1, 'value' => '""'], self::sorted(json_decode((string) $v2['before_state'], true)));
        self::assertStringStartsWith('CW-1211', (string) $v2['reason']);
        self::assertStringContainsString('So Reorder should read CW\'s own records for all 5 every night', (string) $v2['reason'], 'the reason quotes the owner');
        self::assertCount(1, $after['audit']);
        $a = $after['audit'][0];
        self::assertSame(['system:migrate', null, 'app_setting', self::KEY], [$a['actor'], $a['staff_user_id'], $a['entity_type'], $a['entity_id']]);
        $detail = json_decode((string) $a['detail'], true);
        self::assertSame([self::KEY, '', self::STORES, 2, true, self::FILE, $v2['reason']], [$detail['key'], $detail['before'], $detail['after'], $detail['version'],
            $detail['confirmed'], $detail['migration'], $detail['reason']], 'as bin/settings.php writes a change that is also agreed');
        foreach (['other_cols', 'other_tables', 'other_settings', 'other_history', 'other_audit'] as $k) {
            self::assertSame($before[$k], $after[$k], "{$k}: nothing else changes");
        }
        self::assertSame([], array_values(array_filter(ConfigInvariants::check($db), static fn (string $v): bool => str_contains($v, 'reorder.own_'))),
            'the nightly configuration check finds nothing about them');
        self::assertSame(explode(',', self::STORES), \CW\Reorder\ReorderSettings::engine(new Settings($db))['own_stores']);

        // Again: nothing more. From the start state, stopped after ANY statement (a stop inside the transaction rolls it back), then run: the same.
        self::runSql($db, $statements);
        self::assertSame($after, self::state($db), 'a second run adds nothing');
        for ($stop = 1; $stop < count($statements); $stop++) {
            self::reset($db);
            self::runSql($db, $statements, $stop);
            if ($stop > $start) {
                $mid = self::state($db);
                self::assertSame([['v' => '""', 'provisional' => 1, 'updated_actor' => 'system:migrate']], $mid['setting'], "stopped after statement {$stop} (inside the "
                    . 'transaction): the start state');
                self::assertSame([], $mid['audit']);
            }
            self::runSql($db, $statements);
            self::assertSame($after, self::state($db), "stopped after statement {$stop}, run again: the same");
        }
    }

    /** Not the exact starting state (D10): a person named stores first, changed it and back, or a baseline that is not 0037's: nothing changes. */
    public function testOnlyTheExact0037BaselineIsSwitched(): void
    {
        [$db, $sql] = $this->before();
        $statements = SqlSplitter::split($sql);
        $key = self::KEY;
        $switch = static function () use ($db, $statements): array {
            self::runSql($db, $statements);
            return [self::state($db)['setting'], array_map(static fn (array $h): int => (int) $h['version'],
                array_values(array_filter(self::state($db)['history'], static fn (array $h): bool => $h['subject_key'] === self::KEY))), self::state($db)['audit']];
        };
        // (a) a person named Vape and Go (version 2 by a person)
        $db->pdo()->exec("UPDATE app_setting SET value_json = CAST('\"vapeandgo\"' AS JSON), updated_actor = 'staff:1' WHERE setting_key = '{$key}'");
        $db->pdo()->exec("INSERT INTO config_change (subject_type, subject_key, version, action, state, before_state, reason, actor) VALUES ('setting', '{$key}', 2, "
            . "'change', JSON_OBJECT('value', '\"vapeandgo\"', 'provisional', 1), JSON_OBJECT('value', '\"\"', 'provisional', 1), 'switch day', 'staff:1')");
        self::assertSame([[['v' => '"vapeandgo"', 'provisional' => 1, 'updated_actor' => 'staff:1']], [1, 2], []], $switch(), 'a value a person set is kept');
        // (b) set back to empty by a person (version 3): not the starting state either
        $db->pdo()->exec("UPDATE app_setting SET value_json = CAST('\"\"' AS JSON) WHERE setting_key = '{$key}'");
        $db->pdo()->exec("INSERT INTO config_change (subject_type, subject_key, version, action, state, before_state, reason, actor) VALUES ('setting', '{$key}', 3, "
            . "'change', JSON_OBJECT('value', '\"\"', 'provisional', 1), JSON_OBJECT('value', '\"vapeandgo\"', 'provisional', 1), 'back to the import', 'staff:1')");
        self::assertSame([[['v' => '""', 'provisional' => 1, 'updated_actor' => 'staff:1']], [1, 2, 3], []], $switch(), 'emptied again by a person: kept empty');
        // (c) only a baseline, but not 0037's (its state says agreed): the gate refuses
        $db->pdo()->exec("DELETE FROM config_change WHERE subject_type = 'setting' AND subject_key = '{$key}' AND version > 1");
        $db->pdo()->exec("UPDATE config_change SET state = JSON_OBJECT('value', '\"\"', 'provisional', 0) WHERE subject_type = 'setting' AND subject_key = '{$key}'");
        self::assertSame([[['v' => '""', 'provisional' => 1, 'updated_actor' => 'staff:1']], [1], []], $switch(), 'a baseline that is not 0037\'s: nothing');
        // (d) 0037's baseline written by someone else (not system:migrate): nothing
        $db->pdo()->exec("UPDATE config_change SET state = JSON_OBJECT('value', '\"\"', 'provisional', 1), actor = 'system:history' WHERE subject_type = 'setting' "
            . "AND subject_key = '{$key}'");
        self::assertSame([[['v' => '""', 'provisional' => 1, 'updated_actor' => 'staff:1']], [1], []], $switch());
        // (e) the exact baseline again: switched
        $db->pdo()->exec("UPDATE config_change SET actor = 'system:migrate' WHERE subject_type = 'setting' AND subject_key = '{$key}'");
        [$setting, $versions] = $switch();
        self::assertSame([[['v' => '"' . self::STORES . '"', 'provisional' => 0, 'updated_actor' => 'system:migrate']], [1, 2]], [$setting, $versions]);
    }

    /** @param mixed $a @return array<string, mixed> */
    private static function sorted(mixed $a): array
    {
        self::assertIsArray($a);
        ksort($a);
        return $a;
    }
}
