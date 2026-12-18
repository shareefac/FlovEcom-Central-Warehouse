<?php

declare(strict_types=1);

namespace CW\Tests\Integration\OwnerView;

use CW\Db;
use CW\Tests\Support\KernelBrowser;
use CW\Tests\Support\OwnerViewTestCase;
use CW\Tests\Support\RecordingStatement;
use CW\Tests\Support\TestDb;
use CW\Ui\Kernel;

/**
 * CW-1198, the Codex review of the plan, round 1, HIGH 1 (PLAN 7.3 T6): Home is open to every signed-in person; for a person with no Home (the
 * business owner's job) BOTH Home addresses answer 303 to the Dashboard, decided as the handler's FIRST statement: none of Home's reads
 * (HomeCounts, HomeTasks, DashboardTiles, the Stores card, the Today card) runs. Every statement of the request is recorded and must be one of
 * the kernel's own (the session, the permission map and its switch, the session limits).
 */
final class OwnerHomeTest extends OwnerViewTestCase
{
    /** The kernel's own statements of a signed-in request (Ui\Kernel::dispatch, Auth\Sessions::resolve, Auth\RoleMap::load): nothing else. */
    private const KERNEL_SQL = [
        'SELECT permission, roles FROM role_permission',
        "SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = ? AND value_type = 'string'",
        // CW-1279 (BW22): each limited job's switch, read together with the map (RoleMap::switches)
        "SELECT setting_key, CAST(value_json AS CHAR) AS v FROM app_setting WHERE value_type = 'string' AND setting_key IN",
        "SELECT setting_key, CAST(value_json AS CHAR) AS v FROM app_setting WHERE value_type = 'int' AND setting_key IN",
        'SELECT s.staff_user_id, s.revoked, s.for_limited, u.email, u.display_name, u.is_active, u.password_must_change',
        'UPDATE staff_session SET last_seen_at = NOW(6) WHERE id = ? AND revoked = 0',
    ];

    public function testBothHomeAddressesRedirectBeforeAnyHomeRead(): void
    {
        $owner = $this->ownerUser();
        $signedIn = $this->signIn($owner);
        $db = Db::connect(TestDb::config()->dbApp()->withDatabase(TestDb::name()));
        $db->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class, []]);
        $key = self::$uiKey;
        $web = new KernelBrowser(new Kernel(static fn (): Db => $db, static fn (): string => $key, static function (string $m): void {
        }, fn (Db $d): array => $this->handlers($d)));
        $web->cookies = $signedIn->cookies;
        foreach (['/ui', '/ui/'] as $path) {
            RecordingStatement::$sql = [];
            $r = $web->get($path);
            self::assertSame(303, $r->status, "{$path}: " . $r->describe());
            self::assertSame('/ui/profit/dashboard', $r->location(), $path);
            $other = array_values(array_filter(RecordingStatement::$sql, static function (string $sql): bool {
                foreach (self::KERNEL_SQL as $prefix) {
                    if (str_starts_with(ltrim($sql), $prefix)) {
                        return false;
                    }
                }
                return true;
            }));
            self::assertSame([], $other, "{$path}: none of Home's reads ran");
        }
        // The sign-in lands there too (Home sends him on), and the page is his.
        $page = $signedIn->follow($signedIn->get('/ui/'));
        self::assertSame(200, $page->status, $page->describe() . ' ' . implode(' | ', self::$log));
    }
}
