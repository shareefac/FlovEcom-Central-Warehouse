<?php

declare(strict_types=1);

namespace CW\Auth;

use CW\Db;
use CW\Settings;

/**
 * Staff sessions (staff_session; plan §11): a random 256-bit token lives only in the cookie, the
 * row is keyed by its sha256, so a database read never yields a usable session. A session is live
 * while it is not revoked, the second factor was completed (mfa_at), it was seen within the idle
 * limit and is younger than the absolute limit (limits(): the settings session.idle_minutes and
 * session.absolute_hours, 0047, docs/decisions.md SL1-SL5). Login always creates a new session (rotation);
 * expired sessions are revoked on sight. All times are the database's UTC clock.
 */
final class Sessions
{
    /** The default idle limit (session.idle_minutes = 30): the fixed limit before 0047. */
    public const IDLE_SECONDS = 1800;      // 30 min
    /** The default absolute limit (session.absolute_hours = 12): the fixed limit before 0047. */
    public const ABSOLUTE_SECONDS = 43200; // 12 h
    public const IDLE_SETTING = 'session.idle_minutes';
    public const ABSOLUTE_SETTING = 'session.absolute_hours';
    /** CW-1198 (0088; docs/decisions.md OV6): the limited jobs' own limits; the stricter of these and the two above applies to them. */
    public const OWNER_IDLE_SETTING = 'session.owner_idle_minutes';
    public const OWNER_ABSOLUTE_SETTING = 'session.owner_absolute_hours';
    /** Their defaults when a setting is missing or unreadable (the owner's Q4: a day away, a week at most). */
    public const OWNER_IDLE_SECONDS = 86_400;
    public const OWNER_ABSOLUTE_SECONDS = 604_800;

    /** @var array{idle: int, absolute: int, owner_idle: int, owner_absolute: int}|null the limits in seconds, read once per instance */
    private ?array $limits = null;

    public function __construct(private readonly Db $db)
    {
    }

    /** sha256 hex of a well-formed token (43 base64url characters), else null. */
    public static function idOf(?string $token): ?string
    {
        return $token !== null && preg_match('/^[A-Za-z0-9_-]{43}$/D', $token) === 1 ? hash('sha256', $token) : null;
    }

    /**
     * The two limits in force, in seconds (SL2): how long a person may open no page (`idle`), and how long after signing in they are
     * signed out however active (`absolute`; also the session cookie's Max-Age, SL3). Read from the settings session.idle_minutes and
     * session.absolute_hours in one statement, once per instance (the kernel makes one per request, Ui\Context::sessions(), so a request
     * sees one set). A setting that is missing (a schema before 0047), not a whole number or outside its rule (Settings::RULES; only SQL
     * could store such a value) reads as its default, the limit of before (IDLE_SECONDS, ABSOLUTE_SECONDS); each setting on its own.
     *
     * CW-1198 (OV6): the same statement reads the limited jobs' own two (`owner_idle`, `owner_absolute`: each the stricter of its own setting
     * and the global one; missing or unreadable: a day and a week, still never longer than the global one).
     *
     * @return array{idle: int, absolute: int, owner_idle: int, owner_absolute: int}
     */
    public function limits(): array
    {
        if ($this->limits === null) {
            $stored = [];
            foreach ($this->db->all("SELECT setting_key, CAST(value_json AS CHAR) AS v FROM app_setting WHERE value_type = 'int' AND setting_key IN (?, ?, ?, ?)",
                [self::IDLE_SETTING, self::ABSOLUTE_SETTING, self::OWNER_IDLE_SETTING, self::OWNER_ABSOLUTE_SETTING]) as $r) {
                $stored[(string) $r['setting_key']] = trim((string) $r['v']);
            }
            $read = static function (string $key, int $unit, int $default) use ($stored): int {
                $raw = $stored[$key] ?? '';
                $rule = Settings::RULES[$key];
                if (preg_match('/^\d{1,9}$/D', $raw) !== 1 || (int) $raw < (int) $rule['min'] || (int) $raw > (int) $rule['max']) {
                    return $default;
                }
                return (int) $raw * $unit;
            };
            $idle = $read(self::IDLE_SETTING, 60, self::IDLE_SECONDS);
            $absolute = $read(self::ABSOLUTE_SETTING, 3600, self::ABSOLUTE_SECONDS);
            $this->limits = ['idle' => $idle, 'absolute' => $absolute,
                'owner_idle' => min($idle, $read(self::OWNER_IDLE_SETTING, 60, self::OWNER_IDLE_SECONDS)),
                'owner_absolute' => min($absolute, $read(self::OWNER_ABSOLUTE_SETTING, 3600, self::OWNER_ABSOLUTE_SECONDS))];
        }
        return $this->limits;
    }

