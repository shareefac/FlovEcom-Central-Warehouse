<?php

declare(strict_types=1);

namespace CW\Tests\Integration\OwnerView;

use CW\Caller;
use CW\CwException;
use CW\Staff\RoleRequests;
use CW\Staff\StaffAdmin;
use CW\Staff\StaffRoles;
use CW\Tests\Support\OwnerViewTestCase;

/**
 * CW-1198, the Codex review of stage A (codex_stageA.txt): the High and the three Mediums, each shown failing first on 4daf1584.
 *  H1  a password rotation made a session WITH the proof of a code (code_at) though no code was checked: a role restore then opened Profit;
 *  M2  an owner session past the job's own idle limit came alive under the global limits when the account's former job was restored;
 *  M3  the undo could not take away a sole owner_view grant (setRoles refuses an empty set): an audited operation ends it in one transaction;
 *  M4  a restored role request could grant owner_view through a reviewer's approval, racing the switch: such a request is refused.
 */
final class OwnerReviewFixesTest extends OwnerViewTestCase
{
    public function testH1APasswordRotationNeverRecordsTheProofOfACode(): void
    {
        self::switchOwner(true);
        self::codeOff('+1 day');
        $viewer = $this->uiUser('viewer');
        $web = $this->browser();
        self::assertSame(303, $this->signInWithoutCode($viewer, $web)->status, 'a Viewer signs in without the code while it is switched off');
        // The password changed on the password page: the session is replaced, still without any code checked.
        $form = $web->get('/ui/password')->form('/ui/password');
        $new = 'rotated-password-' . bin2hex(random_bytes(4));
        $r = $web->post('/ui/password', ['csrf' => $form['csrf'], 'current' => $viewer['password'], 'new' => $new, 'again' => $new]);
        self::assertSame(303, $r->status, $r->describe());
        $sid = hash('sha256', (string) $web->cookies['cw_session']);
        self::assertNull(self::$db->value('SELECT code_at FROM staff_session WHERE id = ?', [$sid]), 'no code was checked: no proof recorded');
        // A role-only restore gives the job: the rotated session opens no owner page.
        self::grantBySql($viewer['id'], true);
        $page = $web->get('/ui/profit/dashboard');
        self::assertSame(303, $page->status, 'the rotated session opens no owner page: ' . $page->describe());
        self::assertSame(1, (int) self::$db->value('SELECT revoked FROM staff_session WHERE id = ?', [$sid]));
    }

    public function testM2AnExpiredOwnerSessionNeverRevivesWhenTheFormerJobIsRestored(): void
    {
        self::setting('session.idle_minutes', '43200');
        self::setting('session.absolute_hours', '2160');
        $owner = $this->ownerUser();
        $web = $this->signIn($owner);
        $sid = hash('sha256', (string) $web->cookies['cw_session']);
        // Past the job's own idle limit (a day) but within the global one (30 days), and not presented since.
        self::$db->exec('UPDATE staff_session SET last_seen_at = NOW(6) - INTERVAL 2 DAY WHERE id = ?', [$sid]);
        // A role-only restore: owner_view revoked by SQL, the former Finance grant back.
        self::$db->exec("UPDATE staff_role SET revoked_at = NOW(6) WHERE staff_user_id = ? AND revoked_at IS NULL", [$owner['id']]);
        self::$db->exec("INSERT INTO staff_role (staff_user_id, role) VALUES (?, 'finance')", [$owner['id']]);
        $page = $web->get('/ui/profit');
        self::assertSame(303, $page->status, 'the expired owner session does not open Finance\'s pages: ' . $page->describe());
        self::assertSame(1, (int) self::$db->value('SELECT revoked FROM staff_session WHERE id = ?', [$sid]));
        // And the other way: a session made for Finance never becomes an owner session by a restore (whatever its proof).
        $fin = $this->uiUser('finance');
        $webF = $this->signIn($fin);
        self::grantBySql($fin['id'], true);
        self::assertSame(303, $webF->get('/ui/profit/dashboard')->status, 'a session issued for another job ends when the owner job arrives');
    }

    public function testM3TheUndoEndsASoleOwnerGrantInOneAuditedTransaction(): void
    {
        $owner = $this->ownerUser();
        $this->signIn($owner);
        self::assertSame(1, self::liveSessions($owner['id']));
        self::switchOwner(false); // the undo's first step
        $done = false;
        if (method_exists(StaffAdmin::class, 'endLimitedJob')) {
            $r = (new StaffAdmin(self::$db))->endLimitedJob(Caller::system('owner_view_undo'), $owner['id'], 'CW-1198 undo test');
            self::assertSame('ended', $r['result']);
            $done = true;
        } else {
            // What the plan's undo had: switch the account off, then take the grant away (setRoles refuses an empty set).
            $admin = new StaffAdmin(self::$db);
            $admin->setActive(Caller::system('owner_view_undo'), $owner['id'], false);
            try {
                $admin->setRoles(Caller::system('owner_view_undo'), $owner['id'], [], null);
            } catch (CwException) {
            }
        }
        self::assertTrue($done, 'an audited undo operation exists');
        self::assertSame([], StaffRoles::of(self::$db, $owner['id']), 'zero live grants');
        self::assertSame(0, (int) self::$db->value('SELECT is_active FROM staff_user WHERE id = ?', [$owner['id']]), 'the account is switched off');
        self::assertSame(0, self::liveSessions($owner['id']), 'every session ended');
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'staff.owner_view_end' AND entity_id = ?", [(string) $owner['id']]));
        // A second run finds nothing to do.
        self::assertSame('none', (new StaffAdmin(self::$db))->endLimitedJob(Caller::system('owner_view_undo'), $owner['id'], 'again')['result']);
    }

    public function testM4ARoleRequestNeverGrantsTheOwnerJob(): void
    {
        self::switchOwner(true);
        $viewer = $this->uiUser('viewer');
        $asker = $this->uiUser('people_manager');
        $reviewer = $this->uiUser('reviewer');
        // A request restored from old rows (SQL): Viewer -> owner_view, waiting for a reviewer.
        $id = (int) self::$db->insert("INSERT INTO staff_role_request (staff_user_id, roles_before, roles_after, guarded, requested_by, requested_actor) "
            . "VALUES (?, CAST('[\"viewer\"]' AS JSON), CAST('[\"owner_view\"]' AS JSON), CAST('[]' AS JSON), ?, ?)", [$viewer['id'], $asker['id'], 'staff:' . $asker['id']]);
        try {
            (new RoleRequests(self::$db))->decide(Caller::staff($reviewer['id']), $id, true, null);
        } catch (CwException $e) {
            self::assertSame('owner_view_request', $e->errorCode);
        }
        self::assertNotContains('owner_view', StaffRoles::of(self::$db, $viewer['id']), 'a role request never grants the owner job (it needs no approval)');
        self::assertSame(['viewer'], StaffRoles::of(self::$db, $viewer['id']));
    }
}
