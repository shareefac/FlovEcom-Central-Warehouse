<?php

declare(strict_types=1);

namespace CW\Tests\Support;

use CW\Clock;
use CW\CwException;
use CW\Db;

/**
 * Base of the CW-1198 tests (the business owner's view-only job, 0088; docs/decisions.md OV1-): the real /ui kernel (KernelUiTestCase) with
 * the job's switch, the 2-step switch, the session settings and the permission rows a test may change, each put back as it was after the test.
 * Every helper that needs the build says so with an assertion (a test run on the code before it fails on an assertion, never an error).
 */
abstract class OwnerViewTestCase extends KernelUiTestCase
{
    /** The settings a test may change (saved and put back). */
    protected const SETTINGS = ['staff.owner_view', 'auth.totp_off_until', 'session.owner_idle_minutes', 'session.owner_absolute_hours',
        'session.idle_minutes', 'session.absolute_hours', 'profit.shop_choice_minutes', 'reports.sales_max_days'];
    /** The stored permission rows a test may change (saved and put back; a row that was not there is removed again). */
    protected const PERMS = ['profit.view', 'delivery.view', 'expenses.view', 'purchasing.view', 'documents.view', 'staff.manage', 'expenses.edit',
        'papers.view', 'catalogue.view', 'reference.view'];
    /** The owner job's three permissions, in the map's order. */
    protected const THREE = ['profit.view', 'delivery.view', 'expenses.view'];

