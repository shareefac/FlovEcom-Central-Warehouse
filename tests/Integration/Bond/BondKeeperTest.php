<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Bond;

use CW\Auth\Permissions;
use CW\Auth\RoleMap;
use CW\Auth\Sessions;
use CW\Caller;
use CW\Chat\ChatPeople;
use CW\Staff\StaffAdmin;
use CW\Staff\StaffRoles;
use CW\Staff\StaffSessions;
use CW\Tests\Support\KernelBrowser;
use CW\Tests\Support\OwnerViewTestCase;
use CW\Tests\Support\TestDb;
use CW\Ui\Kernel;
use CW\Ui\Route;
use CW\Ui\Sections;
use CW\Ui\Words;

/**
 * CW-1279 B3 (PLAN s10, R3-12; the Codex review of the bond plan, #15, #20, #21; docs/decisions.md BW21-BW26): the bond keeper's job, a limited
 * job with ITS OWN ceiling (bond.view + bond.record), switch (staff.bond_keeper), open-to-all routes (Home, the password, sign-out: never the
 * chat or the Profit drill-down), session limits (the global ones) and chat rule (never a chat person); held alone; a 6-digit code always;
 * sessions bound to WHICH limited job they were issued for (keeper -> owner_view ends them). Both limited jobs held by different people at
 * once; the business owner's server tool and undo touch the owner's job only.
 */
final class BondKeeperTest extends OwnerViewTestCase
{
    /** The keeper's routes, BY HAND (never generated from the router): HOME, OWN, READ (a GET of the bond), ACT (a bond record's POST). */
    private const HAND = [
        'GET /ui/login' => 'PUBLIC', 'POST /ui/login' => 'PUBLIC', 'GET /ui/logout' => 'PUBLIC', 'GET /ui/enrol' => 'PUBLIC', 'POST /ui/enrol' => 'PUBLIC',
        'GET /ui/new-code' => 'PUBLIC', 'POST /ui/new-code' => 'PUBLIC',
        'POST /ui/logout' => 'OWN', 'GET /ui/password' => 'OWN', 'POST /ui/password' => 'OWN',
        'GET /ui' => 'HOME', 'GET /ui/' => 'HOME',
        'GET /ui/bond' => 'READ', 'GET /ui/bond/by-item' => 'READ', 'GET /ui/bond/stock.csv' => 'READ', 'GET /ui/bond/journal' => 'READ',
        'GET /ui/bond/journal.csv' => 'READ', 'GET /ui/bond/put-ins' => 'READ', 'GET /ui/bond/put-ins/new' => 'READ', 'GET /ui/bond/put-ins/{id}' => 'READ',
        'GET /ui/bond/take-outs' => 'READ', 'GET /ui/bond/take-outs.csv' => 'READ', 'GET /ui/bond/take-outs/new' => 'READ', 'GET /ui/bond/take-outs/{id}' => 'READ',
        'GET /ui/bond/moves' => 'READ', 'GET /ui/bond/moves/new' => 'READ', 'GET /ui/bond/moves/{id}' => 'READ', 'GET /ui/bond/corrections/{id}' => 'READ',
        'GET /ui/bond/counts' => 'READ', 'GET /ui/bond/counts/{id}' => 'READ', 'GET /ui/bond/release' => 'READ', 'GET /ui/bond/places' => 'READ',
        'GET /ui/bond/places/labels.pdf' => 'READ', 'GET /ui/bond/items' => 'READ',
        // CW-1306 (BE1): what the record forms' dropdowns are answered (never the items to allow: bond.setup)
        'GET /ui/bond/choices/products' => 'READ', 'GET /ui/bond/choices/places' => 'READ', 'GET /ui/bond/choices/scan' => 'READ',
        'POST /ui/bond/put-ins' => 'ACT', 'POST /ui/bond/take-outs' => 'ACT', 'POST /ui/bond/moves' => 'ACT', 'POST /ui/bond/counts' => 'ACT',
        'POST /ui/bond/counts/{id}/post' => 'ACT', 'POST /ui/bond/counts/{id}/abandon' => 'ACT',
    ];

