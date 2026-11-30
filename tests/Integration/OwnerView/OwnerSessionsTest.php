<?php

declare(strict_types=1);

namespace CW\Tests\Integration\OwnerView;

use CW\Auth\Sessions;
use CW\Caller;
use CW\Staff\StaffAdmin;
use CW\Tests\Support\KernelBrowser;
use CW\Tests\Support\OwnerViewTestCase;
use CW\Ui\Words;

/**
 * CW-1198 (0088; docs/decisions.md OV4, OV6; PLAN 2.7, 7.3 T17, T18): entering AND leaving the business owner's job end every session of the
 * person in the job change's own transaction (an owner session past its own limits never comes alive under the longer global ones); his
 * password change ends in the sign-in page with no session; his session lives within the job's own limits (the stricter of the job's and the
 * global ones): live one second before each limit, ended one second after; the cookie lives as long as his absolute limit; a person without
 * the job keeps the global limits.
 */
final class OwnerSessionsTest extends OwnerViewTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Production's global limits (30 days away, 90 days in all) and the job's own (a day, a week: the owner's Q4).
        self::setting('session.idle_minutes', '43200');
        self::setting('session.absolute_hours', '2160');
        self::setting('session.owner_idle_minutes', '1440');
        self::setting('session.owner_absolute_hours', '168');
    }

    /** The browser's session as if signed in $ageSeconds ago and last seen $idleSeconds ago, then the next page. */
    private function after(KernelBrowser $web, int $idleSeconds, int $ageSeconds, string $path = '/ui/profit/dashboard'): \CW\Tests\Support\UiResponse
    {
        $id = hash('sha256', (string) ($web->cookies['cw_session'] ?? self::fail('no session')));
        self::$db->exec('UPDATE staff_session SET last_seen_at = NOW(6) - INTERVAL ? SECOND, created_at = NOW(6) - INTERVAL ? SECOND WHERE id = ?',
            [$idleSeconds, $ageSeconds, $id]);
        return $web->get($path);
    }

    public function testTheJobsOwnLimitsAtBothBoundariesAndTheCookie(): void
    {
        $owner = $this->ownerUser();
        $web = $this->browser();
        $form = $web->get('/ui/login')->form('/ui/login');
        self::$db->exec('UPDATE staff_user SET totp_last_step = NULL WHERE id = ?', [$owner['id']]);
        $in = $web->post('/ui/login', ['csrf' => $form['csrf'], 'email' => $owner['email'], 'password' => $owner['password'], 'code' => self::code($owner['secret'])]);
        self::assertSame(303, $in->status, $in->describe());
        self::assertStringContainsString('Max-Age=' . (168 * 3600), (string) $in->setCookie('cw_session'), 'the cookie lives a week, not 90 days');
        self::assertSame(200, $this->after($web, 86_400 - 5, 3600)->status, 'live a moment before a day away');
        self::assertSame(200, $this->after($web, 60, 604_800 - 5)->status, 'live a moment before a week old');
        $r = $this->after($web, 86_400 + 5, 3600);
        self::assertSame(303, $r->status, 'ended a moment after a day away');
        self::assertStringStartsWith('/ui/login', (string) $r->location());
        $web2 = $this->signIn($owner);
        self::assertSame(303, $this->after($web2, 60, 604_800 + 5)->status, 'ended a moment after a week old');
        // A person without the job: the global limits, unchanged.
        $fin = $this->uiUser('finance');
        $webF = $this->signIn($fin);
        self::assertSame(200, $this->after($webF, 2 * 86_400, 10 * 86_400, '/ui/profit')->status, 'Finance: two days away and ten days old is still live');
        self::assertSame(['idle' => 43200 * 60, 'absolute' => 2160 * 3600, 'owner_idle' => 86_400, 'owner_absolute' => 604_800], (new Sessions(self::$db))->limits());
        // The stricter one wins: a global limit shorter than the job's.
        self::setting('session.idle_minutes', '60');
        self::assertSame(3600, (new Sessions(self::$db))->limits()['owner_idle']);
    }

    public function testEnteringAndLeavingTheJobEndEverySessionAndAnOldOneNeverRevives(): void
    {
        self::switchOwner(true);
        $fin = $this->uiUser('finance');
        $webF = $this->signIn($fin);
        $manager = $this->uiUser('people_manager');
        // Entering: every session made under the other jobs ends, in the change's transaction.
        $r = (new StaffAdmin(self::$db))->setRoles(Caller::staff($manager['id']), $fin['id'], ['owner_view'], ['finance']);
        self::assertSame('changed', $r['result']);
        self::assertSame(0, self::liveSessions($fin['id']), 'entering the job ended every session');
        self::assertSame(303, $webF->get('/ui/profit')->status);
        // An owner session past its own idle limit (2 days) but within the global one (30 days), not yet seen again...
        $webO = $this->signIn($fin);
        $sid = hash('sha256', (string) $webO->cookies['cw_session']);
        self::$db->exec('UPDATE staff_session SET last_seen_at = NOW(6) - INTERVAL 2 DAY WHERE id = ?', [$sid]);
        // ... leaving the job ends it in the change's transaction: it never comes alive under the global limits.
        (new StaffAdmin(self::$db))->setRoles(Caller::staff($manager['id']), $fin['id'], ['finance'], ['owner_view']);
        self::assertSame(1, (int) self::$db->value('SELECT revoked FROM staff_session WHERE id = ?', [$sid]), 'leaving the job ended it');
        self::assertSame(303, $webO->get('/ui/profit')->status, 'the old owner session does not revive as Finance');
        $audit = self::$db->value("SELECT CAST(detail AS CHAR) FROM audit_log WHERE action = 'staff.roles' AND entity_id = ? ORDER BY id DESC LIMIT 1", [(string) $fin['id']]);
        self::assertStringContainsString('sessions_ended', (string) $audit);
    }

    public function testHisPasswordChangeEndsInTheSignInPageWithNoSession(): void
    {
        $owner = $this->ownerUser();
        $web = $this->signIn($owner);
        $page = $web->get('/ui/password');
        self::assertSame(200, $page->status, $page->describe());
        $form = $page->form('/ui/password');
        $new = 'a-new-password-' . bin2hex(random_bytes(4));
        $r = $web->post('/ui/password', ['csrf' => $form['csrf'], 'current' => $owner['password'], 'new' => $new, 'again' => $new]);
        self::assertSame(303, $r->status, $r->describe());
        self::assertSame('/ui/login?why=password_changed', $r->location());
        self::assertSame(0, self::liveSessions($owner['id']), 'no session: he signs in again with the new password and a code');
        $login = $web->follow($r);
        self::assertStringContainsString(Words::SIGN_IN['changed_sign_in'], $login->text());
        // Another person's password change keeps them signed in (as before).
        $fin = $this->uiUser('finance');
        $webF = $this->signIn($fin);
        $f = $webF->get('/ui/password')->form('/ui/password');
        $rf = $webF->post('/ui/password', ['csrf' => $f['csrf'], 'current' => $fin['password'], 'new' => $new, 'again' => $new]);
        self::assertSame('/ui/?notice=password_changed', $rf->location());
        self::assertSame(1, self::liveSessions($fin['id']));
    }
}
