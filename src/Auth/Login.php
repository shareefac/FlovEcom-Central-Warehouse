<?php

declare(strict_types=1);

namespace CW\Auth;

use CW\Audit;
use CW\Caller;
use CW\CwException;
use CW\Db;
use CW\Staff\SecretBox;
use CW\Staff\Totp;

/**
 * The staff sign-in (plan §11): e-mail + password + a 6-digit TOTP code, all three in one step, so a
 * wrong answer never says which factor failed (nor whether the account exists).
 *
 *   1. throttle: refused while the account has 10 (or the address 30) failures in 15 minutes; steps 1-3
 *      and the record of the outcome run under the account's and the address's named locks
 *      (LoginLimiter::exclusive), so parallel attempts cannot all pass the count before any is charged
 *   2. password: argon2id verify; an unknown account is verified against a throw-away hash so the
 *      answer takes as long
 *   3. TOTP: RFC 6238, +-1 step, constant-time compare, and a code is accepted once (the step is
 *      stored in staff_user.totp_last_step with a conditional UPDATE, so two parallel logins with the
 *      same code cannot both win)
 *   4. a NEW session (the old cookie's session is revoked: rotation), audit_log `login.ok`
 * Every failure is a login_attempt row (feeds the throttle) and an audit_log `login.fail` row.
 *
 * Whose secret the account holds (staff_user.totp_state; review finding B1, docs/decisions.md Y43): `own`, the steps above; `reset`,
 * a "new sign-in code" an admin saw: the right password and its code issue NO session; that code dies and the person goes to their
 * own page to confirm a fresh secret first (status `new_code` with the step token: Staff\Enrolment); `signup`, a sign-up sheet's:
 * never at the sign-in (only /ui/enrol, with its set-up code), refused like a wrong password.
 *
 * 2-step switched off for a while (auth.totp_off_until, Auth\SecondStep; the owner's decision of 20 Oct 2026, against advice;
 * docs/decisions.md TF1-TF6): while its time is ahead, step 3 is skipped and a code sent anyway is ignored. Steps 1, 2 and 4 stay as they
 * are (the throttle and its locks, the password, an active account whose sign-in is set up, a new session with its second step marked
 * done); a "new sign-in code" waiting does not block the sign-in (its set-up waits for when the code is back); the audit row says the
 * person signed in without the code and until when it was switched off.
 */
final class Login
{
    public const MIN_PASSWORD = 12;
    public const MAX_PASSWORD = 200;

    public function __construct(
        private readonly Db $db,
        private readonly Sessions $sessions,
        private readonly LoginLimiter $limiter,
        private readonly SecretBox $box,
    ) {
    }

    /**
     * `new_code`: the password and a "new sign-in code" were right; `token` is the step token of the fresh secret (no session yet).
     * CW-1198 (OV4): while 2-step is switched off for everyone, an account that holds a limited job still needs its 6-digit code: without a
     * right one the answer is `invalid`, exactly as for a wrong password.
     *
     * @return array{status: 'ok'|'invalid'|'locked'|'new_code', token: ?string, must_change: bool}
     */
    public function attempt(
        string $email,
        #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] string $code,
        string $ip,
        ?string $userAgent,
        ?string $oldToken,
    ): array {
        $login = self::normalise($email);
        $locked = ['status' => 'locked', 'token' => null, 'must_change' => false];
        return $this->limiter->exclusive($login, $ip, fn (): array => $this->attemptLocked($login, $password, $code, $ip, $userAgent, $oldToken)) ?? $locked;
    }

