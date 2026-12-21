<?php

declare(strict_types=1);

namespace CW\Tests\Integration;

use CW\Admin\ConfigInvariants;
use CW\Auth\Permissions;
use CW\Db;
use CW\Schema\SqlSplitter;
use CW\Settings;
use CW\Tests\Support\IntegrationTestCase;
use CW\Tests\Support\MigrationFixture;

/**
 * 0107 (CW-1279, the bonded warehouse; docs/decisions.md BW1-BW14), applied to a scratch schema at 0106 (main 2bce97d2): warehouse.kind with its
 * check and the one-bond key, channel_warehouse.shows_stock with its check, the eight bond tables, six settings and four permission rows with their
 * baselines, the job bond_keeper at the END of staff_role.role (number 20; every stored grant keeps its number). Nothing else is changed: every
 * existing warehouse is `normal`, every channel row shows nothing more; run twice = once; stopped after each statement in turn then run again from
 * the start, the same end state; a staff_role list that is not 0088's stops the file with nothing changed. (0108, CW-1283, comes after it: the
 * newest-migration check moved to Migration0108Test; this test applies 0107 alone.)
 */
final class Migration0107Test extends IntegrationTestCase
{
    private const FILE = '0107_bonded_warehouse.sql';
    private const TABLES = ['bond_doc', 'bond_item', 'bond_journal', 'bond_line', 'bond_opening', 'bond_place', 'bond_series', 'bond_stock'];
    private const SETTINGS = ['bond.shown_on_shops', 'bond.put_in_from_main_until', 'bond.duty_from', 'bond.rows_max', 'bond.release_alert_hours', 'staff.bond_keeper'];
    private const PERMS = ['bond.view', 'bond.record', 'bond.setup', 'bond.correct'];

    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            MigrationFixture::drop('m107', $this->dir);
        }
    }

    /** @return array<string, mixed> */
    private static function state(Db $db): array
    {
        $in = static fn (array $l): string => "('" . implode("', '", $l) . "')";
        return [
            'cols' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', column_name, ':', column_type, ':', is_nullable, ':', IFNULL(column_default, '-')) "
                . 'FROM information_schema.columns WHERE table_schema = DATABASE() ORDER BY 1')),
            'keys' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', index_name, ':', column_name, ':', seq_in_index, ':', non_unique) FROM information_schema.statistics "
                . 'WHERE table_schema = DATABASE() ORDER BY 1')),
            'checks' => array_map('strval', $db->column("SELECT CONCAT(constraint_name, ':', check_clause) FROM information_schema.check_constraints "
                . 'WHERE constraint_schema = DATABASE() ORDER BY 1')),
            'fks' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', constraint_name) FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() "
                . "AND constraint_type = 'FOREIGN KEY' ORDER BY 1")),
            'settings' => $db->all('SELECT setting_key, value_type, CAST(value_json AS CHAR) AS v, provisional, decision FROM app_setting WHERE setting_key IN '
                . $in(self::SETTINGS) . ' ORDER BY setting_key'),
            'perms' => $db->all('SELECT permission, roles FROM role_permission ORDER BY permission'),
            'history' => $db->all('SELECT subject_type, subject_key, version, action, CAST(state AS CHAR) AS state FROM config_change WHERE subject_key IN '
                . $in([...self::SETTINGS, ...self::PERMS]) . ' ORDER BY subject_type, subject_key'),
            'enum' => (string) $db->value("SELECT column_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'staff_role' AND column_name = 'role'"),
            'rows' => [$db->all('SELECT * FROM warehouse ORDER BY id'), $db->all('SELECT * FROM channel_warehouse ORDER BY channel_id, warehouse_id')],
        ];
    }

    /** Back to 0106's shape (each run of the loop starts from it). */
    private static function back(Db $db): void
    {
        $db->pdo()->exec('DROP TABLE IF EXISTS ' . implode(', ', self::TABLES));
        $db->pdo()->exec('ALTER TABLE warehouse DROP CHECK ck_warehouse_bond, DROP INDEX uq_warehouse_one_bond, DROP COLUMN bond_one, DROP COLUMN kind, ALGORITHM = COPY');
        $db->pdo()->exec('ALTER TABLE channel_warehouse DROP CHECK ck_channel_warehouse_shows, DROP COLUMN shows_stock, ALGORITHM = COPY');
        $db->pdo()->exec("ALTER TABLE staff_role MODIFY COLUMN role ENUM('" . implode("','", array_slice(Permissions::ROLES, 0, 19)) . "') NOT NULL, ALGORITHM = COPY");
        $db->exec("DELETE FROM config_change WHERE subject_key IN ('" . implode("', '", [...self::SETTINGS, ...self::PERMS]) . "')");
        $db->exec("DELETE FROM app_setting WHERE setting_key IN ('" . implode("', '", self::SETTINGS) . "')");
        $db->exec("DELETE FROM role_permission WHERE permission IN ('" . implode("', '", self::PERMS) . "')");
    }

    public function testTheBondsSchemaSettingsPermissionsAndJobAndItRunsAgainCleanlyFromAnyStop(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . self::FILE);
        self::assertDoesNotMatchRegularExpression('/\bDELETE\s+FROM\b|\bUPDATE\s+\w+\s+SET\b|\bDROP\s+(TABLE|COLUMN|INDEX)\b/i', $sql, 'nothing is deleted, changed or dropped');
        $files = array_map('basename', glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: []);
        sort($files, SORT_STRING);
        $at = array_search(self::FILE, $files, true);
        self::assertIsInt($at);
        self::assertSame('0106_replacement_returned_undelivered.sql', $files[$at - 1], 'on top of 0106 (main 2bce97d2)');
        /** @var Db $db */
        [$db, $this->dir] = MigrationFixture::upTo('m107', $files[$at - 1]);
        // A grant of the last job and a channel selling from MAIN, from before the release: their numbers and rows stay.
        $staff = (int) $db->insert("INSERT INTO staff_user (username, display_name, email, password_hash, is_active) VALUES ('m107', 'M107', 'm107@test.example', 'x', 1)");
        $db->exec("INSERT INTO staff_role (staff_user_id, role) VALUES (?, 'owner_view')", [$staff]);
        $ch = (int) $db->insert("INSERT INTO channel (code, name, mode) VALUES ('m107', 'M107 shop', 'off')");
        $db->exec("INSERT INTO channel_warehouse (channel_id, warehouse_id, is_sellable) VALUES (?, (SELECT id FROM warehouse WHERE code = 'MAIN'), 1)", [$ch]);
        $before = self::state($db);
        $roleNumber = (int) $db->value('SELECT role + 0 FROM staff_role WHERE staff_user_id = ?', [$staff]);

        self::assertSame([self::FILE], MigrationFixture::migrateRest($db, $this->dir, self::FILE));
        $after = self::state($db);
        self::assertSame("enum('" . implode("','", Permissions::ROLES) . "')", $after['enum'], 'the 20 jobs, bond_keeper last');
        self::assertSame($roleNumber, (int) $db->value('SELECT role + 0 FROM staff_role WHERE staff_user_id = ?', [$staff]), 'a stored grant keeps its number');
        self::assertSame(self::TABLES, array_map('strval', $db->column("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() "
            . "AND table_name LIKE 'bond\\_%' ORDER BY 1")));
        foreach (self::TABLES as $t) {
            self::assertSame(0, (int) $db->value("SELECT COUNT(*) FROM {$t}"), "{$t} starts empty");
        }
        $new = array_values(array_filter(array_diff($after['cols'], $before['cols']), static fn (string $c): bool => !str_starts_with($c, 'bond_')
            && !str_starts_with($c, 'staff_role.role:')));
        self::assertSame(["channel_warehouse.shows_stock:tinyint(1):NO:0", "warehouse.bond_one:tinyint:YES:-", "warehouse.kind:enum('normal','bond'):NO:normal"], $new,
            'two columns on warehouse, one on channel_warehouse');
        self::assertSame(['normal'], array_values(array_unique(array_map('strval', $db->column('SELECT kind FROM warehouse')))), 'every warehouse of before is normal');
        self::assertSame([0], array_map('intval', array_values(array_unique($db->column('SELECT shows_stock FROM channel_warehouse')))));
        $checks = array_map(static fn (string $c): string => strstr($c, ':', true), array_values(array_diff($after['checks'], $before['checks'])));
        foreach (['ck_warehouse_bond', 'ck_channel_warehouse_shows', 'ck_bond_place_code', 'ck_bond_place_level', 'ck_bond_stock_qty', 'ck_bond_doc_posted',
            'ck_bond_doc_count', 'ck_bond_doc_correction', 'ck_bond_line_count', 'ck_bond_line_hash', 'ck_bond_journal_delta', 'ck_bond_opening_qty'] as $ck) {
            self::assertContains($ck, $checks);
        }
        // No foreign key on what is written after the stock locks (I21): bond_stock, bond_journal, bond_opening.
        $fks = array_values(array_diff($after['fks'], $before['fks']));
        self::assertSame(['bond_doc.fk_bond_doc_warehouse', 'bond_item.fk_bond_item_sku', 'bond_line.fk_bond_line_doc', 'bond_place.fk_bond_place_parent',
            'bond_place.fk_bond_place_warehouse'], $fks);
        $s = new Settings($db);
        self::assertSame(['off', '2027-03-31', '2027-04-01', 8, 4, 'off'], array_map(static fn (string $k): mixed => $s->get($k), self::SETTINGS));
        self::assertSame([['bond.correct', 'stock_controller'], ['bond.record', 'stock_controller,bond_keeper'], ['bond.setup', 'stock_controller'],
            ['bond.view', 'stock_controller,bond_keeper']], array_map(static fn (array $r): array => [$r['permission'], $r['roles']],
                array_values(array_filter($after['perms'], static fn (array $r): bool => str_starts_with((string) $r['permission'], 'bond.')))));
        self::assertSame($before['perms'], array_values(array_filter($after['perms'], static fn (array $r): bool => !str_starts_with((string) $r['permission'], 'bond.'))),
            'no other permission row touched');
        self::assertCount(10, $after['history'], 'each setting and permission with ONE baseline');
        self::assertSame(['baseline'], array_values(array_unique(array_column($after['history'], 'action'))));
        self::assertSame([], ConfigInvariants::check($db), 'the new rows have their history');
        self::assertSame($before['rows'][0], array_map(static fn (array $r): array => array_diff_key($r, ['kind' => 1, 'bond_one' => 1]), $after['rows'][0]),
            'every warehouse row as it was');

        // Run twice = once.
        $statements = SqlSplitter::split($sql);
        foreach ($statements as $st) {
            $db->pdo()->exec($st);
        }
        self::assertSame($after, self::state($db), 'every statement again changes nothing');

        // Stopped after each statement in turn, then run again from the start: the same end state.
        for ($stop = 0; $stop < count($statements); $stop++) {
            self::back($db);
            for ($i = 0; $i <= $stop; $i++) {
                $db->pdo()->exec($statements[$i]);
            }
            foreach ($statements as $st) {
                $db->pdo()->exec($st);
            }
            $now = self::state($db);
            foreach (['cols', 'keys', 'checks', 'fks', 'enum', 'perms'] as $k) {
                self::assertSame($after[$k], $now[$k], "stopped after statement {$stop}: {$k}");
            }
            self::assertSame(array_map(static fn (array $r): array => array_diff_key($r, ['updated_at' => 1]), $after['settings']),
                array_map(static fn (array $r): array => array_diff_key($r, ['updated_at' => 1]), $now['settings']), "stopped after statement {$stop}: settings");
            self::assertSame(array_column($after['history'], 'subject_key'), array_column($now['history'], 'subject_key'), "stopped after statement {$stop}: ONE baseline each");
        }

        // A staff_role list that is not 0088's (nor 0107's): the file stops there, nothing changed.
        self::back($db);
        $db->pdo()->exec("ALTER TABLE staff_role MODIFY COLUMN role ENUM('" . implode("','", [...array_slice(Permissions::ROLES, 0, 19), 'other_job']) . "') NOT NULL, ALGORITHM = COPY");
        $odd = (string) $db->value("SELECT column_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'staff_role' AND column_name = 'role'");
        try {
            foreach ($statements as $st) {
                $db->pdo()->exec($st);
            }
            self::fail('0107 ran on a staff_role list it does not know');
        } catch (\PDOException $e) {
            self::assertStringContainsString('cw_0107_stops_staff_role_role_is_not_0088s_list', $e->getMessage());
        }
        self::assertSame($odd, (string) $db->value("SELECT column_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'staff_role' "
            . "AND column_name = 'role'"), 'the list left as it was');
        self::assertNull($db->value("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'warehouse' AND column_name = 'kind'"),
            'stopped before anything changed');
        self::assertNull($db->value("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'bond_place'"));

        // Fix round 2 (Codex final #25): a channel_warehouse.shows_stock that is there already but not 0107's (another default, no check, a check
        // of its own) stops the file at its second statement, nothing changed; 0107's own column and check run on (the run twice above).
        $db->pdo()->exec("ALTER TABLE staff_role MODIFY COLUMN role ENUM('" . implode("','", array_slice(Permissions::ROLES, 0, 19)) . "') NOT NULL, ALGORITHM = COPY");
        foreach (['ADD COLUMN shows_stock TINYINT(1) NOT NULL DEFAULT 1',
            'ADD COLUMN shows_stock TINYINT(1) NOT NULL DEFAULT 0',
            'ADD COLUMN shows_stock TINYINT(1) NOT NULL DEFAULT 0, ADD CONSTRAINT ck_channel_warehouse_shows CHECK (shows_stock IN (0, 1))'] as $odd) {
            $db->pdo()->exec('ALTER TABLE channel_warehouse ' . $odd);
            try {
                foreach ($statements as $st) {
                    $db->pdo()->exec($st);
                }
                self::fail("0107 ran on a shows_stock it does not know: {$odd}");
            } catch (\PDOException $e) {
                self::assertStringContainsString('cw_0107_stops_channel_warehouse_shows_stock_is_not_0107s', $e->getMessage(), $odd);
            }
            self::assertNull($db->value("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'warehouse' AND column_name = 'kind'"),
                "stopped before anything changed: {$odd}");
            $db->pdo()->exec('ALTER TABLE channel_warehouse ' . (str_contains($odd, 'CONSTRAINT') ? 'DROP CHECK ck_channel_warehouse_shows, ' : '') . 'DROP COLUMN shows_stock');
        }
        // 0107's own clause, as MySQL keeps it, is the one the file compares (its spaces and quotes aside).
        foreach ($statements as $st) {
            $db->pdo()->exec($st);
        }
        self::assertSame('((shows_stockin(0,1))and((shows_stock=0)or(is_sellable=0)))', (string) $db->value("SELECT REPLACE(REPLACE(check_clause, '`', ''), ' ', '') "
            . "FROM information_schema.check_constraints WHERE constraint_schema = DATABASE() AND constraint_name = 'ck_channel_warehouse_shows'"));
    }
}
