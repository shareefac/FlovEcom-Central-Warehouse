<?php

declare(strict_types=1);

/**
 * The business owner's view-only job on the server (CW-1198, 0088; docs/decisions.md OV10, OV15; the go-live kit's steps, PLAN 7.4):
 *
 *   php bin/owner_view.php --status [--db=...]
 *       READ ONLY: the switch (staff.owner_view), every live holder of the job ("holder <id> <active> <sessions>"), staff 1's and staff 2's jobs,
 *       each holder's live sessions with their code proof; the last line is "STATUS OK" only when there is at most one holder, it holds the job
 *       alone, staff 1 and 2 hold finance and not the job, and every live session of a holder has code_at and for_limited = 1.
 *   php bin/owner_view.php --after-status --email=<address> [--staff=<id>,<id>] [--db=...]
 *       READ ONLY, the go-live kit's `after` (the Codex review of stage B, #9): as --status, but strict: the switch ON, EXACTLY one live holder,
 *       it is the account of <address>, switched on, holding the job ALONE, every live session of it with its code proof; the staff named
 *       (default 1 and 2) hold finance and not the job. "STATUS OK" only then (the undo keeps --status: no holder is right there).
 *   php bin/owner_view.php --add --email=<address> --name=<name> [--shop=<code>] [--apply]
 *       the account with the job ALONE and its shop shown first (Staff\StaffAdmin::enrol, a server caller, while the switch is on). NO password
 *       anybody knows and NO secret is printed: the sign-up sheet this makes is thrown away; a People manager makes the sheet to hand over on
 *       Settings > Users > the person > "New sign-up sheet". Refused while ANOTHER account holds the job (checked in the grant's transaction);
 *       run again for the same address, it writes nothing ("already") only while that account is switched on with the job alone and the shop
 *       shown first (else refused). --re-enrol: the address's existing account, the VERIFIED prior holder (its grant revoked, no job now, e.g.
 *       after an undo), gets the job again keeping its own password and code ("re-enrolled"). A dry run unless --apply.
 *   php bin/owner_view.php --end-all --reason=<why> [--apply]
 *       the undo's step: every holder ended through Staff\StaffAdmin::endLimitedJob (the grant re-read under the account's row lock and revoked,
 *       the account switched off, every session ended, audited staff.owner_view_end, one transaction each). A dry run unless --apply.
 * Nothing secret is printed, ever (no password, no set-up code, no TOTP secret).
 */

use CW\Auth\Permissions;
use CW\Auth\RoleMap;
use CW\Caller;
use CW\CwException;
use CW\Ops\Cli;
use CW\Staff\SecretBox;
use CW\Staff\StaffAdmin;
use CW\Staff\StaffRoles;

require dirname(__DIR__) . '/vendor/autoload.php';