    /**
     * The two limits of a session issued for the limited jobs of $mask (Permissions::LIMITED_BITS; 0: none), in seconds: the business owner's
     * job its own two (OV6: each the stricter of its own setting and the global one), the bond keeper's job the global two (BW23: a login used
     * in the warehouse, signed out as every other staff login is), and two jobs together (only SQL could write that) the stricter of each.
     *
     * @return array{idle: int, absolute: int}
     */
    public function limitsOf(int $mask): array
    {
        $l = $this->limits();
        $idle = $l['idle'];
        $absolute = $l['absolute'];
        if (($mask & Permissions::LIMITED_BITS['owner_view']) !== 0) {
            $idle = min($idle, $l['owner_idle']);
            $absolute = min($absolute, $l['owner_absolute']);
        }
        return ['idle' => $idle, 'absolute' => $absolute];
    }

    /**
     * How long the cookie of a new session lives, in seconds (SL3; AuthController::withSession): the absolute limit, or, for a person who
     * holds a limited job now, the job's own (OV6, BW23: limitsOf()). The session's person is read from its row.
     */
    public function cookieSeconds(string $token): int
    {
        $l = $this->limits();
        $id = self::idOf($token);
        if ($id === null) {
            return $l['absolute'];
        }
        $roles = $this->db->value('SELECT GROUP_CONCAT(r.role) FROM staff_session s JOIN staff_role r ON r.staff_user_id = s.staff_user_id AND r.revoked_at IS NULL '
            . 'WHERE s.id = ?', [$id]);
        return $this->limitsOf(is_string($roles) ? Permissions::limitedMask(explode(',', $roles)) : 0)['absolute'];
    }