    /** The stored rows these tests change beyond OwnerViewTestCase::PERMS (saved and put back; a row that was not there removed again). */
    private const MY_PERMS = ['bond.view', 'bond.record', 'bond.setup', 'bond.correct', 'reports.view'];
    /** @var array<string, ?string> */
    private array $myRows = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::MY_PERMS as $perm) {
            $v = self::$db->value('SELECT roles FROM role_permission WHERE permission = ?', [$perm]);
            $this->myRows[$perm] = $v === null ? null : (string) $v;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->myRows as $perm => $roles) {
            if ($roles === null) {
                self::$db->exec('DELETE FROM role_permission WHERE permission = ?', [$perm]);
            } else {
                self::storedRow($perm, $roles);
            }
        }
        $this->myRows = [];
        parent::tearDown();
    }

    private static function switchKeeper(bool $on): void
    {
        self::setting('staff.bond_keeper', $on ? '"on"' : '"off"');
    }

    /** A person with the bond keeper's job alone (made as the People page gives it: the account first, then the job, its switch on). */
    private function keeperUser(): array
    {
        self::switchKeeper(true);
        return $this->uiUser('bond_keeper');
    }

    private static function sessionRow(KernelBrowser $web): array
    {
        $id = hash('sha256', (string) ($web->cookies['cw_session'] ?? self::fail('no session')));
        return self::$db->one('SELECT for_limited, code_at, revoked FROM staff_session WHERE id = ?', [$id]) ?? self::fail('no session row');
    }

    public function testItsOwnCeilingSwitchAndRulesOfAJobHeldAlone(): void
    {
        self::assertSame(['owner_view', 'bond_keeper'], Permissions::LIMITED);
        self::assertSame(['bond.view', 'bond.record'], Permissions::BOND_KEEPER_TASKS);
        // held alone: with a working job, and with the other limited job
        $e = self::refused(422, 'role_conflict', static fn () => Permissions::checkRoleSet(['bond_keeper', 'stock_controller']));
        self::assertSame('bond_keeper', $e->detail['limited']);
        self::refused(422, 'role_conflict', static fn () => Permissions::checkRoleSet(['bond_keeper', 'owner_view']));
        self::assertSame(['bond_keeper'], Permissions::checkRoleSet(['bond_keeper']));
        // the Roles page: never a third task (a ".view" one included), never the bond taken from it, never the bond left to the limited jobs
        self::assertContains('bond_keeper_job', Permissions::problems('bond.setup', ['stock_controller', 'bond_keeper']));
        self::assertContains('bond_keeper_job', Permissions::problems('bond.correct', ['stock_controller', 'bond_keeper']));
        self::assertContains('bond_keeper_job', Permissions::problems('reports.view', [...Permissions::defaults()['reports.view'], 'bond_keeper']));
        self::assertContains('bond_keeper_job', Permissions::problems('profit.view', ['finance', 'owner_view', 'bond_keeper']));
        self::assertContains('owner_view_job', Permissions::problems('bond.view', ['stock_controller', 'bond_keeper', 'owner_view']));
        self::assertContains('required', Permissions::problems('bond.view', ['stock_controller']));
        self::assertContains('no_holders', Permissions::problems('bond.record', ['bond_keeper']));
        self::assertSame([], Permissions::problems('bond.record', ['stock_controller', 'bond_keeper']));
        // the read: whatever a stored row says, it holds its two and nothing else
        self::storedRow('bond.setup', 'stock_controller,bond_keeper');
        self::storedRow('bond.correct', 'stock_controller,bond_keeper');
        self::overbroadRows();
        foreach (['catalogue.view', 'reference.view', 'documents.view', 'staff.manage', 'purchasing.view'] as $perm) {
            $now = (string) self::$db->value('SELECT roles FROM role_permission WHERE permission = ?', [$perm]);
            self::storedRow($perm, $now . ',bond_keeper');
        }
        self::switchKeeper(true);
        self::switchOwner(true);
        RoleMap::load(self::$db);
        self::assertSame(['bond.view', 'bond.record'], Permissions::permissionsOf(['bond_keeper']), 'its two, whatever the rows say');
        self::assertSame(['profit.view', 'delivery.view', 'expenses.view'], Permissions::permissionsOf(['owner_view']));
        // each job's switch is its own
        self::switchOwner(false);
        RoleMap::load(self::$db);
        self::assertSame(['bond.view', 'bond.record'], Permissions::permissionsOf(['bond_keeper']));
        self::assertSame([], Permissions::permissionsOf(['owner_view']), 'the owner\'s switch off: the owner holds nothing');
        self::assertFalse(Permissions::limitedOn('owner_view'));
        self::assertTrue(Permissions::limitedOn('bond_keeper'));
        self::switchKeeper(false);
        self::switchOwner(true);
        RoleMap::load(self::$db);
        self::assertSame([], Permissions::permissionsOf(['bond_keeper']), 'the keeper\'s switch off: the keeper holds nothing');
        self::assertSame(['profit.view', 'delivery.view', 'expenses.view'], Permissions::permissionsOf(['owner_view']));
        self::assertSame(['owner_view' => true, 'bond_keeper' => false], RoleMap::switches(self::$db));

        // Given only while ITS switch is on (the owner's on, the keeper's off: refused; and the other way round)
        $person = $this->uiUser('viewer');
        $manager = $this->uiUser('people_manager');
        $admin = new StaffAdmin(self::$db);
        self::refused(409, 'bond_keeper_off', static fn () => $admin->setRoles(Caller::staff($manager['id']), $person['id'], ['bond_keeper'], null));
        self::switchKeeper(true);
        self::switchOwner(false);
        self::refused(409, 'owner_view_off', static fn () => $admin->setRoles(Caller::staff($manager['id']), $person['id'], ['owner_view'], null));
        self::assertSame('changed', $admin->setRoles(Caller::staff($manager['id']), $person['id'], ['bond_keeper'], null)['result']);
        // never made with a password the operator sees, never through a request
        self::refused(422, 'limited_by_signup', fn () => $admin->create(Caller::system('bond_test'), 'keeper.pw@test.example', ['bond_keeper'], self::$box, 'Keeper Pw'));
        self::assertSame(['bond_keeper'], StaffRoles::of(self::$db, $person['id']));
    }

    public function testTheKeeperSignsInWithItsCodeAndReachesOnlyTheBond(): void
    {
        $keeper = $this->keeperUser();
        $web = $this->signIn($keeper);
        $s = self::sessionRow($web);
        self::assertSame(Permissions::LIMITED_BITS['bond_keeper'], (int) $s['for_limited'], 'the session records the keeper\'s job');
        self::assertNotNull($s['code_at'], 'with its checked code');
        $home = $web->get('/ui/');
        self::assertSame(303, $home->status, $home->describe());
        self::assertSame('/ui/bond', $home->location(), 'Home sends the keeper to the bond');
        self::assertSame(200, $web->get('/ui/bond')->status);
        self::assertSame(200, $web->get('/ui/password')->status);
        // never the set-up, the shops' switch, a correction; never the warehouse here, items, settings, profit, chat
        foreach (['/ui/bond/shops', '/ui/items/cards', '/ui/stock', '/ui/reference/settings', '/ui/people', '/ui/profit', '/ui/profit/dashboard', '/ui/documents'] as $path) {
            self::assertSame(403, $web->get($path)->status, $path);
        }
        $r = $web->get('/ui/profit/not-billed');
        self::assertSame(403, $r->status, 'the owner\'s open-to-all drill-down is not the keeper\'s');
        self::assertStringContainsString(Words::say('UI', 'keeper_refused', Words::ROLE['bond_keeper']), $r->text());
        $token = $this->token2($web);
        foreach (['/ui/chat/poll', '/ui/chat/send', '/ui/bond/places', '/ui/bond/items', '/ui/bond/shops', '/ui/bond/lines/1/correct'] as $path) {
            self::assertSame(403, $web->post($path, ['csrf' => $token])->status, "POST {$path}");
        }
        self::assertSame(403, $web->get('/ui/chat/people')->status);
        // its menu: the Bond section only, the bond's phone bar; no Home, no prices
        $f = Sections::frame(['bond_keeper'], [], '/ui/bond');
        self::assertSame(['bond'], array_column($f['nav'], 'key'));
        self::assertSame(['Bond stock', 'Take out', 'Count', 'More'], array_column($f['phone'], 'label'));
        self::assertNotContains('bond_shops', array_column(Sections::visible(['bond_keeper'])['bond']['bond_setup']['pages'], 'key'), 'the switch is the stock controller\'s');
        self::assertStringNotContainsString('£', $web->get('/ui/bond')->text(), 'no money on the bond pages');
        // not a chat person, chat on or off
        self::setting('chat.mode', '"on"');
        self::$db->exec("UPDATE staff_user SET totp_state = 'own' WHERE id = ?", [$keeper['id']]);
        self::assertFalse(ChatPeople::is(self::$db, $keeper['id']), 'the keeper is never a chat person');
        self::assertStringNotContainsString('data-chat', $web->get('/ui/bond')->body, 'no chat on its pages');
        // its switch off: it holds nothing (no page, Home says so)
        self::switchKeeper(false);
        self::assertSame(403, $web->get('/ui/bond')->status);
        self::assertSame(403, $web->get('/ui/')->status);
        // the code always: 2-step switched off for everyone still asks the keeper's code
        self::switchKeeper(true);
        self::codeOff('+1 day');
        $plain = $this->signInWithoutCode($keeper, $this->browser());
        self::assertNotSame(303, $plain->status, 'no session without the code: ' . $plain->describe());
    }

    /** The session-bound CSRF token from a page the keeper may open. */
    private function token2(KernelBrowser $web): string
    {
        $t = $web->get('/ui/password')->form('/ui/logout')['csrf'] ?? '';
        self::assertNotSame('', $t);
        return $t;
    }

    public function testEveryRouteNotListedForTheKeeperIsRefused(): void
    {
        $routes = [];
        foreach ($this->kernel()->router()->routes() as $route) {
            $routes[$route->method . ' ' . $route->pattern] = $route;
        }
        self::assertSame([], array_values(array_diff(array_keys(self::HAND), array_keys($routes))), 'every route of the hand list exists');
        self::assertSame(['GET /ui', 'GET /ui/', 'GET /ui/password', 'POST /ui/password', 'POST /ui/logout'], Kernel::BOND_KEEPER_ANY);
        self::assertSame(Kernel::BOND_KEEPER_ANY, Kernel::limitedAny(['bond_keeper']));
        self::assertSame(Kernel::LIMITED_ANY, Kernel::limitedAny(['owner_view']));
        self::assertSame(['GET /ui', 'GET /ui/', 'GET /ui/password', 'POST /ui/password', 'POST /ui/logout'], Kernel::limitedAny(['bond_keeper', 'owner_view']),
            'two limited jobs (SQL only): what both lists name');
        $keeper = $this->keeperUser();
        foreach (['code' => static function (): void {
        }, 'overbroad' => function (): void {
            self::overbroadRows();
            foreach (['bond.setup', 'bond.correct', 'catalogue.view', 'reference.view', 'documents.view', 'staff.manage', 'reports.view'] as $perm) {
                $now = (string) (self::$db->value('SELECT roles FROM role_permission WHERE permission = ?', [$perm]) ?? implode(',', Permissions::defaults()[$perm]));
                self::storedRow($perm, $now . ',bond_keeper');
            }
        }] as $variant => $rows) {
            $rows();
            $web = $this->signIn($keeper, new KernelBrowser($this->kernel()));
            $token = $this->token2($web);
            $before = self::checksums();
            $opened = [];
            foreach ($routes as $key => $route) {
                $class = self::HAND[$key] ?? null;
                if ($class === 'PUBLIC' || $class === 'OWN') {
                    continue;
                }
                $path = (string) preg_replace('/\{[a-z_]+\}/', '1', $route->pattern);
                $r = $route->method === 'GET' ? $web->get($path) : $web->post($path, ['csrf' => $token]);
                if ($class === 'HOME') {
                    self::assertSame('/ui/bond', $r->location(), "{$variant} {$key}");
                    continue;
                }
                if ($class === 'READ' || $class === 'ACT') {
                    self::assertNotSame(403, $r->status, "{$variant} {$key}: " . $r->describe());
                    self::assertLessThan(500, $r->status, "{$variant} {$key}: " . $r->describe() . ' ' . implode(' | ', self::$log));
                    continue;
                }
                if ($r->status !== 403) {
                    $opened[] = "{$key} ({$r->status})";
                } elseif ($route->access === Route::ANY) {
                    self::assertStringContainsString(Words::say('UI', 'keeper_refused', Words::ROLE['bond_keeper']), $r->text(), "{$variant} {$key}");
                }
            }
            self::assertSame([], $opened, "{$variant}: every route not listed for the keeper is refused");
            self::assertSame($before, self::checksums(), "{$variant}: nothing changed (no bond yet: every form refused)");
            self::assertSame(0, (int) self::sessionRow($web)['revoked'], "{$variant}: still signed in");
        }
    }

    /**
     * CW-1306 (BE4): the bond keeper sees no stock figure of the warehouse here on a put-in's product list, nor beside its units, whatever the stored rows
     * say; the stock controller does. What the BOND holds the keeper sees, as on its stock page.
     */
    public function testTheKeepersPutInListSaysNoFigureOfTheWarehouseHere(): void
    {
        $sys = Caller::system('bond_test');
        $svc = new \CW\Bond\BondService(self::$db, $this->stock, fn (): \DateTimeImmutable => $this->now);
        $svc->createWarehouse($sys, 'BOND', 'Bonded warehouse', 'the HMRC trial');
        $svc->addBay($sys, 'A', 2, 0, 'the first bay');
        $sku = $this->item('strict', 7383, 'Elux Banana Ice 20mg');
        $svc->admit($sys, $sku);
        $place = (int) self::$db->value("SELECT id FROM bond_place WHERE code = 'A1'");
        $svc->putIn($sys, bin2hex(random_bytes(16)), [['sku_id' => $sku, 'place_id' => $place, 'qty' => 60]]); // 7,323 left here
        $code = sprintf('CW-%06d', $sku);
        $keeper = $this->keeperUser();
        foreach (['code' => false, 'overbroad' => true] as $variant => $wide) {
            if ($wide) {
                self::overbroadRows();
                self::storedRow('catalogue.view', implode(',', Permissions::defaults()['catalogue.view']) . ',bond_keeper');
            }
            $web = $this->signIn($keeper, new KernelBrowser($this->kernel()));
            $t = $this->token2($web);
            $list = $web->get('/ui/bond/choices/products', ['kind' => 'put_in']);
            self::assertSame(200, $list->status, $list->describe());
            self::assertStringContainsString('Elux Banana Ice 20mg', $list->text(), 'the item is offered');
            $form = $web->get('/ui/bond/put-ins/new', ['sku' => (string) $sku]);
            $refused = $web->post('/ui/bond/put-ins', ['csrf' => $t, 'form_key' => bin2hex(random_bytes(16)), 'rows' => '3', 'item_1' => $code, 'place_1' => 'Z9', 'qty_1' => '1']);
            self::assertSame(422, $refused->status, $refused->describe());
            foreach (['the list' => $list, 'the form' => $form, 'the refused form' => $refused] as $what => $page) {
                self::assertSame(0, preg_match('/7,?323/', $page->body), "{$variant}: {$what} says nothing of the stock here, not even to the script");
            }
            self::assertStringContainsString(Words::say('BOND', 'n_in_bond', '60'), $web->get('/ui/bond/choices/products', ['kind' => 'take_out'])->text(), 'what the bond holds, it sees');
        }
        $controller = $this->signIn($this->uiUser('stock_controller'));
        self::assertStringContainsString(Words::say('BOND', 'n_here', '7,323'), $controller->get('/ui/bond/choices/products', ['kind' => 'put_in'])->text());
        self::assertStringContainsString(Words::say('BOND', 'of_here', '7,323'), $controller->get('/ui/bond/put-ins/new', ['sku' => (string) $sku])->text());
    }

    /**
     * CW-1306, the fix round (BE24; tester 1, 4): changing the number in ?sku= told the keeper the name of any CW item. A form names only an item the bond may
     * hold or holds: on all three forms, from the release list, and when a refused form comes back.
     */
    public function testAFormNamesOnlyWhatTheBondMayHoldOrHolds(): void
    {
        $sys = Caller::system('bond_test');
        $svc = new \CW\Bond\BondService(self::$db, $this->stock, fn (): \DateTimeImmutable => $this->now);
        $svc->createWarehouse($sys, 'BOND', 'Bonded warehouse', 'the HMRC trial');
        $svc->addBay($sys, 'A', 2, 0, 'the first bay');
        $place = (int) self::$db->value("SELECT id FROM bond_place WHERE code = 'A1'");
        $ours = $this->item('strict', 100, 'Elux Banana Ice 20mg');
        $svc->admit($sys, $ours);
        $svc->putIn($sys, bin2hex(random_bytes(16)), [['sku_id' => $ours, 'place_id' => $place, 'qty' => 60]]);
        $secret = $this->item('strict', 7383, 'Secret New Line 5mg');
        $web = $this->signIn($this->keeperUser(), new KernelBrowser($this->kernel()));
        $t = $this->token2($web);
        foreach (['put-ins' => [], 'take-outs' => [], 'moves' => [], 'take-outs?release' => ['release' => '1']] as $path => $more) {
            $form = $web->get('/ui/bond/' . strtok($path, '?') . '/new', ['sku' => (string) $secret] + $more);
            self::assertSame(200, $form->status, $form->describe());
            self::assertStringNotContainsString('Secret New Line', $form->body, $path);
            self::assertSame('', $form->form('/ui/bond/' . strtok($path, '?'))['item_1'] ?? null, "{$path}: as if no item was named");
            self::assertStringContainsString('Elux Banana Ice 20mg', $web->get('/ui/bond/' . strtok($path, '?') . '/new', ['sku' => (string) $ours] + $more)->body);
        }
        $code = sprintf('CW-%06d', $secret);
        foreach (['put-ins' => ['place_1' => 'A1'], 'take-outs' => ['place_1' => 'A1'], 'moves' => ['from_1' => 'A1', 'to_1' => 'A2']] as $path => $places) {
            $refused = $web->post('/ui/bond/' . $path, ['csrf' => $t, 'form_key' => bin2hex(random_bytes(16)), 'rows' => '3', 'item_1' => $code, 'qty_1' => '1'] + $places);
            self::assertGreaterThanOrEqual(400, $refused->status, $refused->describe());
            self::assertLessThan(500, $refused->status, $refused->describe());
            self::assertStringNotContainsString('Secret New Line', $refused->body, "{$path}, refused");
            self::assertSame($code, $refused->form('/ui/bond/' . $path)['item_1'] ?? null, 'what was typed comes back');
        }
        // who sees the items sees this one as before
        self::assertStringContainsString('Secret New Line 5mg', $this->signIn($this->uiUser('stock_controller'), new KernelBrowser($this->kernel()))->get('/ui/bond/put-ins/new', ['sku' => (string) $secret])->body);
        // still in the bond though no longer allowed: what the bond holds, the keeper sees (another item allowed: else there is no form at all)
        $svc->admit($sys, $this->item('strict', 5, 'Cola Ice 20mg'));
        self::$db->exec("UPDATE bond_item SET withdrawn_at = NOW(6), withdrawn_actor = 'system:test', withdraw_reason = 'the test' WHERE sku_id = ?", [$ours]);
        self::assertStringContainsString('Elux Banana Ice 20mg', $web->get('/ui/bond/take-outs/new', ['sku' => (string) $ours])->body);
    }

    public function testBothJobsHeldByDifferentPeopleAtOnce(): void
    {
        self::switchOwner(true);
        $keeper = $this->keeperUser();
        $owner = $this->ownerUser();
        $webK = $this->signIn($keeper);
        $webO = $this->signIn($owner);
        self::assertSame('/ui/bond', $webK->get('/ui/')->location());
        self::assertSame('/ui/profit/dashboard', $webO->get('/ui/')->location());
        self::assertSame(403, $webO->get('/ui/bond')->status, 'the owner never sees the bond');
        self::assertSame(403, $webK->get('/ui/profit')->status, 'the keeper never sees the profit');
        self::assertSame(1, (int) self::sessionRow($webO)['for_limited']);
        self::assertSame(2, (int) self::sessionRow($webK)['for_limited']);
        // chat: the owner is a chat person (the owner's Q1), the keeper never
        self::setting('chat.mode', '"on"');
        self::$db->exec("UPDATE staff_user SET totp_state = 'own' WHERE id IN (?, ?)", [$owner['id'], $keeper['id']]);
        self::assertTrue(ChatPeople::is(self::$db, $owner['id']));
        self::assertFalse(ChatPeople::is(self::$db, $keeper['id']));
        self::assertNotSame(403, $webO->get('/ui/chat/people')->status);
        self::assertSame(403, $webK->get('/ui/chat/people')->status);
        // the owner's server tool sees the owner only: its status lists one holder, its undo ends the owner and never the keeper
        $status = self::cli('--status');
        self::assertStringContainsString("holder {$owner['id']} ", $status['out']);
        self::assertStringNotContainsString("holder {$keeper['id']} ", $status['out'], 'a keeper is never the owner\'s holder');
        $end = self::cli('--end-all', '--reason=CW-1279 both jobs test', '--apply');
        self::assertSame(0, $end['code'], $end['err'] . $end['out']);
        self::assertSame([], StaffRoles::of(self::$db, $owner['id']));
        self::assertSame(['bond_keeper'], StaffRoles::of(self::$db, $keeper['id']), 'the keeper keeps the job');
        self::assertSame(1, (int) self::$db->value('SELECT is_active FROM staff_user WHERE id = ?', [$keeper['id']]), 'and stays switched on');
        self::assertSame(200, $webK->get('/ui/bond')->status, 'and signed in');
        // the owner's enrolment: a keeper is never taken for a holder; ending the owner's job of the keeper does nothing
        $made = (new StaffAdmin(self::$db))->enrolOnlyHolder(Caller::system('bond_test'), 'owner.two@test.example', 'Owner Two', self::$box, null);
        self::assertSame('added', $made['result'], 'the keeper is not an owner holder');
        self::assertSame('none', (new StaffAdmin(self::$db))->endLimitedJob(Caller::system('bond_test'), $keeper['id'], 'not the owner')['result']);
        self::assertSame(['bond_keeper'], StaffRoles::of(self::$db, $keeper['id']));
        // the keeper's own end (a People manager's or the server's), audited as the keeper's
        $r = (new StaffAdmin(self::$db))->endLimitedJob(Caller::system('bond_test'), $keeper['id'], 'the keeper left', Permissions::BOND_KEEPER);
        self::assertSame('ended', $r['result']);
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'staff.bond_keeper_end' AND entity_id = ?", [(string) $keeper['id']]));
        self::assertSame(303, $webK->get('/ui/bond')->status, 'its sessions ended');
    }

    public function testMovingOnePersonBetweenTheJobsEndsEverySessionEachTime(): void
    {
        self::switchOwner(true);
        $person = $this->keeperUser();
        $manager = $this->uiUser('people_manager');
        $admin = new StaffAdmin(self::$db);
        $steps = [
            [['bond_keeper'], ['owner_view'], '/ui/profit/dashboard'],
            [['owner_view'], ['bond_keeper'], '/ui/bond'],
            [['bond_keeper'], ['viewer'], null],
            [['viewer'], ['bond_keeper'], '/ui/bond'],
        ];
        foreach ($steps as [$from, $to, $lands]) {
            $web = $this->signIn($person);
            self::assertSame(Permissions::limitedMask($from), (int) self::sessionRow($web)['for_limited'], implode(',', $from));
            $r = $admin->setRoles(Caller::staff($manager['id']), $person['id'], $to, $from);
            self::assertSame('changed', $r['result']);
            self::assertSame(0, self::liveSessions($person['id']), implode(',', $from) . ' -> ' . implode(',', $to) . ': every session ended');
            self::assertSame(303, $web->get('/ui/password')->status, 'the old cookie is signed out');
            $audit = json_decode((string) self::$db->value("SELECT detail FROM audit_log WHERE action = 'staff.roles' AND entity_id = ? ORDER BY id DESC LIMIT 1",
                [(string) $person['id']]), true);
            self::assertArrayHasKey('sessions_ended', $audit, 'the audit says the sessions ended');
            if ($lands !== null) {
                self::assertSame($lands, $this->signIn($person)->get('/ui/')->location());
            }
        }
        // A restore by SQL (keeper -> owner_view, both limited, hasLimited() true on both sides): the session issued for the keeper ends on sight.
        $web = $this->signIn($person);
        self::assertSame(2, (int) self::sessionRow($web)['for_limited']);
        $sid = hash('sha256', (string) $web->cookies['cw_session']);
        self::$db->exec("UPDATE staff_role SET revoked_at = NOW(6) WHERE staff_user_id = ? AND role = 'bond_keeper' AND revoked_at IS NULL", [$person['id']]);
        self::$db->exec("INSERT INTO staff_role (staff_user_id, role) VALUES (?, 'owner_view')", [$person['id']]);
        $r = $web->get('/ui/profit/dashboard');
        self::assertSame(303, $r->status, 'a keeper\'s session never opens the owner\'s pages');
        self::assertSame(1, (int) self::$db->value('SELECT revoked FROM staff_session WHERE id = ?', [$sid]), 'the session ended on sight');
        self::assertSame(0, StaffAdmin::endSessionsOnLimitedChange(self::$db, new Sessions(self::$db), $person['id'], ['bond_keeper'], ['bond_keeper']));
    }

    public function testTheKeepersSessionsKeepTheGlobalLimitsAndItsDevices(): void
    {
        // the global limits two days away / ten days in all; the owner's own one day / a week
        self::setting('session.idle_minutes', '2880');
        self::setting('session.absolute_hours', '240');
        self::setting('session.owner_idle_minutes', '1440');
        self::setting('session.owner_absolute_hours', '168');
        $s = new Sessions(self::$db);
        self::assertSame(['idle' => 2880 * 60, 'absolute' => 240 * 3600], $s->limitsOf(Permissions::LIMITED_BITS['bond_keeper']));
        self::assertSame(['idle' => 1440 * 60, 'absolute' => 168 * 3600], $s->limitsOf(Permissions::LIMITED_BITS['owner_view']));
        self::assertSame(['idle' => 1440 * 60, 'absolute' => 168 * 3600], $s->limitsOf(3), 'two jobs (SQL only): the stricter of each');
        $keeper = $this->keeperUser();
        $web = $this->browser();
        $form = $web->get('/ui/login')->form('/ui/login');
        self::$db->exec('UPDATE staff_user SET totp_last_step = NULL WHERE id = ?', [$keeper['id']]);
        $in = $web->post('/ui/login', ['csrf' => $form['csrf'], 'email' => $keeper['email'], 'password' => $keeper['password'], 'code' => self::code($keeper['secret'])]);
        self::assertSame(303, $in->status, $in->describe());
        self::assertStringContainsString('Max-Age=' . (240 * 3600), (string) $in->setCookie('cw_session'), 'the global absolute limit, not the owner\'s week');
        $id = hash('sha256', (string) $web->cookies['cw_session']);
        self::$db->exec('UPDATE staff_session SET last_seen_at = NOW(6) - INTERVAL 25 HOUR WHERE id = ?', [$id]);
        self::assertSame(200, $web->get('/ui/bond')->status, 'away 25 hours: still live (the owner\'s day is not the keeper\'s)');
        self::assertCount(1, StaffSessions::live(self::$db, $keeper['id'], $s), 'its device is listed');
        self::$db->exec('UPDATE staff_session SET last_seen_at = NOW(6) - INTERVAL 49 HOUR WHERE id = ?', [$id]);
        self::assertSame(303, $web->get('/ui/bond')->status, 'away 49 hours: ended (the global two days)');
        // a session made without a checked code never opens a keeper's page, nor is it listed
        $made = $s->create($keeper['id'], '198.51.100.9', null, false);
        self::assertNull($s->resolve($made['token']));
        self::assertSame([], StaffSessions::live(self::$db, $keeper['id'], new Sessions(self::$db)));
    }

    /** @return array{code: int, out: string, err: string} bin/owner_view.php on this test schema */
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
}