    /**
     * attempt() under the limiter's locks.
     *
     * @return array{status: 'ok'|'invalid'|'locked'|'new_code', token: ?string, must_change: bool}
     */
    private function attemptLocked(
        ?string $login,
        #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] string $code,
        string $ip,
        ?string $userAgent,
        ?string $oldToken,
    ): array {
        if ($this->limiter->lockedBy($login, $ip) !== null) {
            return ['status' => 'locked', 'token' => null, 'must_change' => false];
        }
        $user = $login === null ? null : $this->db->one(
            'SELECT id, password_hash, password_must_change, totp_secret_enc, totp_state, is_active FROM staff_user WHERE email = ?',
            [$login],
        );
        if ($user === null) {
            self::burn($password); // an unknown account costs the same time as a wrong password
            return $this->fail($login, null, $ip, 'password');
        }
        $id = (int) $user['id'];
        $passwordOk = password_verify($password, (string) $user['password_hash']);
        if (!$passwordOk || (int) $user['is_active'] !== 1 || $user['totp_secret_enc'] === null || $user['totp_state'] === 'signup') {
            return $this->fail($login, $id, $ip, 'password');
        }
        // A first look, without locks, at which way this sign-in goes; withoutCode() looks again under the locks (TF3). A person who holds a
        // limited job never takes the way without the code (CW-1198, OV4: the Codex review of the plan, H2): looked at here, and again inside
        // withoutCode() under the account's row lock (a job given between the two).
        $codeOff = SecondStep::offUntil($this->db) !== null;
        $limited = $codeOff && self::holdsLimited($this->db, $id);
        if ($codeOff && !$limited) {
            return $this->withoutCode($login, $user, $ip, $userAgent, $oldToken);
        }
        $secret = $this->box->decrypt((string) $user['totp_secret_enc']);
        $last = $this->db->value('SELECT totp_last_step FROM staff_user WHERE id = ?', [$id]);
        $step = Totp::verify($secret, $code, $last === null ? null : (int) $last);
        if ($step === null) {
            // A limited job's holder with no or a wrong code while 2-step is off for everyone: the same failure as a wrong password (no answer
            // tells that the password was right: the Codex review of stage A, L5); the sign-in page offers the code box all the while.
            return $this->fail($login, $id, $ip, 'totp');
        }
        if ($user['totp_state'] === 'reset') {
            // A "new sign-in code" with the current password: no session; the person confirms a fresh secret on their own page first. The
            // hand-off holds the account's row lock too (TF10): a password or a sheet replaced since the checks above starts no step.
            $next = $this->db->transaction(fn (Db $db): ?string => self::unchanged($db, $user)
                ? (new \CW\Staff\Enrolment($db, $this->limiter, $this->box))->beginFromLogin($id, $step, $ip) : null);
            if ($next === null) {
                return $this->fail($login, $id, $ip, 'totp'); // the same code, used a moment ago
            }
            return ['status' => 'new_code', 'token' => $next, 'must_change' => false];
        }
        // The account's row lock from the check of what was verified to the session and its audit row (TF7): a password reset, a new
        // secret or the account switched off since the checks above wins (the resets take the same lock, then end every session).
        $session = $this->db->transaction(function (Db $db) use ($user, $id, $step, $ip, $userAgent, $oldToken): ?array {
            if (!self::unchanged($db, $user)) {
                return null;
            }
            $claimed = $db->exec(
                'UPDATE staff_user SET totp_last_step = ?, last_login_at = NOW(6) WHERE id = ? AND (totp_last_step IS NULL OR totp_last_step < ?)',
                [$step, $id, $step],
            );
            if ($claimed !== 1) {
                return null; // the same code, used a moment ago
            }
            $this->sessions->revokeToken($oldToken);
            $session = $this->sessions->create($id, $ip, $userAgent, true); // the code was checked above
            Audit::write($db, Caller::staff($id, $ip), 'login.ok', 'staff_user', (string) $id, null, ['session' => substr($session['id'], 0, 8)]);
            return $session;
        });
        if ($session === null) {
            return $this->fail($login, $id, $ip, 'totp');
        }
        $this->limiter->record($login, $id, $ip, 'totp', true);
        return ['status' => 'ok', 'token' => $session['token'], 'must_change' => (int) $user['password_must_change'] === 1];
    }

    /** Whether the person holds a limited job now (Permissions::LIMITED), whatever the switch staff.owner_view says (OV4). */
    private static function holdsLimited(Db $db, int $staffUserId): bool
    {
        $roles = $db->value('SELECT GROUP_CONCAT(role) FROM staff_role WHERE staff_user_id = ? AND revoked_at IS NULL', [$staffUserId]);
        return is_string($roles) && Permissions::hasLimited(explode(',', $roles));
    }

    /**
     * Under the account's row lock (FOR UPDATE, the lock the resets and switching an account off take): whether it is still the account
     * that was checked, the same password, the same secret and state, and active (TF7: Codex review of the switch, finding 1).
     *
     * @param array<string, mixed> $user the row the checks read
     */
    private static function unchanged(Db $db, array $user): bool
    {
        $now = $db->one('SELECT password_hash, totp_secret_enc, totp_state, is_active FROM staff_user WHERE id = ? FOR UPDATE', [(int) $user['id']]);
        return $now !== null && (int) $now['is_active'] === 1 && $now['totp_secret_enc'] !== null && $user['totp_secret_enc'] !== null
            && hash_equals((string) $user['password_hash'], (string) $now['password_hash'])
            && hash_equals((string) $user['totp_secret_enc'], (string) $now['totp_secret_enc'])
            && (string) $now['totp_state'] === (string) $user['totp_state'];
    }

