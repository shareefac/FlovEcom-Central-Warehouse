<?php

declare(strict_types=1);

namespace CW\Tests\Integration;

use CW\Admin\ConfigInvariants;
use CW\Bond\PlaceCode;
use CW\Db;
use CW\Schema\Grants;
use CW\Schema\SqlSplitter;
use CW\Settings;
use CW\Tests\Support\IntegrationTestCase;
use CW\Tests\Support\MigrationFixture;

/**
 * 0108 (CW-1283, the bond's place names; docs/decisions.md BW3, BW68-), applied to a scratch schema at 0107 (main 5d78d9d2): bond_place's code
 * rule becomes BAY + LEVEL [- LINE] (A1, AA3, A1-3; the owner, CW chat 20-21 Dec 2026) in ONE ALTER with the walking order sort_key (STORED,
 * generated from the code) and its index; bond.rows_max is replaced by bond.bays_max (52) with its baseline. The table refuses the old naming
 * and every code outside the rule; a line needs its level, a level none; sort_key is the PHP walking order (PlaceCode::sortKey). Run twice =
 * once; stopped after each statement in turn then run again from the start, the same end state. Through the migrator it STOPS, nothing changed
 * and 0108 not recorded, while a place of the old naming exists (live has none: there is no bond warehouse yet) or while a sort_key that is not
 * 0108's whole table change is there. Round 2 (the Codex final review, H1): a bond.rows_max with a change of its own never stops it: the setting
 * is left with its history (the new code ignores it); only one with its lone baseline goes. This is the newest migration.
 */
final class Migration0108Test extends IntegrationTestCase
{
    private const FILE = '0108_bond_place_names.sql';
    private const SETTINGS = ['bond.bays_max', 'bond.rows_max'];
    /** The codes the table refuses (0108's ck_bond_place_code), each with or without its level as parent as its shape says. */
    private const BAD = ['B3-02', 'B3-02-01', 'A0', 'A1-0', 'A1-01', 'a1-1', 'aa1', 'AAA1', 'A10', 'A1-100', 'A1-1-1', 'A', 'A-1', 'Ä1', 'A1-', ' A1'];

