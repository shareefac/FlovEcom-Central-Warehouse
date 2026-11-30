<?php

declare(strict_types=1);

namespace CW\Tests\Integration\OwnerView;

use CW\Staff\StaffRoles;
use CW\Tests\Support\OwnerViewTestCase;
use CW\Tests\Support\TestDb;

/**
 * CW-1198 (docs/decisions.md OV10, OV15; the go-live kit's steps, PLAN 7.4): bin/owner_view.php: --add makes the person with the job alone and
 * the shop shown first, with NO password anybody knows and NO secret printed; --status reads the final state ("STATUS OK" only when it is as it
 * must be); --end-all ends every holder (StaffAdmin::endLimitedJob) and leaves zero live grants. Each a dry run unless --apply.
 */
final class OwnerViewCliTest extends OwnerViewTestCase
{
    /** @return array{code: int, out: string, err: string} */
    private static function cli(string ...$args): array
    {
        $root = dirname(__DIR__, 3);
        $p = proc_open([PHP_BINARY, '-d', 'memory_limit=256M', "{$root}/bin/owner_view.php", '--db=' . TestDb::name(), ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        self::assertIsResource($p);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return ['code' => proc_close($p), 'out' => $out, 'err' => $err];
    }

    public function testAddStatusAndEndAll(): void
    {
        self::threeShops();
        self::switchOwner(true);
        $dry = self::cli('--add', '--email=owner.cli@test.example', '--name=Owner Cli');
        self::assertSame(0, $dry['code'], $dry['err']);
        self::assertNull(self::$db->value("SELECT id FROM staff_user WHERE email = 'owner.cli@test.example'"), 'a dry run writes nothing');
        $add = self::cli('--add', '--email=owner.cli@test.example', '--name=Owner Cli', '--apply');
        self::assertSame(0, $add['code'], $add['err'] . $add['out']);
        $id = (int) self::$db->value("SELECT id FROM staff_user WHERE email = 'owner.cli@test.example'");
        self::assertSame(['owner_view'], StaffRoles::of(self::$db, $id));
        self::assertSame((int) self::$db->value("SELECT id FROM channel WHERE code = 'vapeandgo'"), (int) self::$db->value('SELECT default_channel_id FROM staff_user WHERE id = ?', [$id]));
        self::assertSame('signup', (string) self::$db->value('SELECT totp_state FROM staff_user WHERE id = ?', [$id]));
        self::assertDoesNotMatchRegularExpression('/otpauth|secret=|[A-Z2-7]{32}/', $add['out'] . $add['err'], 'no secret printed');
        $status = self::cli('--status');
        self::assertStringContainsString("switch on\n", $status['out']);
        self::assertStringContainsString("holder {$id} active=1 roles=owner_view live_sessions=0 without_proof=0", $status['out']);
        $end = self::cli('--end-all', '--reason=CW-1198 cli test', '--apply');
        self::assertSame(0, $end['code'], $end['err'] . $end['out']);
        self::assertSame([], StaffRoles::of(self::$db, $id), 'zero live grants');
        self::assertSame(0, (int) self::$db->value('SELECT is_active FROM staff_user WHERE id = ?', [$id]));
        self::assertStringNotContainsString('holder ', self::cli('--status')['out']);
    }
}
