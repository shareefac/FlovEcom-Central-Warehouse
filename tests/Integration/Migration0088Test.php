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
 * 0088 (CW-1198, the business owner's view-only job; docs/decisions.md OV1-OV8; PLAN 7.3 T14), applied to a scratch schema at 0087: the ENUM
 * gets owner_view at the END (19 values), staff_user.default_channel_id (NULL, a key to channel) and staff_session.code_at (NULL on every
 * existing session), four settings with their baselines (the job seeded OFF); NO permission row is touched; run twice = once; and stopped after
 * each statement in turn then run again from the start, the same end state.
 */
final class Migration0088Test extends IntegrationTestCase
{
    private const FILE = '0088_owner_view.sql';
    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            MigrationFixture::drop('m88', $this->dir);
        }
    }

    /** @return array{cols: list<string>, fks: list<string>, settings: list<array<string, mixed>>, history: int, perms: list<array<string, mixed>>, enum: string} */
    private static function state(Db $db): array
    {
        return [
            'cols' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', column_name, ':', column_type, ':', is_nullable) FROM information_schema.columns "
                . 'WHERE table_schema = DATABASE() ORDER BY 1')),
            'fks' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', constraint_name) FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() "
                . "AND constraint_type = 'FOREIGN KEY' ORDER BY 1")),
            'settings' => $db->all("SELECT setting_key, value_type, CAST(value_json AS CHAR) AS v, provisional, decision FROM app_setting WHERE setting_key IN "
                . "('staff.owner_view', 'session.owner_idle_minutes', 'session.owner_absolute_hours', 'profit.shop_choice_minutes') ORDER BY setting_key"),
            'history' => (int) $db->value("SELECT COUNT(*) FROM config_change WHERE subject_type = 'setting' AND subject_key IN ('staff.owner_view', "
                . "'session.owner_idle_minutes', 'session.owner_absolute_hours', 'profit.shop_choice_minutes')"),
            'perms' => $db->all('SELECT permission, roles, updated_actor, updated_at FROM role_permission ORDER BY permission'),
            'enum' => (string) $db->value("SELECT column_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'staff_role' AND column_name = 'role'"),
        ];
    }

    public function testTheJobTheTwoColumnsAndTheFourSettingsAndItRunsAgainCleanlyFromAnyStop(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . self::FILE);
        self::assertDoesNotMatchRegularExpression('/\bDELETE\s+FROM\b|\bUPDATE\s+\w+\s+SET\b|\bDROP\s+(TABLE|COLUMN|INDEX)\b|\brole_permission\b/i', $sql,
            'nothing is deleted, changed or dropped, and no permission row is written');
        $files = array_map('basename', glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: []);
        sort($files, SORT_STRING);
        $at = array_search(self::FILE, $files, true);
        self::assertIsInt($at);
        // (0089, CW-1145, comes after it: the newest-migration check moved to Migration0089Test)
        /** @var Db $db */
        [$db, $this->dir] = MigrationFixture::upTo('m88', $files[$at - 1]);
        // A grant of every job and a live session from before the release: their numbers stay, the session keeps code_at NULL.
        $staff = (int) $db->insert("INSERT INTO staff_user (username, display_name, email, password_hash, is_active) VALUES ('m88', 'M88', 'm88@test.example', 'x', 1)");
        $db->exec("INSERT INTO staff_role (staff_user_id, role) VALUES (?, 'expenses')", [$staff]);
        $db->exec('INSERT INTO staff_session (id, staff_user_id, mfa_at, ip) VALUES (?, ?, NOW(6), ?)', [str_repeat('a', 64), $staff, '198.51.100.1']);
        $before = self::state($db);
        $roleNumber = (int) $db->value('SELECT role + 0 FROM staff_role WHERE staff_user_id = ?', [$staff]);

        self::assertSame([self::FILE], MigrationFixture::migrateRest($db, $this->dir, self::FILE));
        $after = self::state($db);
        self::assertSame("enum('" . implode("','", array_slice(Permissions::ROLES, 0, 19)) . "')", $after['enum'], 'the 19 jobs, owner_view last (0107 adds one after it)');
        self::assertSame($roleNumber, (int) $db->value('SELECT role + 0 FROM staff_role WHERE staff_user_id = ?', [$staff]), 'a stored grant keeps its number');
        self::assertSame(['staff_session.code_at:datetime(6):YES', 'staff_session.for_limited:tinyint(1):NO', 'staff_session.pick_ms:bigint unsigned:YES',
            'staff_user.default_channel_id:smallint unsigned:YES'],
            array_values(array_filter(array_diff($after['cols'], $before['cols']), static fn (string $c): bool => !str_starts_with($c, 'staff_role.role:')
                && !str_starts_with($c, 'owner_day_'))),
            'four new columns (and the ENUM\'s type changed)');
        // the Dashboard's daily facts (OV17): two new tables and their lock rows' (D1), empty
        self::assertSame(['owner_day_fact', 'owner_day_lock', 'owner_day_way'], array_map('strval', $db->column("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() "
            . "AND table_name LIKE 'owner\\_day\\_%' ORDER BY 1")));
        self::assertSame(0, (int) $db->value('SELECT COUNT(*) FROM owner_day_fact') + (int) $db->value('SELECT COUNT(*) FROM owner_day_way')
            + (int) $db->value('SELECT COUNT(*) FROM owner_day_lock'));
        self::assertSame(0, (int) $db->value('SELECT for_limited FROM staff_session WHERE staff_user_id = ?', [$staff]), 'an existing session was not issued for a limited job');
        self::assertContains('staff_user.fk_staff_user_default_channel', $after['fks']);
        self::assertNull($db->value('SELECT code_at FROM staff_session WHERE staff_user_id = ?', [$staff]), 'an existing session has no proof of a code');
        self::assertNull($db->value('SELECT default_channel_id FROM staff_user WHERE id = ?', [$staff]), 'nobody has a shop shown first');
        self::assertSame($before['perms'], $after['perms'], 'no role_permission row touched');
        $s = new Settings($db);
        self::assertSame(['off', 1440, 168, 30], array_map(static fn (string $k): mixed => $s->get($k),
            ['staff.owner_view', 'session.owner_idle_minutes', 'session.owner_absolute_hours', 'profit.shop_choice_minutes']), 'seeded: the job off');
        self::assertSame(4, $after['history'], 'each setting with its baseline');
        self::assertSame([], ConfigInvariants::check($db), 'the new settings have their history');
        self::assertSame(0, (int) $db->value("SELECT COUNT(*) FROM staff_role WHERE role = 'owner_view'"), 'nobody is given the job');

        // Run twice = once.
        $statements = SqlSplitter::split($sql);
        foreach ($statements as $st) {
            $db->pdo()->exec($st);
        }
        self::assertSame($after, self::state($db), 'every statement again changes nothing');

        // Stopped after each statement in turn, then run again from the start: the same end state. (Back to 0087's shape for each stop.)
        for ($stop = 0; $stop < count($statements); $stop++) {
            $db->exec("SET @cw_reset = (SELECT IF(COUNT(*) = 1, 'ALTER TABLE staff_user DROP FOREIGN KEY fk_staff_user_default_channel', 'DO 0') FROM information_schema.table_constraints "
                . "WHERE constraint_schema = DATABASE() AND table_name = 'staff_user' AND constraint_name = 'fk_staff_user_default_channel')");
            $db->pdo()->exec('PREPARE cw_r FROM @cw_reset');
            $db->pdo()->exec('EXECUTE cw_r');
            $db->pdo()->exec('DEALLOCATE PREPARE cw_r');
            // COPY: dropping and adding INSTANT columns again and again would reach InnoDB's row-version limit (64) on the scratch table
            $db->pdo()->exec('ALTER TABLE staff_user DROP COLUMN default_channel_id, ALGORITHM = COPY');
            $db->pdo()->exec('ALTER TABLE staff_session DROP COLUMN code_at, DROP COLUMN for_limited, DROP COLUMN pick_ms, ALGORITHM = COPY');
            // the Dashboard's daily facts (OV17): three tables of their own
            $db->pdo()->exec('DROP TABLE IF EXISTS owner_day_way, owner_day_fact, owner_day_lock');
            $db->exec("DELETE FROM config_change WHERE subject_type = 'setting' AND subject_key IN ('staff.owner_view', 'session.owner_idle_minutes', "
                . "'session.owner_absolute_hours', 'profit.shop_choice_minutes')");
            $db->exec("DELETE FROM app_setting WHERE setting_key IN ('staff.owner_view', 'session.owner_idle_minutes', 'session.owner_absolute_hours', 'profit.shop_choice_minutes')");
            for ($i = 0; $i <= $stop; $i++) {
                $db->pdo()->exec($statements[$i]);
            }
            foreach ($statements as $st) {
                $db->pdo()->exec($st);
            }
            self::assertSame($after['cols'], self::state($db)['cols'], "stopped after statement {$stop}: the same columns");
            self::assertSame($after['fks'], self::state($db)['fks'], "stopped after statement {$stop}: the same keys");
            self::assertSame($after['history'], self::state($db)['history'], "stopped after statement {$stop}: each setting with ONE baseline");
            self::assertSame(array_map(static fn (array $r): array => array_diff_key($r, ['updated_at' => 1]), $after['settings']),
                array_map(static fn (array $r): array => array_diff_key($r, ['updated_at' => 1]), self::state($db)['settings']), "stopped after statement {$stop}");
            self::assertSame($after['enum'], self::state($db)['enum']);
            self::assertSame($before['perms'], self::state($db)['perms']);
        }
    }
}