    private ?string $dir = null;
    private ?string $dir2 = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            MigrationFixture::drop('m108', $this->dir);
        }
        if ($this->dir2 !== null) {
            MigrationFixture::drop('m108b', $this->dir2);
        }
    }

    /** @return array<string, mixed> */
    private static function state(Db $db): array
    {
        $in = "('" . implode("', '", self::SETTINGS) . "')";
        return [
            'cols' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', column_name, ':', column_type, ':', is_nullable, ':', IFNULL(column_default, '-'), ':', extra) "
                . 'FROM information_schema.columns WHERE table_schema = DATABASE() ORDER BY 1')),
            'keys' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', index_name, ':', column_name, ':', seq_in_index, ':', non_unique) FROM information_schema.statistics "
                . 'WHERE table_schema = DATABASE() ORDER BY 1')),
            'checks' => array_map('strval', $db->column("SELECT CONCAT(constraint_name, ':', check_clause) FROM information_schema.check_constraints "
                . 'WHERE constraint_schema = DATABASE() ORDER BY 1')),
            'settings' => $db->all("SELECT setting_key, value_type, CAST(value_json AS CHAR) AS v, provisional, decision FROM app_setting WHERE setting_key IN {$in} ORDER BY 1"),
            'history' => $db->all("SELECT subject_type, subject_key, version, action, CAST(state AS CHAR) AS state FROM config_change WHERE subject_key IN {$in} ORDER BY 1, 2, 3"),
            'all_settings' => array_map('strval', $db->column('SELECT setting_key FROM app_setting ORDER BY 1')),
        ];
    }

    /** The scratch schema back to 0107's shape (each run of the loop starts from it): no place, the old rules, bond.rows_max with its baseline. */
    private static function back(Db $db): void
    {
        $db->exec('DELETE FROM bond_place WHERE parent_id IS NOT NULL');
        $db->exec('DELETE FROM bond_place');
        if ($db->value("SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'bond_place' AND index_name = 'ix_bond_place_walk'") !== null) {
            $db->pdo()->exec('ALTER TABLE bond_place DROP INDEX ix_bond_place_walk');
        }
        if ($db->value("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bond_place' AND column_name = 'sort_key'") !== null) {
            $db->pdo()->exec('ALTER TABLE bond_place DROP COLUMN sort_key, ALGORITHM = COPY');
        }
        $db->pdo()->exec('ALTER TABLE bond_place DROP CHECK ck_bond_place_code, DROP CHECK ck_bond_place_level, ALGORITHM = COPY');
        $db->pdo()->exec("ALTER TABLE bond_place ADD CONSTRAINT ck_bond_place_code CHECK (REGEXP_LIKE(code, '^[A-H][1-9]-(0[1-9]|[1-9][0-9])(-(0[1-9]|[1-9][0-9]))?$', 'c')), "
            . 'ADD CONSTRAINT ck_bond_place_level CHECK ((parent_id IS NULL) = (CHAR_LENGTH(code) = 5)), ALGORITHM = COPY');
        $db->exec("DELETE FROM config_change WHERE subject_type = 'setting' AND subject_key = 'bond.bays_max'");
        $db->exec("DELETE FROM app_setting WHERE setting_key = 'bond.bays_max'");
        // 0107's own two statements put bond.rows_max and its baseline back (they write only what is missing)
        foreach (SqlSplitter::split((string) file_get_contents(dirname(__DIR__, 2) . '/migrations/0107_bonded_warehouse.sql')) as $st) {
            if (str_contains($st, 'INSERT INTO app_setting') || (str_contains($st, 'INSERT INTO config_change') && str_contains($st, "'setting'"))) {
                $db->pdo()->exec($st);
            }
        }
    }

    /** ConfigInvariants' findings about settings (K1-K4; the scratch schema's bond warehouse row, added by hand here, has no history of its own). */
    private static function settingProblems(Db $db): array
    {
        return array_values(array_filter(ConfigInvariants::check($db), static fn (string $v): bool => str_starts_with($v, 'config setting ')));
    }

    /** The constraint a refused write names (3819), or 'none'. */
    private static function refusedBy(Db $db, string $sql, array $args): string
    {
        try {
            $db->exec($sql, $args);
        } catch (\PDOException $e) {
            self::assertSame(3819, Db::driverCode($e), $e->getMessage());
            return preg_match("/constraint '([a-z_]+)'/", $e->getMessage(), $m) === 1 ? $m[1] : $e->getMessage();
        }
        return 'none';
    }

    public function testTheNewNamesTheWalkingOrderAndTheSettingAndItRunsAgainCleanlyFromAnyStop(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . self::FILE);
        $code = (string) preg_replace('/^--.*$/m', '', $sql);
        self::assertStringContainsString('HOW IT IS APPLIED', $sql);
        self::assertStringContainsString('WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND', $sql);
        self::assertSame(1, preg_match_all('/\bALTER TABLE\b/', $code), 'ONE table change: MySQL DDL is all or nothing per statement');
        self::assertSame(1, preg_match_all('/\bALTER TABLE bond_place DROP CHECK ck_bond_place_code, DROP CHECK ck_bond_place_level\b/', $code));
        self::assertStringContainsString('ALGORITHM = COPY', $code);
        self::assertDoesNotMatchRegularExpression('/\bUPDATE\s+\w+\s+SET\b|\bDROP\s+(TABLE|COLUMN|INDEX)\b|\bCREATE\s+TABLE\b/i', $code, 'nothing rewritten, dropped or made');
        self::assertSame(1, preg_match_all('/\bDELETE\b/', $code), 'one delete: bond.rows_max with its baseline');
        self::assertStringContainsString("'DELETE s, c FROM app_setting s LEFT JOIN config_change c ON c.subject_type = ''setting'' AND c.subject_key = s.setting_key '", $code);
        self::assertStringNotContainsString('cw_0108_stops_bond_rows_max', $code, 'H1: a changed bond.rows_max never stops 0108 (it is left as it is)');
        $files = array_map('basename', glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: []);
        sort($files, SORT_STRING);
        self::assertSame(self::FILE, end($files), 'the newest migration');
        self::assertSame('0107_bonded_warehouse.sql', $files[count($files) - 2], 'on top of the bond\'s 0107 (main 5d78d9d2)');
        self::assertSame(['name', 'is_active', 'open_count_doc_id'], Grants::UPDATE_COLUMNS['bond_place'], 'no grant change: sort_key is never written');

        /** @var Db $db */
        [$db, $this->dir] = MigrationFixture::upTo('m108', '0107_bonded_warehouse.sql');
        $bond = (int) $db->insert("INSERT INTO warehouse (code, name, is_sellable, kind) VALUES ('BOND', 'Bonded warehouse', 0, 'bond')");
        $before = self::state($db);
        self::assertSame('8', $db->value("SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = 'bond.rows_max'"), '0107\'s rows A to H');

        self::assertSame([self::FILE], MigrationFixture::migrateRest($db, $this->dir, self::FILE));
        $after = self::state($db);
        $newCols = array_values(array_diff($after['cols'], $before['cols']));
        self::assertSame(['bond_place.sort_key:int:NO:-:STORED GENERATED'], $newCols, 'one column, generated from the code, stored');
        self::assertSame([], array_values(array_diff($before['cols'], $after['cols'])), 'no column changed or gone');
        self::assertSame(['bond_place.ix_bond_place_walk:sort_key:2:1', 'bond_place.ix_bond_place_walk:warehouse_id:1:1'],
            array_values(array_diff($after['keys'], $before['keys'])), 'the walking order\'s index');
        $changed = array_map(static fn (string $c): string => strstr($c, ':', true), array_values(array_diff($after['checks'], $before['checks'])));
        sort($changed);
        self::assertSame(['ck_bond_place_code', 'ck_bond_place_level'], $changed, 'the two rules replaced, nothing else');
        self::assertSame(array_map(static fn (string $c): string => strstr($c, ':', true), $before['checks']),
            array_map(static fn (string $c): string => strstr($c, ':', true), $after['checks']), 'the same rules by name');
        self::assertSame([['bond.bays_max', 'int', '52', 0, 'BW3']], array_map(static fn (array $r): array => [$r['setting_key'], $r['value_type'], $r['v'],
            (int) $r['provisional'], $r['decision']], $after['settings']), 'bond.bays_max 52 (A to AZ); bond.rows_max gone');
        self::assertSame([['setting', 'bond.bays_max', 1, 'baseline']], array_map(static fn (array $r): array => [$r['subject_type'], $r['subject_key'], (int) $r['version'],
            $r['action']], $after['history']), 'its ONE baseline; the old setting\'s baseline gone with it');
        self::assertSame(array_values(array_diff($before['all_settings'], ['bond.rows_max'])), array_values(array_diff($after['all_settings'], ['bond.bays_max'])),
            'no other setting touched');
        self::assertSame(52, (new Settings($db))->get('bond.bays_max'));
        self::assertSame([], self::settingProblems($db), 'every setting with its history, no history without its setting');

        // The table's rule: bay (1-2 capitals) + level (1-9) [- line (1-99, no leading 0)]; a line has its level as parent, a level none.
        $add = static fn (string $c, ?int $parent): int => (int) $db->insert('INSERT INTO bond_place (warehouse_id, code, parent_id, name, created_actor) VALUES (?, ?, ?, ?, ?)',
            [$bond, $c, $parent, $c, 'test']);
        $ids = [];
        foreach (['ZZ9', 'A1', 'AA1', 'Z9', 'A2', 'AB3', 'B1'] as $c) {
            $ids[$c] = $add($c, null);
        }
        foreach (['A1-10', 'A1-2', 'A1-1', 'A1-99', 'AA1-1', 'AB3-12', 'ZZ9-99', 'Z9-99'] as $c) {
            $ids[$c] = $add($c, $ids[strstr($c, '-', true)]);
        }
        $insert = 'INSERT INTO bond_place (warehouse_id, code, parent_id, name, created_actor) VALUES (?, ?, ?, ?, ?)';
        foreach (self::BAD as $bad) {
            self::assertSame('ck_bond_place_code', self::refusedBy($db, $insert, [$bond, $bad, str_contains($bad, '-') ? $ids['A1'] : null, 'x x', 'test']), "'{$bad}'");
        }
        self::assertSame('ck_bond_place_level', self::refusedBy($db, $insert, [$bond, 'A2-1', null, 'x x', 'test']), 'a line without its level');
        self::assertSame('ck_bond_place_level', self::refusedBy($db, $insert, [$bond, 'A3', $ids['A1'], 'x x', 'test']), 'a level under another place');
        $walk = ['A1', 'A1-1', 'A1-2', 'A1-10', 'A1-99', 'A2', 'B1', 'Z9', 'Z9-99', 'AA1', 'AA1-1', 'AB3', 'AB3-12', 'ZZ9', 'ZZ9-99'];
        self::assertSame($walk, array_map('strval', $db->column('SELECT code FROM bond_place WHERE warehouse_id = ? ORDER BY sort_key', [$bond])),
            'the walking order: Z before AA, A1-2 before A1-10, a level just before its lines');
        foreach ($db->all('SELECT code, sort_key FROM bond_place') as $r) {
            self::assertSame(PlaceCode::sortKey((string) $r['code']), (int) $r['sort_key'], "{$r['code']}: the table's order is PHP's");
        }
        self::assertSame(3105, self::mysqlError(static fn () => $db->exec('UPDATE bond_place SET sort_key = 1 WHERE id = ?', [$ids['A1']])), 'never written');
        self::assertSame(1062, self::mysqlError(static fn () => $add('A1', null)), 'a code once per warehouse, as before');

        // Run twice = once (the places kept: they are the new naming).
        $statements = SqlSplitter::split($sql);
        foreach ($statements as $st) {
            $db->pdo()->exec($st);
        }
        $again = self::state($db);
        self::assertSame($after, $again, 'every statement again changes nothing');
        self::assertSame(count($walk), (int) $db->value('SELECT COUNT(*) FROM bond_place'));

        // Stopped after each statement in turn, then run again from the start: the same end state.
        for ($stop = 0; $stop < count($statements); $stop++) {
            self::back($db);
            self::assertNotNull($db->value("SELECT 1 FROM app_setting WHERE setting_key = 'bond.rows_max'"), "back to 0107 ({$stop})");
            for ($i = 0; $i <= $stop; $i++) {
                $db->pdo()->exec($statements[$i]);
            }
            foreach ($statements as $st) {
                $db->pdo()->exec($st);
            }
            $now = self::state($db);
            foreach (['cols', 'keys', 'checks', 'all_settings'] as $k) {
                self::assertSame($after[$k], $now[$k], "stopped after statement {$stop}: {$k}");
            }
            self::assertSame(array_map(static fn (array $r): array => [$r['setting_key'], $r['v']], $after['settings']),
                array_map(static fn (array $r): array => [$r['setting_key'], $r['v']], $now['settings']), "stopped after statement {$stop}: settings");
            self::assertSame(array_column($after['history'], 'subject_key'), array_column($now['history'], 'subject_key'), "stopped after statement {$stop}: ONE baseline");
            self::assertSame([], self::settingProblems($db), "stopped after statement {$stop}: the settings' histories");
        }
    }

    /**
     * Through the MIGRATOR, 0108 STOPS (error 1054 naming why), nothing changes and 0108 is NOT recorded: while a place of the old naming exists
     * (on live there is none, PROVED before the go: there is no bond warehouse yet), or while a sort_key is there that is not 0108's whole table
     * change (round 2, M1: a plain column; `INT AS (0) STORED NOT NULL` with 0108's two rules and its index; 0108's column and rules without the
     * index; 0108's column and index with 0107's level rule). Each put right, the migrator applies it. A bond.rows_max with a change of its own
     * (round 2, H1) does not stop it: 0108 is recorded and the setting stays with its whole history; run again, nothing changes.
     */
    public function testItStopsOnlyOnOldPlacesOrAForeignSortKeyAndKeepsAChangedRowsMax(): void
    {
        /** @var Db $db */
        [$db, $this->dir2] = MigrationFixture::upTo('m108b', '0107_bonded_warehouse.sql');
        $bond = (int) $db->insert("INSERT INTO warehouse (code, name, is_sellable, kind) VALUES ('BOND', 'Bonded warehouse', 0, 'bond')");
        $old = (int) $db->insert("INSERT INTO bond_place (warehouse_id, code, name, created_actor) VALUES (?, 'B3-02', 'B3-02', 'test')", [$bond]);
        $db->insert("INSERT INTO bond_place (warehouse_id, code, parent_id, name, created_actor) VALUES (?, 'B3-02-01', ?, 'B3-02-01', 'test')", [$bond, $old]);
        $stops = function (string $why, string $case) use ($db): void {
            $before = self::state($db);
            $places = $db->all('SELECT * FROM bond_place ORDER BY id');
            $err = null;
            try {
                MigrationFixture::migrateRest($db, (string) $this->dir2, self::FILE);
            } catch (\Throwable $e) {
                $err = $e->getMessage();
            }
            self::assertNotNull($err, "{$case}: stopped");
            self::assertStringContainsString($why, (string) $err, $case);
            self::assertStringContainsString('1054', (string) $err, $case);
            self::assertSame(0, (int) $db->value('SELECT COUNT(*) FROM schema_migrations WHERE version = ?', [self::FILE]), "{$case}: 0108 not recorded");
            self::assertSame('0107_bonded_warehouse.sql', $db->value('SELECT MAX(version) FROM schema_migrations'), "{$case}: the release before's schema still");
            self::assertSame($before, self::state($db), "{$case}: nothing changed");
            self::assertSame($places, $db->all('SELECT * FROM bond_place ORDER BY id'), "{$case}: every place as it was");
        };
        $stops('cw_0108_stops_bond_place_has_codes_of_the_old_naming', 'old places');
        $db->exec('DELETE FROM bond_place WHERE parent_id IS NOT NULL');
        $db->exec('DELETE FROM bond_place');
        $new = "ADD CONSTRAINT ck_bond_place_code CHECK (REGEXP_LIKE(code, '^[A-Z]{1,2}[1-9](-[1-9][0-9]?)?$', 'c')), "
            . "ADD CONSTRAINT ck_bond_place_level CHECK ((parent_id IS NULL) = (LOCATE('-', code) = 0))";
        $statements = SqlSplitter::split((string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . self::FILE));
        $byHand = static function () use ($db, $statements): void {
            foreach ($statements as $st) {
                $db->pdo()->exec($st);
            }
        };

        // a plain column
        $db->pdo()->exec('ALTER TABLE bond_place ADD COLUMN sort_key INT NULL');
        $stops('cw_0108_stops_bond_place_sort_key_is_not_0108s', 'a plain sort_key');
        self::back($db);
        // a stored generated column that is not the walking order, with 0108's two rules and its index (Codex M1)
        $db->pdo()->exec('ALTER TABLE bond_place DROP CHECK ck_bond_place_code, DROP CHECK ck_bond_place_level, ADD COLUMN sort_key INT AS (0) STORED NOT NULL, '
            . $new . ', ADD KEY ix_bond_place_walk (warehouse_id, sort_key), ALGORITHM = COPY');
        $stops('cw_0108_stops_bond_place_sort_key_is_not_0108s', 'sort_key AS (0)');
        self::back($db);
        // 0108's own table change (by hand) without the walking order's index
        $byHand();
        $db->pdo()->exec('ALTER TABLE bond_place DROP INDEX ix_bond_place_walk');
        $stops('cw_0108_stops_bond_place_sort_key_is_not_0108s', 'no index');
        self::back($db);
        // 0108's column and index with 0107's level rule
        $byHand();
        $db->pdo()->exec('ALTER TABLE bond_place DROP CHECK ck_bond_place_level, ALGORITHM = COPY');
        $db->pdo()->exec('ALTER TABLE bond_place ADD CONSTRAINT ck_bond_place_level CHECK ((parent_id IS NULL) = (CHAR_LENGTH(code) = 5)), ALGORITHM = COPY');
        $stops('cw_0108_stops_bond_place_sort_key_is_not_0108s', '0107\'s level rule');
        self::back($db);
        self::assertNull($db->value("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bond_place' AND column_name = 'sort_key'"));

        // bond.rows_max changed on the Settings page (a version 2): 0108 runs, the setting stays with its whole history (H1)
        $db->exec("UPDATE app_setting SET value_json = CAST('5' AS JSON), updated_actor = 'system:test' WHERE setting_key = 'bond.rows_max'");
        $db->exec("INSERT INTO config_change (subject_type, subject_key, version, action, state, before_state, reason, actor) VALUES ('setting', 'bond.rows_max', 2, 'change', "
            . "JSON_OBJECT('value', '5', 'provisional', 0), JSON_OBJECT('value', '8', 'provisional', 0), 'five rows for now', 'system:test')");
        $history = $db->all("SELECT * FROM config_change WHERE subject_key = 'bond.rows_max' ORDER BY version");
        self::assertCount(2, $history);
        self::assertSame([self::FILE], MigrationFixture::migrateRest($db, $this->dir2, self::FILE));
        self::assertSame(1, (int) $db->value('SELECT COUNT(*) FROM schema_migrations WHERE version = ?', [self::FILE]));
        self::assertSame('5', $db->value("SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = 'bond.rows_max'"), 'left as it is');
        self::assertSame($history, $db->all("SELECT * FROM config_change WHERE subject_key = 'bond.rows_max' ORDER BY version"), 'its whole history kept');
        self::assertSame('52', $db->value("SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = 'bond.bays_max'"));
        self::assertSame('STORED GENERATED', $db->value("SELECT extra FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bond_place' "
            . "AND column_name = 'sort_key'"));
        self::assertSame([], self::settingProblems($db), 'every setting with its history');
        $after = self::state($db);
        $byHand();
        self::assertSame($after, self::state($db), 'run again: nothing changes');
        // an action other than a baseline at version 1 (an add) is a history of its own too: kept
        self::back($db);
        $db->exec("DELETE FROM config_change WHERE subject_key = 'bond.rows_max'");
        $db->exec("INSERT INTO config_change (subject_type, subject_key, version, action, state, reason, actor) VALUES ('setting', 'bond.rows_max', 1, 'add', "
            . "JSON_OBJECT('value', '5', 'provisional', 0), 'added by hand', 'system:test')");
        $byHand();
        self::assertNotNull($db->value("SELECT 1 FROM app_setting WHERE setting_key = 'bond.rows_max'"), 'a lone add is kept');
        self::assertSame(1, (int) $db->value("SELECT COUNT(*) FROM config_change WHERE subject_key = 'bond.rows_max'"));
    }
}