    /**
     * A new, fully authenticated session (the second step done: mfa_at). $codeChecked says explicitly whether THIS issuance followed a checked
     * 6-digit code (a sign-in with its code, the set-up's confirm): only then is code_at set (0088, OV4; the Codex review of stage A, H1: a
     * password change made a session with the proof though no code was checked). for_limited records WHICH limited jobs the person holds at this
     * moment (their bits, Permissions::LIMITED_BITS; 0: none; BW24), in the same statement (the callers hold the account's row lock, which a job
     * change takes too; M2).
     *
     * @return array{token: string, id: string}
     */
    public function create(int $staffUserId, string $ip, ?string $userAgent, bool $codeChecked): array
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $id = hash('sha256', $token);
        $this->db->exec(
            'INSERT INTO staff_session (id, staff_user_id, mfa_at, code_at, for_limited, ip, user_agent_hash) '
            . 'SELECT ?, ?, NOW(6), ' . ($codeChecked ? 'NOW(6)' : 'NULL') . ', ' . self::limitedNowSql('?') . ', ?, ? FROM DUAL',
            [$id, $staffUserId, $staffUserId, mb_substr($ip, 0, 45), $userAgent === null || $userAgent === '' ? null : hash('sha256', $userAgent)],
        );
        return ['token' => $token, 'id' => $id];
    }

    /**
     * SQL: the bits of the limited jobs the person ($who: a placeholder or a column) holds now (Permissions::LIMITED_BITS; 0: none). Fixed job
     * names and whole numbers from the code, never typed text; BIT_OR over no row is 0.
     */
    private static function limitedNowSql(string $who): string
    {
        $cases = '';
        foreach (Permissions::LIMITED_BITS as $job => $bit) {
            if (preg_match('/^[a-z_]+$/D', $job) !== 1) {
                throw new \LogicException('a limited job is a plain name');
            }
            $cases .= " WHEN '{$job}' THEN " . (int) $bit;
        }
        return "(SELECT BIT_OR(CASE CAST(lr.role AS CHAR){$cases} ELSE 0 END) FROM staff_role lr WHERE lr.staff_user_id = {$who} AND lr.revoked_at IS NULL)";
    }

    /**
     * As create(), but only while the database's clock is still before $before (one statement: the check and the row together); null
     * when it is not. The sign-in without the code while 2-step is switched off (Auth\Login, docs/decisions.md TF12). It leaves code_at NULL
     * (no code was checked: OV4), so it never opens a page of a limited job.
     *
     * @return array{token: string, id: string}|null
     */
    public function createBefore(int $staffUserId, string $ip, ?string $userAgent, \DateTimeImmutable $before): ?array
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $id = hash('sha256', $token);
        $made = $this->db->exec(
            'INSERT INTO staff_session (id, staff_user_id, mfa_at, for_limited, ip, user_agent_hash) SELECT ?, ?, NOW(6), ' . self::limitedNowSql('?') . ', ?, ? '
            . 'FROM DUAL WHERE NOW(6) < ?',
            [$id, $staffUserId, $staffUserId, mb_substr($ip, 0, 45), $userAgent === null || $userAgent === '' ? null : hash('sha256', $userAgent), \CW\Clock::db($before)],
        );
        return $made === 1 ? ['token' => $token, 'id' => $id] : null;
    }

    /**
     * The live session behind a cookie token, or null; marks it seen (last_seen_at) unless $touch is false: a passive request (the poll of
     * who is here on a draft, Ui\Route::$passive) that does not say the person did something leaves the last activity as it was, so the
     * idle limit still ends a session whose page only polls (docs/decisions.md LV4). A session past a limit ends either way.
     */
    public function resolve(?string $token, bool $touch = true): ?StaffIdentity
    {
        $id = self::idOf($token);
        if ($id === null) {
            return null;
        }
        // The roles are read here, on every request (I11): a role taken away stops working on the person's next page.
        $l = $this->limits();
        $r = $this->db->one(
            'SELECT s.staff_user_id, s.revoked, s.for_limited, u.email, u.display_name, u.is_active, u.password_must_change, '
            . '(SELECT GROUP_CONCAT(r.role ORDER BY r.role) FROM staff_role r WHERE r.staff_user_id = u.id AND r.revoked_at IS NULL) AS roles, '
            . '(' . $this->liveSql('s') . ') AS live, '
            // CW-1198 (OV4, OV6), CW-1279 (BW23): what a limited job's session needs besides: a checked code, and the business owner's job its own two
            // limits (whole numbers, never text); the bond keeper's job keeps the global two (live)
            . '(s.code_at IS NOT NULL) AS code_ok, '
            . "(s.created_at > NOW(6) - INTERVAL {$l['owner_absolute']} SECOND AND s.last_seen_at > NOW(6) - INTERVAL {$l['owner_idle']} SECOND) AS owner_live "
            . 'FROM staff_session s JOIN staff_user u ON u.id = s.staff_user_id WHERE s.id = ?',
            [$id],
        );
        if ($r === null) {
            return null;
        }
        $roles = $r['roles'] === null || $r['roles'] === '' ? [] : explode(',', (string) $r['roles']);
        // A person who holds a limited job (however the job reached the account: the People page, a restore, SQL) gets a session only with a
        // checked code and within the job's own limits; otherwise it ends here (the Codex review of the plan, round 2, H2). And a session lives
        // only while it matches what it was issued for: EXACTLY the limited jobs it was issued for (their bits, BW24): one issued for a limited job
        // ends when the account no longer holds it or holds another limited job instead (keeper -> owner_view: the Codex review of the bond plan,
        // #15), one issued for any other job ends when the account comes to hold one (a role restore either way: the Codex review of stage A, M2).
        $mask = Permissions::limitedMask($roles);
        $jobOk = $mask === 0 || ((int) $r['code_ok'] === 1 && (($mask & Permissions::LIMITED_BITS['owner_view']) === 0 || (int) $r['owner_live'] === 1));
        if ((int) $r['live'] !== 1 || (int) $r['is_active'] !== 1 || !$jobOk || (int) $r['for_limited'] !== $mask) {
            $this->revoke($id); // expired, the person was switched off, its jobs changed, or no code was checked for a limited job: never back
            return null;
        }
        if ($touch) {
            $this->db->exec('UPDATE staff_session SET last_seen_at = NOW(6) WHERE id = ? AND revoked = 0', [$id]);
        }
        return new StaffIdentity((int) $r['staff_user_id'], (string) $r['email'], (string) $r['display_name'], $roles,
            (int) $r['password_must_change'] === 1, $id);
    }

    /**
     * Marks a live session seen now (a passive request that says the person did something, once its origin and token passed: Ui\Kernel::
     * guarded; CW-1271, the final review's M20).
     */
    public function touch(string $sessionId): void
    {
        $this->db->exec('UPDATE staff_session SET last_seen_at = NOW(6) WHERE id = ? AND revoked = 0', [$sessionId]);
    }

    /**
     * The SQL condition of a live session row (alias $alias, '' for none) under the limits in force: not revoked, the second factor
     * done, seen within the idle limit, younger than the absolute limit. The limits are whole numbers (limits()), never typed text.
     */
    public function liveSql(string $alias = ''): string
    {
        if (preg_match('/^[a-z]?$/D', $alias) !== 1) {
            throw new \InvalidArgumentException('bad alias');
        }
        $p = $alias === '' ? '' : $alias . '.';
        $l = $this->limits();
        return "{$p}revoked = 0 AND {$p}mfa_at IS NOT NULL AND {$p}created_at > NOW(6) - INTERVAL {$l['absolute']} SECOND "
            . "AND {$p}last_seen_at > NOW(6) - INTERVAL {$l['idle']} SECOND";
    }

    /**
     * The SQL condition (alias $alias) a session needs besides liveSql() for the jobs its person holds now (OV4, OV6, BW24): issued for EXACTLY
     * the limited jobs held now (their bits; 0 = none), with a checked code when that is a limited job, and the business owner's job's own two
     * limits when it is that job. For the lists of signed-in devices (Staff\StaffSessions) and the password change, which resolve() agrees with.
     */
    public function limitedLiveSql(string $alias): string
    {
        if (preg_match('/^[a-z]$/D', $alias) !== 1) {
            throw new \InvalidArgumentException('bad alias');
        }
        $l = $this->limits();
        $now = self::limitedNowSql("{$alias}.staff_user_id");
        $owner = (int) Permissions::LIMITED_BITS['owner_view'];
        return "({$alias}.for_limited = {$now} AND ({$alias}.for_limited = 0 OR {$alias}.code_at IS NOT NULL) AND (({$alias}.for_limited & {$owner}) = 0 "
            . "OR ({$alias}.created_at > NOW(6) - INTERVAL {$l['owner_absolute']} SECOND AND {$alias}.last_seen_at > NOW(6) - INTERVAL {$l['owner_idle']} SECOND)))";
    }

    public function revoke(string $id): void
    {
        $this->db->exec('UPDATE staff_session SET revoked = 1, revoked_at = NOW(6) WHERE id = ? AND revoked = 0', [$id]);
    }

    /** Revokes a session by cookie token (login rotation, logout). */
    public function revokeToken(?string $token): void
    {
        $id = self::idOf($token);
        if ($id !== null) {
            $this->revoke($id);
        }
    }

    /**
     * Signs a person out everywhere, this browser included (password change, staff reset). Returns how many sessions were still
     * LIVE under the limits in force (review nit: an idle or too old session that was never revoked is closed too, but not counted as
     * "signed out").
     */
    public function revokeAll(int $staffUserId): int
    {
        $live = $this->db->exec('UPDATE staff_session SET revoked = 1, revoked_at = NOW(6) WHERE staff_user_id = ? AND ' . $this->liveSql(), [$staffUserId]);
        $this->db->exec('UPDATE staff_session SET revoked = 1, revoked_at = NOW(6) WHERE staff_user_id = ? AND revoked = 0', [$staffUserId]);
        return $live;
    }
}
