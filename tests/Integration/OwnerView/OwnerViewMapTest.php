<?php

declare(strict_types=1);

namespace CW\Tests\Integration\OwnerView;

use CW\Admin\RolePermissions;
use CW\Auth\Permissions;
use CW\Auth\RoleMap;
use CW\Caller;
use CW\CwException;
use CW\Db;
use CW\Invariants;
use CW\Staff\StaffAdmin;
use CW\Tests\Support\OwnerViewTestCase;
use CW\Tests\Support\TestDb;
use CW\Ui\Words;

/**
 * CW-1198 (0088; docs/decisions.md OV2-OV5; PLAN 7.3 T2, T3, T4, T12): the business owner's job holds exactly its three permissions with the
 * code's map and with production's stored rows, and none while its switch is off or missing; the Roles page and a stored row cannot give it a
 * fourth nor take profit.view from it; it is held alone on every path that writes jobs, a mixed set opens nothing and the invariants report it;
 * it is given only while its switch is on (a change of the switch waits for a grant in flight); the words name it.
 */
final class OwnerViewMapTest extends OwnerViewTestCase
{
    public function testExactlyTheThreeWithTheCodesMapAndProductionsRowsAndNoneWhileOff(): void
    {
        Permissions::useStored(null);
        Permissions::useLimited(true);
        self::assertSame(self::THREE, Permissions::permissionsOf(['owner_view']), 'the code\'s map');
        Permissions::useLimited(false);
        self::assertSame([], Permissions::permissionsOf(['owner_view']), 'the switch off: nothing');
        self::productionRows();
        self::switchOwner(true);
        RoleMap::load(self::$db);
        self::assertSame(self::THREE, Permissions::permissionsOf(['owner_view']), 'production\'s stored rows (profit.view = finance): added on the read');
        self::assertSame(['catalogue.view', 'reference.view', 'profit.view', 'delivery.view', 'expenses.view', 'papers.view'], Permissions::permissionsOf(['finance']),
            'Finance as before, and the scans');
        self::switchOwner(false);
        RoleMap::load(self::$db);
        self::assertSame([], Permissions::permissionsOf(['owner_view']), 'off: the job holds nothing');
        self::$db->exec("UPDATE app_setting SET value_json = CAST('\"yes\"' AS JSON) WHERE setting_key = 'staff.owner_view'");
        RoleMap::load(self::$db);
        self::assertSame([], Permissions::permissionsOf(['owner_view']), 'anything but "on": off');
        self::$db->exec("UPDATE app_setting SET setting_key = 'staff.owner_view.missing' WHERE setting_key = 'staff.owner_view'");
        try {
            RoleMap::load(self::$db);
            self::assertSame([], Permissions::permissionsOf(['owner_view']), 'missing: off');
        } finally {
            self::$db->exec("UPDATE app_setting SET setting_key = 'staff.owner_view' WHERE setting_key = 'staff.owner_view.missing'");
        }
        self::assertFalse(Permissions::can(['owner_view'], 'catalogue.view'), 'no Home, items, stock');
        self::assertFalse(Permissions::can(['owner_view'], 'reference.view'), 'no settings pages');
        self::assertFalse(Permissions::can(['owner_view'], 'papers.view'), 'no scans, no deleted records (Q1)');
    }

    public function testTheRolesPageAndAStoredRowCannotChangeTheThree(): void
    {
        self::switchOwner(true);
        // A stored row naming the job on every-job permissions and on a write: dropped on the read.
        self::overbroadRows();
        RoleMap::load(self::$db);
        self::assertSame(self::THREE, Permissions::permissionsOf(['owner_view']));
        foreach (['purchasing.view', 'reports.view', 'sales.view', 'expenses.edit', 'audit.view'] as $perm) {
            self::assertNotContains('owner_view', Permissions::sanitise($perm, [...Permissions::defaults()[$perm], 'owner_view']), $perm);
        }
        // The Roles page: never a fourth (owner_view_job), never profit.view taken from it (required), never only the limited jobs (no_holders).
        self::assertContains('owner_view_job', Permissions::problems('reports.view', ['warehouse', 'owner_view']));
        self::assertContains('required', Permissions::problems('profit.view', ['finance']));
        self::assertContains('no_holders', Permissions::problems('profit.view', ['owner_view']));
        self::assertSame([], Permissions::problems('profit.view', ['finance', 'owner_view']));
        self::assertSame(['locked'], Permissions::problems('papers.view', ['finance', 'expenses', 'owner_view']));
        $boss = $this->uiUser('reviewer');
        try {
            RolePermissions::change(self::$db, Caller::staff($boss['id']), 'profit.view', ['owner_view'], 'only the owner job');
            self::fail('profit.view saved with only the limited job');
        } catch (CwException $e) {
            self::assertSame('no_holders', $e->errorCode);
        }
        try {
            RolePermissions::change(self::$db, Caller::staff($boss['id']), 'profit.view', ['finance'], 'take it from the owner job');
            self::fail('profit.view taken from the owner job');
        } catch (CwException $e) {
            self::assertSame('required_job', $e->errorCode);
        }
        // The Roles page shows the owner box off on another task, with its reason.
        $web = $this->signIn($boss);
        $page = $web->get('/ui/reference/access', ['perm' => 'reports.view']);
        self::assertSame(200, $page->status, $page->describe());
        self::assertStringContainsString(Words::ROLES_EDIT['owner_never'], $page->text());
    }