    /**
     * Replaces the password of a signed-in person (the current one is asked again). EVERY session of the
     * person ends, the one the change was made from included, and a new session is issued for it: a
     * copied session cookie (the usual reason to change a password) and the session opened with a
     * one-time password both die here. Failures count towards the same throttle as sign-in (and run under
     * its locks). The write re-checks under the account's row lock that the password checked is still the
     * one stored, the account active and the session it came from live (TF14): `wrong_current` otherwise.
     *
     * A person who holds a limited job (CW-1198, OV4; the Codex review of the plan, round 2, M1) gets NO new session: status `ok` with token
     * null, every session ended, and they sign in again with the new password and a code (so the job's 7 days never restart without a code).
     *
     * @return array{status: 'ok'|'wrong_current'|'locked', token: ?string}
     */
    public function changePassword(
        int $staffUserId,
        string $currentSessionId,
        string $ip,
        ?string $userAgent,
        #[\SensitiveParameter] string $current,
        #[\SensitiveParameter] string $new,
    ): array {
        $u = $this->db->one('SELECT email, password_hash FROM staff_user WHERE id = ? AND is_active = 1', [$staffUserId]);
        if ($u === null) {
            return ['status' => 'wrong_current', 'token' => null];
        }
        $login = self::normalise((string) $u['email']);
        $checked = $this->limiter->exclusive($login, $ip, function () use ($login, $staffUserId, $ip, $current, $u): string {
            if ($this->limiter->lockedBy($login, $ip) !== null) {
                return 'locked';
            }
            if (!password_verify($current, (string) $u['password_hash'])) {
                $this->limiter->record($login, $staffUserId, $ip, 'password', false);
                Audit::write($this->db, Caller::staff($staffUserId, $ip), 'password.fail', 'staff_user', (string) $staffUserId, null, []);
                return 'wrong_current';
            }
            return 'ok';
        }) ?? 'locked';
        if ($checked !== 'ok') {
            return ['status' => $checked, 'token' => null];
        }
        $hash = password_hash($new, PASSWORD_ARGON2ID);
        $session = $this->db->transaction(function (Db $db) use ($staffUserId, $currentSessionId, $ip, $userAgent, $hash, $u): ?array {
            // Under the account's row lock (TF14): still the password that was checked, the account active, and the session the change
            // is made from still live. A reset, another change or a sign-out that came first wins; this change writes nothing.
            // A limited job's holder: the session also within the job's own two limits and with its code proof, read under the same lock
            // (OV4, OV6; the final review of f2b4b0c3, astra 26: a limit that ran out while the password was checked or the lock waited for).
            $now = $db->one('SELECT password_hash, is_active FROM staff_user WHERE id = ? FOR UPDATE', [$staffUserId]);
            if ($now === null || (int) $now['is_active'] !== 1 || !hash_equals((string) $u['password_hash'], (string) $now['password_hash'])
                || $db->value('SELECT 1 FROM staff_session s WHERE s.id = ? AND s.staff_user_id = ? AND ' . $this->sessions->liveSql('s') . ' AND '
                    . $this->sessions->limitedLiveSql('s') . ' FOR UPDATE', [$currentSessionId, $staffUserId]) === null) {
                return null;
            }
            // A "new sign-in code" step waiting ends with the old password (TF11): it was started with it, perhaps by someone else.
            $db->exec('UPDATE staff_user SET password_hash = ?, password_must_change = 0, ' . \CW\Staff\StaffAdmin::CLEAR_NEXT . ' WHERE id = ?', [$hash, $staffUserId]);
            $ended = $this->sessions->revokeAll($staffUserId);
            // The jobs read under the account's row lock (a job change takes it too): a limited job's holder signs in again (OV4).
            if (self::holdsLimited($db, $staffUserId)) {
                Audit::write($db, Caller::staff($staffUserId, $ip), 'password.change', 'staff_user', (string) $staffUserId, null, [
                    'sessions_ended' => $ended, 'rotated' => false, 'sign_in_again' => true, 'from_session' => substr($currentSessionId, 0, 8),
                ]);
                return ['token' => null, 'id' => null];
            }
            $session = $this->sessions->create($staffUserId, $ip, $userAgent, false); // no code is checked by a password change (H1)
            Audit::write($db, Caller::staff($staffUserId, $ip), 'password.change', 'staff_user', (string) $staffUserId, null, [
                'sessions_ended' => $ended, 'rotated' => true, 'from_session' => substr($currentSessionId, 0, 8), 'session' => substr($session['id'], 0, 8),
            ]);
            return $session;
        });
        if ($session === null) {
            return ['status' => 'wrong_current', 'token' => null];
        }
        return ['status' => 'ok', 'token' => $session['token']];
    }

