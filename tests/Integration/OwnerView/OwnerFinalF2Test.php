<?php

declare(strict_types=1);

namespace CW\Tests\Integration\OwnerView;

use CW\Caller;
use CW\Staff\StaffAdmin;
use CW\Staff\StaffRoles;
use CW\Tests\Support\OwnerViewTestCase;
use CW\Tests\Support\TestDb;
use CW\Tests\Support\UiResponse;
use CW\Ui\StoreChoice;

/**
 * CW-1198 fix round F2 (the narrow Codex re-check of F1): the shop switch's token used up on the session's row (point 25: two requests carrying
 * the same token and the same prior cookies cannot both use it), and bin/owner_view.php --add's retry and re-enrolment (new Medium: a retry
 * succeeds only for the account as the add made it; the verified prior holder gets the job back keeping his password). Each test was seen
 * failing on 18f83516 on its assertion.
 */
final class OwnerFinalF2Test extends OwnerViewTestCase
{
    private static function keepToken(UiResponse $r): string
    {
        $b = (new \DOMXPath($r->dom()))->query("//form//button[@name='pick']")->item(0);
        self::assertInstanceOf(\DOMElement::class, $b, 'the Keep this shop button');
        return $b->getAttribute('value');
    }

    /** Point 25: the same token in two requests with the same prior cookies (two tabs at once): only one keeps the shop. */
    public function testTheSameSwitchTokenIsUsedOnceEvenWithTheSameCookies(): void
    {
        $shops = self::threeShops();
        $owner = $this->ownerUser();
        $mgr = $this->uiUser('people_manager');
        (new StaffAdmin(self::$db))->setDefaultShop(Caller::staff($mgr['id']), $owner['id'], $shops['vapeandgo'], '');
        $web = $this->signIn($owner);
        $token = self::keepToken($web->get('/ui/profit/real'));
        $prior = $web->cookies;
        $first = $web->get('/ui/profit/real', ['store' => (string) $shops['electrofag'], 'pick' => $token]);
        self::assertSame(303, $first->status, 'the first request keeps the shop: ' . $first->describe());
        // the second request carries the cookies the first one started with (sent at the same moment)
        $web->cookies = $prior;
        $second = $web->get('/ui/profit/real', ['store' => (string) $shops['vapebig'], 'pick' => $token]);
        self::assertSame(200, $second->status, 'the same token a second time keeps nothing, whatever cookies it carries: ' . $second->describe());
        self::assertArrayNotHasKey(StoreChoice::COOKIE, $web->cookies, 'no shop kept by the second request');
        self::assertNotNull(self::$db->value('SELECT pick_ms FROM staff_session WHERE staff_user_id = ? AND revoked = 0 ORDER BY created_at DESC LIMIT 1', [$owner['id']]),
            'the token is used up on the session\'s row');
    }

