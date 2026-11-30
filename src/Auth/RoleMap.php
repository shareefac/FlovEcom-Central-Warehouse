<?php

declare(strict_types=1);

namespace CW\Auth;

use CW\Db;

/**
 * Reads who holds which permission from role_permission (0034, docs/decisions.md PE2) and puts it in force (Permissions::useStored),
 * the way the roles themselves are read: on every /ui request (Ui\Kernel, before the session's roles are checked) and again wherever a
 * service re-reads a person's roles inside its own transaction (Staff\StaffRoles::active), so a permission taken away on the screen
 * stops working on the next page and the next action. One small read (a row per permission). It never guesses (review finding 2,
 * PE17): when the read fails for any reason, a missing table included (a restore, a deploy half done), nothing is allowed
 * (Permissions::denyAll) and the failure is the request's (503 on a page; the service's action fails). The code's defaults never
 * stand in for the table: they would give back a permission someone took away on the screen.
 */
final class RoleMap
{
    /** Set only by runWithoutTable(): the code's map, the table not read. */
    private static bool $withoutTable = false;

    /**
     * An explicit choice, never inferred from an error (PE17): today's code runs against a schema from before 0034 with the code's
     * map (MIGRATION tests that drive today's services on a scratch schema migrated part of the way). The application never sets it.
     */
    public static function runWithoutTable(bool $on): void
    {
        self::$withoutTable = $on;
        Permissions::useStored(null);
    }

    public static function load(Db $db): void
    {
        if (self::$withoutTable) {
            Permissions::useStored(null);
            Permissions::useLimited(false);
            return;
        }
        try {
            $rows = $db->all('SELECT permission, roles FROM role_permission');
            // CW-1198 (0088, docs/decisions.md OV5): the switch of the limited jobs (staff.owner_view), read with the map on every request: a
            // row of another type or any value but "on", or none (a schema before 0088), is off.
            $on = self::switchOn($db);
        } catch (\Throwable $e) {
            Permissions::denyAll();
            Permissions::useLimited(false);
            throw $e;
        }
        $stored = [];
        foreach ($rows as $r) {
            $roles = (string) $r['roles'];
            $stored[(string) $r['permission']] = $roles === '' ? [] : explode(',', $roles);
        }
        Permissions::useStored($stored);
        Permissions::useLimited($on);
    }

    /** The setting that switches the limited jobs (Permissions::LIMITED) on and off as a whole (0088; OV5): `off` or `on`. */
    public const SWITCH = 'staff.owner_view';

    /**
     * Whether the switch is `on` now, read on its own; $lock (inside a transaction): FOR SHARE, so a change of it waits for the transaction
     * and one made before is seen (a grant of the job: Staff\StaffAdmin; the undo sets it off first and a grant in flight finishes or fails).
     */
    public static function switchOn(Db $db, bool $lock = false): bool
    {
        $raw = $db->value("SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = ? AND value_type = 'string'" . ($lock ? ' FOR SHARE' : ''),
            [self::SWITCH]);
        return $raw !== null && json_decode((string) $raw, false, 4) === 'on';
    }
}