    /**
     * The sign-in while the code is switched off (TF3): the password was right, the account is active and set up. Under the limiter's
     * locks, like every sign-in, and in one transaction: the switch read again sharing its row's lock with a change (TF8: one that ended or
     * was emptied while this sign-in waited asks for the code, and rolls back what was written; a change made from then on waits for this
     * sign-in), then the account's row lock and the account still as it was checked (unchanged(), TF7), the old cookie's session revoked,
     * then a new session made only while the database's clock is before the end (Sessions::createBefore, TF12; it marks the second step
     * done, as a live session needs) and audit `login.ok` with `without_code` and the time it was switched off until. A successful attempt
     * is recorded after (it resets the account's failures as any completed sign-in does).
     *
     * @param array<string, mixed> $user the row the checks read
     * @return array{status: 'ok'|'invalid', token: ?string, must_change: bool}
     */
    private function withoutCode(?string $login, array $user, string $ip, ?string $userAgent, ?string $oldToken): array
    {
        $id = (int) $user['id'];
        try {
            $session = $this->db->transaction(function (Db $db) use ($user, $id, $ip, $userAgent, $oldToken): ?array {
                // The switch's row first, then the account's: the order of a settings change (its row, then the person through the
                // history's foreign key), so the two never wait for each other (TF13).
                $until = SecondStep::offUntil($db, null, true)
                    ?? throw new CwException('code_needed', 'the 2-step code is asked for again', 401);
                if (!self::unchanged($db, $user)) {
                    return null;
                }
                // Under the account's row lock (a job change takes it first): a limited job given since the first look always needs the code
                // (OV4; the Codex review of the plan, H2).
                if (self::holdsLimited($db, $id)) {
                    throw new CwException('code_needed', 'this account always needs the 6-digit code', 401, ['limited' => true]);
                }
                $db->exec('UPDATE staff_user SET last_login_at = NOW(6) WHERE id = ?', [$id]);
                $this->sessions->revokeToken($oldToken);
                // Made only while the database's clock is still before the end (TF12): time passes while a lock is waited for.
                $session = $this->sessions->createBefore($id, $ip, $userAgent, $until)
                    ?? throw new CwException('code_needed', 'the 2-step code is asked for again', 401);
                $text = SecondStep::text($until);
                Audit::write($db, Caller::staff($id, $ip), 'login.ok', 'staff_user', (string) $id, null, ['session' => substr($session['id'], 0, 8),
                    'without_code' => true, 'code_off_until' => $text, 'note' => 'signed in without the 2-step code: switched off until ' . $text . ' (UK time)']);
                return $session;
            });
        } catch (CwException $e) {
            if ($e->errorCode !== 'code_needed') {
                throw $e;
            }
            return $this->fail($login, $id, $ip, 'totp'); // the switch ended meanwhile, or a limited job came: the code was needed and not given
        }
        if ($session === null) {
            return $this->fail($login, $id, $ip, 'password');
        }
        $this->limiter->record($login, $id, $ip, 'password', true);
        return ['status' => 'ok', 'token' => $session['token'], 'must_change' => (int) $user['password_must_change'] === 1];
    }

    /** Signs the session out (audit `logout`). */
    public function logout(StaffIdentity $who, string $ip): void
    {
        $this->sessions->revoke($who->sessionId);
        Audit::write($this->db, Caller::staff($who->id, $ip), 'logout', 'staff_user', (string) $who->id, null, []);
    }

    /** The typed login as stored in login_attempt: a lower-case e-mail, or null (never free text: it might be a password). */
    public static function normalise(string $email): ?string
    {
        $e = strtolower(trim($email));
        return $e !== '' && strlen($e) <= 191 && filter_var($e, FILTER_VALIDATE_EMAIL) !== false ? $e : null;
    }

    /** @return array{status: 'invalid', token: null, must_change: false} */
    private function fail(?string $login, ?int $staffUserId, string $ip, string $step): array
    {
        $this->limiter->record($login, $staffUserId, $ip, $step, false);
        $caller = $staffUserId !== null ? Caller::staff($staffUserId, $ip) : Caller::system('ui_login', $ip);
        Audit::write($this->db, $caller, 'login.fail', 'staff_user', $staffUserId === null ? null : (string) $staffUserId, null,
            ['step' => $step, 'login' => $login, 'known' => $staffUserId !== null]);
        return ['status' => 'invalid', 'token' => null, 'must_change' => false];
    }

    /** One argon2id hash: the time an unknown account must not save. */
    private static function burn(#[\SensitiveParameter] string $password): void
    {
        password_hash($password, PASSWORD_ARGON2ID);
    }
}
