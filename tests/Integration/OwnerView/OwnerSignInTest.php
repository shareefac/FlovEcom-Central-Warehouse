<?php

declare(strict_types=1);

namespace CW\Tests\Integration\OwnerView;

use CW\Tests\Support\HookedStatement;
use CW\Tests\Support\OwnerViewTestCase;
use CW\Ui\Words;

/**
 * CW-1198, the Codex review of the plan, round 1, HIGH 2 (PLAN 7.3 T17): while 2-step is switched off for everyone (auth.totp_off_until ahead)
 * a password alone made a full session. For a holder of the business owner's job it never does: not at the first look, and not under the
 * account's row lock when the job is given between the two (by SQL, as a restore). Everyone else still signs in without the code.
 */
final class OwnerSignInTest extends OwnerViewTestCase
{
    public function testAPasswordAloneNeverMakesAnOwnerSession(): void
    {
        self::codeOff('+1 day');
        $owner = $this->ownerUser();
        // The first look: the password alone gives no session, and the form shows the code box again with its line.
        $r = $this->loginService()->attempt($owner['email'], $owner['password'], '', '198.51.100.7', 'test-agent', null);
        self::assertNotSame('ok', $r['status'], 'a password alone never signs the business owner in');
        self::assertNull($r['token']);
        self::assertSame(0, self::liveSessions($owner['id']), 'no session was made');
        $web = $this->browser();
        $page = $this->signInWithoutCode($owner, $web);
        self::assertSame(401, $page->status, $page->describe());
        self::assertArrayNotHasKey('cw_session', $web->cookies);
        self::assertArrayHasKey('code', $page->form('/ui/login'), 'the code box is back for this account');
        self::assertStringContainsString(Words::SIGN_IN['code_always'], $page->text());
        self::assertSame(0, self::liveSessions($owner['id']));
        // With the code it signs in, and the session carries the proof that a code was checked.
        $in = $this->signIn($owner);
        $sid = hash('sha256', (string) $in->cookies['cw_session']);
        self::assertNotNull(self::$db->value('SELECT code_at FROM staff_session WHERE id = ?', [$sid]), 'a code was checked for this session');

        // Under the lock: a Finance person signs in with the password alone; the job arrives between the first look and the account's row lock.
        $fin = $this->uiUser('finance');
        HookedStatement::$before['SELECT password_hash, totp_secret_enc, totp_state, is_active FROM staff_user WHERE id = ? FOR UPDATE'] = static function () use ($fin): void {
            self::grantBySql($fin['id'], true);
        };
        $locked = $this->loginService(self::hookedDb())->attempt($fin['email'], $fin['password'], '', '198.51.100.8', 'test-agent', null);
        self::assertSame([], HookedStatement::$before, 'the job was given between the first look and the lock');
        self::assertNotSame('ok', $locked['status'], 'the job given meanwhile: no session without the code');
        self::assertNull($locked['token']);
        self::assertSame(0, self::liveSessions($fin['id']), 'no session was made under the lock');

        // Another person still signs in without the code while it is switched off.
        $other = $this->uiUser('finance');
        $ok = $this->loginService()->attempt($other['email'], $other['password'], '', '198.51.100.9', 'test-agent', null);
        self::assertSame('ok', $ok['status'], 'everyone else signs in without the code while it is switched off');
        self::assertSame(1, self::liveSessions($other['id']));
        self::assertNull(self::$db->value('SELECT code_at FROM staff_session WHERE staff_user_id = ? AND revoked = 0', [$other['id']]),
            'a password-only session carries no proof of a code');
    }
}
