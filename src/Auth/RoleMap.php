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
            // CW-1198 (0088, docs/decisions.md OV5) and CW-1279 (0107, BW22): each limited job's own switch, read with the map on every request
            // (one statement): a row of another type or any value but "on", or none (a schema before 0088 or 0107), is off.
            $on = self::switches($db);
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
        Permissions::useLimitedSwitches($on);
    }

    /** The setting that switches the business owner's job (Permissions::OWNER_VIEW) on and off as a whole (0088; OV5): `off` or `on`. */
    public const SWITCH = 'staff.owner_view';

    /**
     * Each limited job's own switch (Permissions::LIMITED; CW-1279, BW22): the business owner's (0088) and the bond keeper's (0107). One job's
     * switch never opens or closes the other job.
     */
    public const SWITCHES = ['owner_view' => self::SWITCH, 'bond_keeper' => 'staff.bond_keeper'];

    /**
     * Whether a limited job's switch ($job; the business owner's by default, as before 0107) is `on` now, read on its own; $lock (inside a
     * transaction): FOR SHARE, so a change of it waits for the transaction and one made before is seen (a grant of the job: Staff\StaffAdmin; the
     * undo sets it off first and a grant in flight finishes or fails).
     */
    public static function switchOn(Db $db, bool $lock = false, string $job = Permissions::OWNER_VIEW): bool
    {
        $key = self::SWITCHES[$job] ?? throw new \InvalidArgumentException("{$job} is not a limited job");
        $raw = $db->value("SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = ? AND value_type = 'string'" . ($lock ? ' FOR SHARE' : ''),
            [$key]);
        return $raw !== null && json_decode((string) $raw, false, 4) === 'on';
    }

    /**
     * Every limited job's switch, read in one statement (no lock): job => on. A missing row, another type or any value but "on" is off.
     *
     * @return array<string, bool>
     */
    public static function switches(Db $db): array
    {
        $keys = array_values(self::SWITCHES);
        $stored = [];
        foreach ($db->all("SELECT setting_key, CAST(value_json AS CHAR) AS v FROM app_setting WHERE value_type = 'string' AND setting_key IN ("
            . implode(', ', array_fill(0, count($keys), '?')) . ')', $keys) as $r) {
            $stored[(string) $r['setting_key']] = json_decode((string) $r['v'], false, 4) === 'on';
        }
        $out = [];
        foreach (self::SWITCHES as $job => $key) {
            $out[$job] = $stored[$key] ?? false;
        }
        return $out;
    }
}
