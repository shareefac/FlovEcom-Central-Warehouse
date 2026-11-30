<?php

declare(strict_types=1);

namespace CW\Tests\Integration\OwnerView;

use CW\Tests\Support\OwnerViewTestCase;

/**
 * CW-1198, the Codex review of the plan, round 2, HIGH 2 (PLAN 7.3 T17): a session made with the password alone (2-step switched off for
 * everyone) BEFORE the job reached the account (a restore of old rows, SQL) still resolved, and a mixed set read as the owner job. The proof
 * that a code was checked lives on the session (staff_session.code_at) and is asked for on every request: such a session resolves to nobody
 * and is revoked; a mixed set opens NEITHER job's pages; after a sign-in with a code the job alone works.
 */
final class OwnerSessionProofTest extends OwnerViewTestCase
{
    public function testASessionWithoutACheckedCodeNeverOpensAnOwnerPage(): void
    {
        self::switchOwner(true);
        self::codeOff('+1 day');
        // 1. A Viewer signs in with the password alone; the job alone is then restored by SQL.
        $viewer = $this->uiUser('viewer');
        $web = $this->browser();
        $in = $this->signInWithoutCode($viewer, $web);
        self::assertSame(303, $in->status, 'a Viewer signs in without the code while it is switched off: ' . $in->describe());
        $sid = hash('sha256', (string) ($web->cookies['cw_session'] ?? self::fail('no session cookie')));
        self::grantBySql($viewer['id'], true);
        $r = $web->get('/ui/profit/dashboard');
        self::assertSame(303, $r->status, 'the old session opens no owner page: ' . $r->describe());
        self::assertStringStartsWith('/ui/login', (string) $r->location());
        self::assertSame(1, (int) self::$db->value('SELECT revoked FROM staff_session WHERE id = ?', [$sid]), 'it was revoked on the spot');

        // 2. Another Viewer signs in with the password alone; the job is restored WITH the Viewer job: the old session resolves to nobody.
        $mixed = $this->uiUser('viewer');
        $web2 = $this->browser();
        self::assertSame(303, $this->signInWithoutCode($mixed, $web2)->status);
        $sid2 = hash('sha256', (string) $web2->cookies['cw_session']);
        self::grantBySql($mixed['id'], false);
        $r2 = $web2->get('/ui/review');
        self::assertSame(303, $r2->status, 'neither job opens on the old session: ' . $r2->describe());
        self::assertSame(1, (int) self::$db->value('SELECT revoked FROM staff_session WHERE id = ?', [$sid2]));

        // 3. Even signed in WITH a code, a mixed set opens neither job's pages.
        self::codeOff(null);
        $web3 = $this->signIn($mixed);
        foreach (['/ui/profit/dashboard', '/ui/profit/real', '/ui/review'] as $path) {
            $p = $web3->get($path);
            self::assertSame(403, $p->status, "the mixed set opens nothing: {$path}: " . $p->describe());
        }

        // 4. The set put right (the job alone) and a sign-in with a code: the job works.
        self::$db->exec("UPDATE staff_role SET revoked_at = NOW(6) WHERE staff_user_id = ? AND revoked_at IS NULL AND role <> 'owner_view'", [$mixed['id']]);
        $web4 = $this->signIn($mixed);
        $ok = $web4->get('/ui/profit/dashboard');
        self::assertSame(200, $ok->status, 'the job alone, signed in with a code: ' . $ok->describe() . ' ' . implode(' | ', self::$log));
    }
}
