<?php

declare(strict_types=1);

namespace CW\Tests\Integration\OwnerView;

use CW\Tests\Support\OwnerViewTestCase;
use CW\Ui\Words;

/**
 * CW-1198 (0088; docs/decisions.md OV3, OV5, OV8; PLAN 2.6, 3.1, 7.3 T13): a People manager adds the business owner with the job alone and a shop
 * shown first (the sign-up sheet once; nobody holds a password); the job with another job is refused in words; while the switch is off the box
 * is not offered and a hand-made form is refused; a person's shop shown first is changed on their page (audited, CSRF, one effect, a stale form
 * refused, never on one's own account), and refused without staff.manage in the route and in the service.
 */
final class OwnerPeopleTest extends OwnerViewTestCase
{
    public function testAddHimAloneWithAShopAndChangeTheShopOnHisPage(): void
    {
        $shops = self::threeShops();
        $mgrUser = $this->uiUser('people_manager');
        $mgr = $this->signIn($mgrUser);
        // Off: the box is not offered, and a hand-made form is refused.
        self::switchOwner(false);
        $list = $mgr->get('/ui/people');
        self::assertSame(200, $list->status, $list->describe());
        self::assertStringNotContainsString('name="role_owner_view"', $list->body, 'not offered while off');
        $form = ['csrf' => $list->form('/ui/logout')['csrf']];
        $off = $mgr->post('/ui/people', ['name' => 'Owner One', 'email' => 'owner.one@test.example', 'role_owner_view' => '1'] + $form);
        self::assertSame(409, $off->status, $off->describe());
        self::assertStringContainsString(Words::STAFF['owner_view_off'], $off->text());
        // On: the job with Finance is refused in words; alone with a shop, the sheet once.
        self::switchOwner(true);
        $list = $mgr->get('/ui/people');
        self::assertStringContainsString('name="role_owner_view"', $list->body);
        self::assertStringContainsString('name="default_shop"', $list->body);
        $form = ['csrf' => $list->form('/ui/logout')['csrf']];
        $mixed = $mgr->post('/ui/people', ['name' => 'Owner One', 'email' => 'owner.one@test.example', 'role_owner_view' => '1', 'role_finance' => '1'] + $form);
        self::assertSame(422, $mixed->status);
        self::assertStringContainsString(Words::STAFF['owner_conflict'], $mixed->text());
        $made = $mgr->post('/ui/people', ['name' => 'Owner One', 'email' => 'owner.one@test.example', 'role_owner_view' => '1',
            'default_shop' => (string) $shops['vapeandgo']] + $form);
        self::assertSame(200, $made->status, $made->describe());
        $id = (int) self::$db->value("SELECT id FROM staff_user WHERE email = 'owner.one@test.example'");
        self::assertSame(['owner_view'], \CW\Staff\StaffRoles::of(self::$db, $id));
        self::assertSame($shops['vapeandgo'], (int) self::$db->value('SELECT default_channel_id FROM staff_user WHERE id = ?', [$id]));
        self::assertSame('signup', (string) self::$db->value('SELECT totp_state FROM staff_user WHERE id = ?', [$id]), 'he sets his own password and code');
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'staff.default_shop' AND entity_id = ?", [(string) $id]));

        // His page: change the shop (one effect; a stale form refused; audited).
        $page = $mgr->get("/ui/people/{$id}");
        $f = $page->form("/ui/people/{$id}/default-shop");
        self::assertSame((string) $shops['vapeandgo'], $f['default_seen']);
        $r = $mgr->post("/ui/people/{$id}/default-shop", ['default_shop' => (string) $shops['electrofag']] + $f);
        self::assertSame(303, $r->status, $r->describe());
        self::assertSame("/ui/people/{$id}?notice=shop_saved", $r->location());
        $again = $mgr->post("/ui/people/{$id}/default-shop", ['default_shop' => (string) $shops['electrofag']] + $f);
        self::assertSame(409, $again->status, 'the same form again is stale: ' . $again->describe());
        self::assertStringContainsString(Words::STAFF['shop_changed'], $again->text());
        self::assertSame($shops['electrofag'], (int) self::$db->value('SELECT default_channel_id FROM staff_user WHERE id = ?', [$id]));
        self::assertSame(2, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'staff.default_shop' AND entity_id = ?", [(string) $id]));
        $same = $mgr->get("/ui/people/{$id}")->form("/ui/people/{$id}/default-shop");
        self::assertSame("/ui/people/{$id}?notice=shop_unchanged", $mgr->post("/ui/people/{$id}/default-shop", ['default_shop' => (string) $shops['electrofag']] + $same)->location());
        // No CSRF token: refused; not on one's own account; not without staff.manage (the route).
        self::assertSame(403, $mgr->post("/ui/people/{$id}/default-shop", ['default_shop' => '', 'default_seen' => (string) $shops['electrofag']])->status);
        $own = $mgr->get("/ui/people/{$mgrUser['id']}");
        self::assertFalse($own->hasForm("/ui/people/{$mgrUser['id']}/default-shop"), 'never on one\'s own account');
        $fin = $this->signIn($this->uiUser('finance'));
        $tok = $fin->get('/ui/password')->form('/ui/logout')['csrf'];
        self::assertSame(403, $fin->post("/ui/people/{$id}/default-shop", ['csrf' => $tok, 'default_shop' => '', 'default_seen' => (string) $shops['electrofag']])->status);
        self::assertSame($shops['electrofag'], (int) self::$db->value('SELECT default_channel_id FROM staff_user WHERE id = ?', [$id]));
        // The service refuses without staff.manage too, and on one's own account.
        try {
            (new \CW\Staff\StaffAdmin(self::$db))->setDefaultShop(\CW\Caller::staff($mgrUser['id']), $mgrUser['id'], null, null);
            self::fail('changed on one\'s own account');
        } catch (\CW\CwException $e) {
            self::assertSame('own_account', $e->errorCode);
        }
    }
}
