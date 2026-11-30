<?php

declare(strict_types=1);

namespace CW\Tests\Integration\OwnerView;

use CW\Admin\RolePermissions;
use CW\Auth\Permissions;
use CW\Auth\RoleMap;
use CW\Caller;
use CW\CwException;
use CW\Tests\Support\OwnerViewTestCase;

/**
 * CW-1198, the Codex review of the plan, round 1, HIGH 1 (PLAN 7.3): a ".view" tick on the Roles page (or a stored row) could have given the
 * business owner's job more than the Profit pages, and a write: the purchase order's live poll writes under purchasing.view, and documents.view
 * opens every document's PDF and the general file address. The job is capped at its three permissions on the grant AND on the read.
 */
final class OwnerViewCapTest extends OwnerViewTestCase
{
    public function testAGrantOutsideTheThreeIsDroppedOnReadAndRefusedOnThePage(): void
    {
        $owner = $this->ownerUser();
        // Stored rows that name the job on purchasing.view and documents.view (as a Roles page tick, or SQL, would write them).
        foreach (['purchasing.view', 'documents.view'] as $perm) {
            $holders = Permissions::defaults()[$perm];
            self::storedRow($perm, implode(',', [...$holders, 'owner_view']));
        }
        RoleMap::load(self::$db);
        self::assertTrue(Permissions::limitedOn(), 'the switch is read on: the job holds its permissions');
        self::assertSame(self::THREE, Permissions::permissionsOf(['owner_view']), 'exactly the three, whatever the stored rows say');
        self::assertFalse(Permissions::can(['owner_view'], 'purchasing.view'));
        self::assertFalse(Permissions::can(['owner_view'], 'documents.view'));

        $web = $this->signIn($owner);
        $token = $web->get('/ui/password')->form('/ui/logout')['csrf'] ?? '';
        self::assertNotSame('', $token);
        $before = self::checksums();
        // The purchase order's live poll (it writes draft_presence), its fragment, a document's PDF, the general file address: all refused.
        foreach ([['POST', '/ui/purchasing/orders/1/live'], ['GET', '/ui/purchasing/orders/1/live/doc'], ['GET', '/ui/documents/1/pdf'], ['GET', '/ui/files/1'],
            ['GET', '/ui/purchasing/orders'], ['GET', '/ui/documents']] as [$method, $path]) {
            $r = $method === 'GET' ? $web->get($path) : $web->post($path, ['csrf' => $token, 'active' => '1']);
            self::assertSame(403, $r->status, "{$method} {$path}: " . $r->describe());
        }
        self::assertSame($before, self::checksums(), 'no row\'s content changed');

        // The Roles page refuses the tick (owner_view_job), a ".view" one too; and the three's holders keep a job outside the limited ones.
        $admin = $this->uiUser('reviewer');
        foreach (['purchasing.view', 'documents.view', 'reports.view'] as $perm) {
            try {
                RolePermissions::change(self::$db, Caller::staff($admin['id']), $perm, [...Permissions::defaults()[$perm], 'owner_view'], 'test of the cap');
                self::fail("{$perm}: the Roles page gave the business owner's job a fourth permission");
            } catch (CwException $e) {
                self::assertSame('owner_view_job', $e->errorCode, $perm);
            }
            self::assertContains('owner_view_job', Permissions::problems($perm, [...Permissions::defaults()[$perm], 'owner_view']), $perm);
        }
    }
}