    public function testHeldAloneOnEveryPathAndAMixedSetOpensNothing(): void
    {
        self::switchOwner(true);
        foreach ([['owner_view', 'finance'], ['owner_view', 'viewer'], ['owner_view', 'admin']] as $set) {
            try {
                Permissions::checkRoleSet($set);
                self::fail(implode('+', $set) . ' accepted');
            } catch (CwException $e) {
                self::assertSame('role_conflict', $e->errorCode);
                if (!in_array('admin', $set, true)) {
                    self::assertSame('owner_view', $e->detail['limited'] ?? null, 'the owner job\'s own refusal');
                }
            }
        }
        $fin = $this->uiUser('finance');
        $admin = new StaffAdmin(self::$db);
        foreach ([['owner_view', 'finance'], ['owner_view']] as $i => $set) {
            try {
                // bin/grant_role.php and bin/reset_staff.php --roles go through setRoles with a server caller: the same rule
                $admin->setRoles(Caller::system('grant_role'), $fin['id'], $set, null, true);
                self::assertSame(1, $i, 'only the job alone is accepted');
            } catch (CwException $e) {
                self::assertSame(0, $i, 'the job with another job is refused: ' . $e->errorCode);
                self::assertSame('role_conflict', $e->errorCode);
            }
        }
        self::assertSame(['owner_view'], \CW\Staff\StaffRoles::of(self::$db, $fin['id']));
        // A mixed set forced by SQL opens NOTHING, and the invariants report it.
        self::$db->exec("INSERT INTO staff_role (staff_user_id, role) VALUES (?, 'viewer')", [$fin['id']]);
        RoleMap::load(self::$db);
        $roles = \CW\Staff\StaffRoles::of(self::$db, $fin['id']);
        self::assertSame([], Permissions::permissionsOf($roles), 'the mixed set opens nothing');
        self::assertTrue(Permissions::mixedLimited($roles));
        self::assertNotSame([], array_filter(Invariants::check(self::$db), static fn (string $v): bool => str_contains($v, 'limited job with other jobs')));
        self::$db->exec("UPDATE staff_role SET revoked_at = NOW(6) WHERE staff_user_id = ? AND role = 'viewer' AND revoked_at IS NULL", [$fin['id']]);
        self::assertSame([], array_values(array_filter(Invariants::check(self::$db), static fn (string $v): bool => str_contains($v, 'limited job'))), 'put right: clean');
    }

    public function testGivenOnlyWhileTheSwitchIsOnAndASwitchChangeWaitsForAGrantInFlight(): void
    {
        self::switchOwner(false);
        $fin = $this->uiUser('finance');
        try {
            (new StaffAdmin(self::$db))->setRoles(Caller::system('grant_role'), $fin['id'], ['owner_view'], null, true);
            self::fail('given while off');
        } catch (CwException $e) {
            self::assertSame('owner_view_off', $e->errorCode);
        }
        self::assertSame(['finance'], \CW\Staff\StaffRoles::of(self::$db, $fin['id']));
        self::switchOwner(true);
        // A grant in flight holds the switch's row FOR SHARE: a change of the switch (FOR UPDATE, as Settings::set) waits for it.
        $a = Db::connect(TestDb::config()->dbApp()->withDatabase(TestDb::name()));
        $b = Db::connect(TestDb::config()->dbApp()->withDatabase(TestDb::name()));
        $a->pdo()->beginTransaction();
        try {
            StaffAdmin::limitedSwitch($a, ['owner_view']);
            $b->pdo()->exec('SET SESSION innodb_lock_wait_timeout = 1');
            $waited = false;
            try {
                $b->value("SELECT setting_key FROM app_setting WHERE setting_key = 'staff.owner_view' FOR UPDATE");
            } catch (\PDOException $e) {
                $waited = str_contains($e->getMessage(), '1205') || str_contains($e->getMessage(), 'Lock wait timeout');
            }
            self::assertTrue($waited, 'the switch\'s change waits for the grant in flight');
        } finally {
            $a->pdo()->rollBack();
        }
    }

    public function testTheWordsNameTheJobAndEveryoneWithAJobStillReadsSo(): void
    {
        self::assertSame('everyone with a job', Words::whoCan('catalogue.view'), 'every job but the limited one reads as before');
        self::assertSame('everyone with a job', Words::whoCan('reference.view'));
        foreach (['ROLE', 'ROLE_PLURAL', 'ROLE_HELP'] as $list) {
            self::assertArrayHasKey('owner_view', constant(Words::class . '::' . $list), $list);
        }
        self::assertContains('owner_view', Words::JOB_ORDER);
        self::assertArrayHasKey('papers.view', Words::PERMISSION);
        self::assertSame('Business owner (view only)', Words::ROLE['owner_view']);
        self::assertSame('Dashboard', Words::MENU['profit_dashboard']);
    }
}