    /** @return array{code: int, out: string} */
    private static function ownerCli(string ...$args): array
    {
        $root = dirname(__DIR__, 3);
        $p = proc_open([PHP_BINARY, '-d', 'memory_limit=256M', "{$root}/bin/owner_view.php", '--db=' . TestDb::name(), ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        self::assertIsResource($p);
        $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return ['code' => proc_close($p), 'out' => $out];
    }

    /**
     * New Medium (add): a retry succeeds only for the account as the add made it (switched on, the job alone, Vape and Go shown first); after an
     * undo (the job ended, the account off) the same address is refused unless --re-enrol, which gives the VERIFIED prior holder the job back
     * keeping his own password.
     */
    public function testAddRetryIsVerifiedAndThePriorHolderCanBeReEnrolled(): void
    {
        $shops = self::threeShops();
        self::switchOwner(true);
        $add = static fn (string ...$extra): array => self::ownerCli('--add', '--email=owner.f2@test.example', '--name=Owner F2', '--apply', ...$extra);
        $first = $add();
        self::assertSame(0, $first['code'], $first['out']);
        $id = (int) self::$db->value("SELECT id FROM staff_user WHERE email = 'owner.f2@test.example'");
        // the account switched off by hand, the job still held: a retry is NOT "already"
        self::$db->exec('UPDATE staff_user SET is_active = 0 WHERE id = ?', [$id]);
        $off = $add();
        self::assertNotSame(0, $off['code'], 'a retry for a switched-off account that keeps the job: refused: ' . $off['out']);
        self::$db->exec('UPDATE staff_user SET is_active = 1 WHERE id = ?', [$id]);
        self::assertSame(0, $add()['code'], 'as the add made it: the retry writes nothing and succeeds');
        // the undo: the job ended, the account off; then the same address
        $hash = (string) self::$db->value('SELECT password_hash FROM staff_user WHERE id = ?', [$id]);
        (new StaffAdmin(self::$db))->endLimitedJob(Caller::system('owner_view'), $id, 'CW-1198 F2 test undo');
        self::assertSame([], StaffRoles::of(self::$db, $id));
        $plain = $add();
        self::assertNotSame(0, $plain['code'], 'the address exists: refused without --re-enrol: ' . $plain['out']);
        $re = $add('--re-enrol');
        self::assertSame(0, $re['code'], 'the verified prior holder re-enrolled: ' . $re['out']);
        self::assertSame(['owner_view'], StaffRoles::of(self::$db, $id), 'the job alone');
        self::assertSame(1, (int) self::$db->value('SELECT is_active FROM staff_user WHERE id = ?', [$id]), 'switched on again');
        self::assertSame($shops['vapeandgo'], (int) self::$db->value('SELECT default_channel_id FROM staff_user WHERE id = ?', [$id]));
        self::assertSame($hash, (string) self::$db->value('SELECT password_hash FROM staff_user WHERE id = ?', [$id]), 'his own password kept');
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM staff_user WHERE email = 'owner.f2@test.example'"), 'no second account');
        // someone who never held the job is never re-enrolled
        $fin = $this->uiUser('finance');
        (new StaffAdmin(self::$db))->setRoles(Caller::system('t'), $fin['id'], ['viewer'], null);
        self::$db->exec('UPDATE staff_role SET revoked_at = NOW(6) WHERE staff_user_id = ? AND revoked_at IS NULL', [$fin['id']]);
        (new StaffAdmin(self::$db))->endLimitedJob(Caller::system('owner_view'), $id, 'CW-1198 F2 test undo again');
        $never = self::ownerCli('--add', '--email=' . $fin['email'], '--name=Not Owner', '--apply', '--re-enrol');
        self::assertNotSame(0, $never['code'], 'not the prior holder: refused: ' . $never['out']);
        self::assertSame([], StaffRoles::of(self::$db, $fin['id']));
    }

    /**
     * F3 (the tester's L2): --re-enrol finds the address's own account by its e-mail exactly, never another account whose user name happens to be
     * the address (here a prior holder of the job): refused, nobody given the job.
     */
    public function testReEnrolNeverPicksAnotherAccountByItsUserName(): void
    {
        self::threeShops();
        self::switchOwner(true);
        $first = self::ownerCli('--add', '--email=owner.l2@test.example', '--name=Owner L2', '--apply');
        self::assertSame(0, $first['code'], $first['out']);
        $id = (int) self::$db->value("SELECT id FROM staff_user WHERE email = 'owner.l2@test.example'");
        (new StaffAdmin(self::$db))->endLimitedJob(Caller::system('owner_view'), $id, 'CW-1198 F3 test');
        // that prior holder's user name is the address asked for now, its e-mail another
        self::$db->exec("UPDATE staff_user SET username = 'someone.new@test.example' WHERE id = ?", [$id]);
        $re = self::ownerCli('--add', '--email=someone.new@test.example', '--name=Someone New', '--apply', '--re-enrol');
        self::assertNotSame(0, $re['code'], 'another account (its user name the address) is never re-enrolled: ' . $re['out']);
        self::assertSame([], StaffRoles::of(self::$db, $id), 'nobody given the job');
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM staff_role WHERE role = 'owner_view' AND revoked_at IS NULL"));
    }
}