    /** @var array<string, string> setting => its JSON text as it was */
    private array $savedSettings = [];
    /** @var array<string, ?string> permission => its stored roles as they were (null: no row) */
    private array $savedPerms = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::SETTINGS as $key) {
            $v = self::$db->value('SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = ?', [$key]);
            if ($v !== null) {
                $this->savedSettings[$key] = (string) $v;
            }
        }
        foreach (self::PERMS as $perm) {
            $v = self::$db->value('SELECT roles FROM role_permission WHERE permission = ?', [$perm]);
            $this->savedPerms[$perm] = $v === null ? null : (string) $v;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->savedSettings as $key => $json) {
            self::$db->exec('UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = ?', [$json, $key]);
        }
        foreach ($this->savedPerms as $perm => $roles) {
            if ($roles === null) {
                self::$db->exec('DELETE FROM role_permission WHERE permission = ?', [$perm]);
            } else {
                self::$db->exec("INSERT INTO role_permission (permission, roles, updated_actor) VALUES (?, ?, 'test') ON DUPLICATE KEY UPDATE roles = VALUES(roles)",
                    [$perm, $roles]);
            }
        }
        $this->savedSettings = [];
        $this->savedPerms = [];
        if (property_exists(\CW\Ui\StoreChoice::class, 'clock')) {
            \CW\Ui\StoreChoice::$clock = null;
        }
        HookedStatement::$before = [];
        parent::tearDown();
    }

    /** Stores a setting's JSON text as only the admin login could (no rule checked); the setting must exist (0088 adds four). */
    protected static function setting(string $key, string $json): void
    {
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM app_setting WHERE setting_key = ?', [$key]), "the setting {$key} exists");
        self::$db->exec('UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = ?', [$json, $key]);
    }

    /** The business owner's job switched on or off (staff.owner_view, 0088). */
    protected static function switchOwner(bool $on): void
    {
        self::setting('staff.owner_view', $on ? '"on"' : '"off"');
    }

    /** 2-step switched off for everyone until $modify from now (auth.totp_off_until, a UK time as typed), or back on (null). */
    protected static function codeOff(?string $modify = '+1 day'): void
    {
        $text = $modify === null ? '' : Clock::now()->modify($modify)->setTimezone(new \DateTimeZone('Europe/London'))->format('Y-m-d H:i');
        self::setting('auth.totp_off_until', json_encode($text, JSON_THROW_ON_ERROR));
    }

    /**
     * A person with the business owner's job alone, made as bin/create_staff.php makes people (the switch on first).
     *
     * @return array{id: int, email: string, roles: list<string>, password: string, secret: string}
     */
    protected function ownerUser(): array
    {
        self::switchOwner(true);
        try {
            return $this->uiUser('owner_view');
        } catch (CwException $e) {
            self::fail('the job owner_view can be given (0088): ' . $e->errorCode . ' ' . $e->getMessage());
        }
    }

    /** Gives a person the job by SQL, as a restore of old rows would ($alone: their other live jobs revoked first). */
    protected static function grantBySql(int $staffUserId, bool $alone): void
    {
        if ($alone) {
            self::$db->exec('UPDATE staff_role SET revoked_at = NOW(6) WHERE staff_user_id = ? AND revoked_at IS NULL', [$staffUserId]);
        }
        try {
            self::$db->exec("INSERT INTO staff_role (staff_user_id, role) VALUES (?, 'owner_view')", [$staffUserId]);
        } catch (\PDOException $e) {
            self::fail('staff_role holds the job owner_view (0088): ' . $e->getMessage());
        }
    }

    /** A stored permission row ($roles as the table holds them: comma-separated). */
    protected static function storedRow(string $perm, string $roles): void
    {
        self::$db->exec("INSERT INTO role_permission (permission, roles, updated_actor) VALUES (?, ?, 'test') ON DUPLICATE KEY UPDATE roles = VALUES(roles)",
            [$perm, $roles]);
    }

    /** Production's stored rows of the owner job's three permissions (PLAN 0.4: read 30 Nov 2026). */
    protected static function productionRows(): void
    {
        self::storedRow('profit.view', 'finance');
        self::storedRow('delivery.view', 'finance,delivery_bills');
        self::storedRow('expenses.view', 'finance,expenses');
    }

    /** Stored rows that name the owner job far beyond its three (the Codex review of the plan, H1): it must still hold exactly the three. */
    protected static function overbroadRows(): void
    {
        self::productionRows();
        foreach (['purchasing.view', 'documents.view', 'staff.manage', 'expenses.edit', 'papers.view', 'catalogue.view', 'reference.view'] as $perm) {
            $now = (string) (self::$db->value('SELECT roles FROM role_permission WHERE permission = ?', [$perm]) ?? '');
            $list = $now === '' ? [] : explode(',', $now);
            $holders = \CW\Auth\Permissions::defaults()[$perm] ?? [];
            self::storedRow($perm, implode(',', array_values(array_unique([...$list, ...$holders, 'owner_view']))));
        }
    }

    /** The code's map: no stored row for the owner job's three (a permission without a row reads as the code says). */
    protected static function codeRows(): void
    {
        self::$db->exec("DELETE FROM role_permission WHERE permission IN ('profit.view', 'delivery.view', 'expenses.view')");
    }

    /**
     * A checksum of every business table's CONTENT (CHECKSUM TABLE), but the rows a request is allowed to move: the sessions (last seen), the
     * sign-in attempts and the audit log of a sign-in or sign-out.
     *
     * @return array<string, string>
     */
    protected static function checksums(): array
    {
        $skip = ['staff_session', 'login_attempt', 'audit_log', 'schema_migrations'];
        $tables = array_values(array_filter(array_map('strval', self::$db->column(
            "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME")),
            static fn (string $t): bool => !in_array($t, $skip, true)));
        $out = [];
        foreach (array_chunk($tables, 40) as $chunk) {
            foreach (self::$db->all('CHECKSUM TABLE ' . implode(', ', array_map(static fn (string $t): string => '`' . $t . '`', $chunk))) as $r) {
                $out[(string) $r['Table']] = (string) $r['Checksum'];
            }
        }
        return $out;
    }

    /** The three shops (the Profit pages' and the default shop's), made once: code => id. @return array<string, int> */
    protected static function threeShops(): array
    {
        $out = [];
        foreach (['vapeandgo' => 'Vape and Go', 'electrofag' => 'Electrofag', 'vapebig' => 'Vape Big'] as $code => $name) {
            $id = self::$db->value('SELECT id FROM channel WHERE code = ?', [$code]);
            $out[$code] = $id !== null ? (int) $id : self::$db->insert("INSERT INTO channel (code, name, mode) VALUES (?, ?, 'off')", [$code, $name]);
        }
        return $out;
    }

    /** Live (not revoked) sessions of a person. */
    protected static function liveSessions(int $staffUserId): int
    {
        return (int) self::$db->value('SELECT COUNT(*) FROM staff_session WHERE staff_user_id = ? AND revoked = 0', [$staffUserId]);
    }

    /** Signs in through the real form with the password only (no code field sent: 2-step switched off). Returns the sign-in's answer. */
    protected function signInWithoutCode(array $user, KernelBrowser $web): UiResponse
    {
        $csrf = $web->get('/ui/login')->form('/ui/login')['csrf'] ?? '';
        self::assertNotSame('', $csrf);
        return $web->post('/ui/login', ['csrf' => $csrf, 'email' => $user['email'], 'password' => $user['password']]);
    }

    /** A connection of the app login whose statements a test can step in before (HookedStatement). */
    protected static function hookedDb(): Db
    {
        $db = Db::connect(TestDb::config()->dbApp()->withDatabase(TestDb::name()));
        $db->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [HookedStatement::class, []]);
        return $db;
    }
}