exit(Cli::main('owner_view', ['status', 'after-status', 'add', 'end-all', 'email:', 'name:', 'shop:', 'staff:', 'reason:', 'apply', 're-enrol'],
    'usage: php bin/owner_view.php --status | --after-status --email=<address> [--staff=<id>,<id>] | --add --email=<address> --name=<name> [--shop=<code>] [--re-enrol] [--apply] '
    . '| --end-all --reason=<why> [--apply]',
    static function (Cli $cli, array $opts): int {
        $step = '';
        foreach (['status', 'after-status', 'add', 'end-all'] as $s) {
            $step = $step === '' && array_key_exists($s, $opts) ? $s : $step;
        }
        $apply = array_key_exists('apply', $opts);
        // The business owner's job ONLY (CW-1279, BW25; the Codex review of the bond plan, #20): a bond keeper is never listed, added or ended here.
        $limited = [Permissions::OWNER_VIEW];
        $in = implode(', ', array_fill(0, count($limited), '?'));
        $holders = static fn (): array => $cli->db->all('SELECT u.id, u.email, u.is_active, (SELECT c.code FROM channel c WHERE c.id = u.default_channel_id) AS shop, '
            . '(SELECT GROUP_CONCAT(r2.role ORDER BY r2.role) FROM staff_role r2 '
            . 'WHERE r2.staff_user_id = u.id AND r2.revoked_at IS NULL) AS roles FROM staff_user u WHERE EXISTS (SELECT 1 FROM staff_role r WHERE r.staff_user_id = u.id '
            . "AND r.revoked_at IS NULL AND r.role IN ({$in})) ORDER BY u.id", $limited);
        try {
            if ($step === 'status' || $step === 'after-status') {
                $after = $step === 'after-status';
                $email = strtolower(trim((string) ($opts['email'] ?? '')));
                $staffIds = array_map('intval', array_filter(explode(',', (string) ($opts['staff'] ?? '1,2')), static fn (string $x): bool => ctype_digit(trim($x))));
                if ($after && ($email === '' || $staffIds === [])) {
                    throw new InvalidArgumentException('--after-status needs --email=<address> (and --staff=<id>,<id> when not 1 and 2)');
                }
                // plain lines (the kit greps them): no time stamp
                $say = static function (string $line): void {
                    fwrite(STDOUT, $line . "\n");
                };
                $on = RoleMap::switchOn($cli->db);
                $say('switch ' . ($on ? 'on' : 'off'));
                // after: the switch must be on (--status only says it)
                $ok = !$after || $on;
                $list = $holders();
                foreach ($list as $h) {
                    $s = $cli->db->one('SELECT COUNT(*) AS n, COALESCE(SUM(code_at IS NULL OR for_limited <> 1), 0) AS bad FROM staff_session WHERE staff_user_id = ? AND revoked = 0',
                        [(int) $h['id']]) ?? ['n' => 0, 'bad' => 0];
                    $say(sprintf('holder %d active=%d roles=%s live_sessions=%d without_proof=%d shop=%s', (int) $h['id'], (int) $h['is_active'], (string) $h['roles'], (int) $s['n'],
                        (int) $s['bad'], (string) ($h['shop'] ?? '-')));
                    $ok = $ok && (string) $h['roles'] === 'owner_view' && (int) $s['bad'] === 0;
                    // after: the one holder is the intended account and is switched on
                    $ok = $ok && (!$after || ((int) $h['is_active'] === 1 && strtolower((string) $h['email']) === $email));
                }
                $ok = $ok && ($after ? count($list) === 1 : count($list) <= 1);
                if ($after) {
                    $say('holders ' . count($list) . ' (exactly 1 must be)');
                }
                foreach ($after ? $staffIds : [1, 2] as $staff) {
                    $roles = StaffRoles::of($cli->db, $staff);
                    $say(sprintf('staff %d roles=%s', $staff, implode(',', $roles)));
                    $ok = $ok && in_array('finance', $roles, true) && !in_array(Permissions::OWNER_VIEW, $roles, true);
                }
                $say($ok ? 'STATUS OK' : 'STATUS NOT AS IT MUST BE');
                return $ok ? Cli::OK : Cli::PROBLEM;
            }
            if ($step === 'add') {
                $email = strtolower(trim((string) ($opts['email'] ?? '')));
                $name = trim((string) ($opts['name'] ?? ''));
                $code = (string) ($opts['shop'] ?? 'vapeandgo');
                if ($email === '' || $name === '') {
                    throw new InvalidArgumentException('--email=<address> and --name=<name> are required');
                }
                $shop = $cli->db->value('SELECT id FROM channel WHERE code = ?', [$code]);
                if ($shop === null) {
                    throw new InvalidArgumentException("no shop {$code}");
                }
                if (!$apply) {
                    $other = array_values(array_filter($holders(), static fn (array $h): bool => strtolower((string) $h['email']) !== $email));
                    if ($other !== []) {
                        fwrite(STDERR, sprintf("owner_view: DRY RUN: staff %d already holds the job: --apply would be refused (end it first)\n", (int) $other[0]['id']));
                        return Cli::PROBLEM;
                    }
                    $cli->log("DRY RUN: would add the person with the job owner_view alone and the shop {$code} shown first (no password, no secret printed). "
                        . 'Run again with --apply.');
                    return Cli::OK;
                }
                $key = \CW\Config::load()->get('ui_secret_key') ?? throw new InvalidArgumentException('ui_secret_key is not set');
                // the holder checked in the grant's own transaction, competing grants serialised; a retry for the same account writes nothing (astra 14)
                $made = (new StaffAdmin($cli->db))->enrolOnlyHolder(Caller::system('owner_view'), $email, $name, SecretBox::fromBase64($key), (int) $shop,
                    array_key_exists('re-enrol', $opts));
                $cli->log($made['result'] !== 'added'
                    ? sprintf('%s: staff %d holds %s (%s)', $made['result'], $made['id'], implode(',', $made['roles']),
                        $made['result'] === 'already' ? 'nothing written' : 'the prior holder: switched on again, the job alone, the same password and code')
                    : sprintf('added: staff %d with %s (the sign-up sheet made here is NOT shown: a People manager makes the one to hand over on '
                        . 'Settings > Users > the person > New sign-up sheet)', $made['id'], implode(',', $made['roles'])));
                return Cli::OK;
            }
            if ($step === 'end-all') {
                $reason = trim((string) ($opts['reason'] ?? ''));
                if ($reason === '') {
                    throw new InvalidArgumentException('--reason=<why> is required');
                }
                foreach ($holders() as $h) {
                    if (!$apply) {
                        $cli->log(sprintf('DRY RUN: would end the job of staff %d (roles %s): grant revoked, account off, sessions ended', (int) $h['id'], (string) $h['roles']));
                        continue;
                    }
                    $r = (new StaffAdmin($cli->db))->endLimitedJob(Caller::system('owner_view'), (int) $h['id'], $reason, Permissions::OWNER_VIEW);
                    $cli->log(sprintf('staff %d: %s (sessions ended %d)', (int) $h['id'], $r['result'], $r['sessions_ended']));
                }
                $left = count($holders());
                $cli->log("live holders now: {$left}");
                return $apply && $left > 0 ? Cli::PROBLEM : Cli::OK;
            }
            throw new InvalidArgumentException('say --status, --after-status, --add or --end-all');
        } catch (CwException $e) {
            fwrite(STDERR, "owner_view: {$e->getMessage()}\n");
            return Cli::PROBLEM;
        }
    }, false, true));
