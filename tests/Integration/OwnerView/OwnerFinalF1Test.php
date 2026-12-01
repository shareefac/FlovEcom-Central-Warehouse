<?php

declare(strict_types=1);

namespace CW\Tests\Integration\OwnerView;

use CW\Auth\Permissions;
use CW\Auth\RoleMap;
use CW\Caller;
use CW\CwException;
use CW\Profit\OwnerDashboard;
use CW\Staff\StaffAdmin;
use CW\Staff\StaffRoles;
use CW\Tests\Support\KernelBrowser;
use CW\Tests\Support\OwnerViewTestCase;
use CW\Tests\Support\TestDb;
use CW\Tests\Support\UiResponse;
use CW\Ui\StoreChoice;
use CW\Ui\Words;

/**
 * CW-1198 fix round F1: the points of the two final reviews of 7bbd8bd1..f2b4b0c3 (Codex astra 7, 8, 13-15, 18-20, 25-28; Fable L2-L4, L9) that
 * a person sees on a page, a file, a sign-in or a server tool. Each test was seen failing on f2b4b0c3 on its assertion.
 */
final class OwnerFinalF1Test extends OwnerViewTestCase
{
    /** @var array<string, string> */
    private array $savedReal = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['vapeandgo', 'electrofag', 'vapebig'] as $c) {
            $this->savedReal[$c] = (string) self::$db->value('SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = ?', ['profit.real_from_' . $c]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->savedReal as $c => $json) {
            self::$db->exec('UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = ?', [$json, 'profit.real_from_' . $c]);
        }
        OwnerDashboard::$tamper = null;
        parent::tearDown();
    }

    /** The three shops, each started on $start, with a few sales days. @return array<string, int> */
    private static function shopsWithDays(string $start = '2026-11-01'): array
    {
        $shops = self::threeShops();
        foreach (array_keys($shops) as $c) {
            self::$db->exec('UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = ?', ['"' . $start . '"', 'profit.real_from_' . $c]);
        }
        foreach ($shops as $id) {
            foreach (['2026-11-03', '2026-11-04', '2026-11-10'] as $d) {
                self::$db->exec('INSERT INTO profit_day (channel_id, day, orders, units, sale_ex, cost, delivery_ex, delivery_cost, fee_cost) VALUES (?, ?, 3, 7, 9000, 6000, 600, 500, 40)',
                    [$id, $d]);
            }
        }
        return $shops;
    }

    private static function noLog(): \Closure
    {
        return static function (string $m): void {
        };
    }

    /** @return list<array<string, string>> a CSV download's rows by its header */
    private static function csvRows(UiResponse $r): array
    {
        $lines = array_values(array_filter(explode("\n", str_replace("\r", '', $r->body)), static fn (string $l): bool => $l !== ''));
        $head = str_getcsv(ltrim((string) array_shift($lines), "\u{FEFF}"));
        return array_map(static fn (string $l): array => array_combine($head, array_pad(str_getcsv($l), count($head), '')), $lines);
    }

    /** Codex 7: a one-day choice far ahead reads only that day, the chips' days (and the days before when compared), never the years between. */
    public function testOnlyTheDatesThePageNeedsAreRead(): void
    {
        $shops = self::shopsWithDays();
        $seen = [];
        OwnerDashboard::$tamper = static function (string $what, array $data) use (&$seen): array {
            if ($what === 'days') {
                $seen = $data;
            }
            return $data;
        };
        (new OwnerDashboard(self::$db, Caller::system('t'), true))->build($shops['vapeandgo'], '2028-01-01', '2028-01-01', false, '2026-11-30', '2026-11-30 12:00:00', self::noLog());
        self::assertNotSame([], $seen, 'the day set was read');
        foreach ($seen as $sid => $days) {
            self::assertArrayHasKey('2028-01-01', $days, "shop {$sid}: the day chosen");
            self::assertLessThanOrEqual(31, count($days), "shop {$sid}: the day chosen and this month's days only, never the year between: " . count($days));
        }
    }

    /** Codex 8: Today so far counts an order with an order-level refund once (sale_ex is already net of it), as Profit by order. */
    public function testTodaySoFarTakesAnOrderRefundOffOnce(): void
    {
        $vg = self::threeShops()['vapeandgo'];
        self::$db->exec("INSERT INTO sale_order (channel_id, order_ref, order_no, paid_at, day, vat_bp, units, sale_ex, order_refund_ex, snapshot_version, first_at, updated_at) "
            . "VALUES (?, 'T8', 'T8', '2026-11-30 09:00:00', '2026-11-30', 2000, 1, 8000, 2000, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))", [$vg]);
        $d = (new OwnerDashboard(self::$db, Caller::system('t'), false))->build($vg, '2026-11-30', '2026-11-30', false, '2026-11-30', '2026-11-30 12:00:00', self::noLog());
        self::assertSame(8000, $d['today']['today']['sales'], 'a £100 order less its £20 refund: £80');
    }

    /** Codex 19: each bucket is compared with ITS OWN dates moved back by the period's length (flat sales: the same figure). */
    public function testTheComparisonUsesTheSameDatesMovedBack(): void
    {
        $vg = self::threeShops()['vapeandgo'];
        $rows = [];
        for ($d = new \DateTimeImmutable('2026-07-20'); $d <= new \DateTimeImmutable('2026-11-30'); $d = $d->modify('+1 day')) {
            $rows[] = sprintf("(%d, '%s', 1, 1, 1000, 600)", $vg, $d->format('Y-m-d'));
        }
        self::$db->exec('INSERT INTO profit_day (channel_id, day, orders, units, sale_ex, cost) VALUES ' . implode(', ', $rows));
        $d = (new OwnerDashboard(self::$db, Caller::system('t'), false))->build($vg, '2026-09-28', '2026-11-30', true, '2026-11-30', '2026-11-30 12:00:00', self::noLog());
        self::assertSame('week', $d['points']['by']);
        foreach ($d['points']['list'] as $p) {
            self::assertSame($p['sales'], $p['before'], "{$p['from']}..{$p['to']}: flat daily sales compare equal");
        }
    }

    /** Codex 18: delivery per order divides by the orders of the same shop-days as the charges (from the shop's Real profit start). */
    public function testDeliveryPerOrderOverTheSameShopDays(): void
    {
        $vg = self::threeShops()['vapeandgo'];
        self::$db->exec('UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = ?', ['"2026-11-16"', 'profit.real_from_vapeandgo']);
        self::$db->exec("INSERT INTO profit_day (channel_id, day, orders, units, sale_ex, cost, delivery_ex) VALUES (?, '2026-11-02', 100, 100, 100000, 50000, 0), "
            . "(?, '2026-11-20', 100, 100, 100000, 50000, 40000)", [$vg, $vg]);
        $web = $this->signIn($this->uiUser('finance'));
        $page = $web->get('/ui/profit/dashboard', ['store' => (string) $vg, 'period' => 'choose', 'from' => '2026-11-01', 'to' => '2026-11-30']);
        self::assertSame(200, $page->status, $page->describe() . ' ' . implode(' | ', self::$log));
        self::assertStringContainsString('charged £4.00', html_entity_decode($page->text()), '£400 over the 100 orders since the start, not the 200 of the month');
    }

    /** Codex 20: the Profit by product / shop downloads carry the page's columns for the caller (by shop: delivery, expenses, Real profit). */
    public function testBreakdownDownloadsCarryThePagesColumns(): void
    {
        $shops = self::shopsWithDays();
        $web = $this->signIn($this->uiUser('finance'));
        $q = ['period' => 'choose', 'from' => '2026-11-01', 'to' => '2026-11-30'];
        $shop = self::csvRows($web->get('/ui/profit/by.csv', $q + ['by' => 'shop']));
        self::assertNotSame([], $shop);
        foreach (['delivery_charged_ex_vat', 'delivery_cost', 'delivery_after_cost', 'expenses', 'regular_costs', 'real_profit', 'units_no_price'] as $col) {
            self::assertArrayHasKey($col, $shop[0], "by shop: {$col}");
        }
        $vg = array_values(array_filter($shop, static fn (array $r): bool => $r['name'] === 'Vape and Go'))[0] ?? null;
        self::assertNotNull($vg);
        self::assertSame('18.00', $vg['delivery_charged_ex_vat'], 'three days of £6.00 charged');
        foreach (['xlsx'] as $fmt) {
            self::assertSame(200, $web->get('/ui/profit/by.' . $fmt, $q + ['by' => 'shop'])->status);
        }
        $product = $web->get('/ui/profit/by.csv', $q + ['by' => 'product', 'store' => (string) $shops['vapeandgo']]);
        self::assertStringContainsString('units_no_price', strtok($product->body, "\n"), 'by product: the missing-cost information');
    }

    /** Codex 27, Fable L3: money and margins are number cells (a loss with no apostrophe), a shop's start in its own text column. */
    public function testDownloadsHoldNumbersNotText(): void
    {
        $shops = self::shopsWithDays();
        $type = (int) self::$db->value("SELECT id FROM expense_type WHERE kind = 'expense' AND name = 'Stationery and packaging'");
        (new \CW\Expenses\Expenses(self::$db))->add(Caller::system('t'), ['shop' => $shops['vapeandgo'], 'supplier' => 'Big Bill Ltd', 'new_supplier' => true, 'type' => $type,
            'invoice_date' => '2026-11-05', 'invoice_no' => 'L3', 'net' => '1000.00', 'vat' => '0', 'note' => '']);
        $web = $this->signIn($this->uiUser('finance'));
        $q = ['period' => 'choose', 'from' => '2026-11-01', 'to' => '2026-11-30'];
        $rows = self::csvRows($web->get('/ui/profit/dashboard.csv', $q + ['table' => 'shops']));
        $vg = array_values(array_filter($rows, static fn (array $r): bool => $r['shop'] === 'Vape and Go'))[0] ?? null;
        self::assertNotNull($vg, 'the Vape and Go row');
        self::assertMatchesRegularExpression('/^-?\d+\.\d$/', $vg['margin_pct'], 'the margin a number');
        self::assertMatchesRegularExpression('/^-\d+\.\d\d$/', $vg['real_profit'], 'a loss as a number, no apostrophe');
        self::assertArrayHasKey('real_profit_note', $vg);
        $days = array_column(self::csvRows($web->get('/ui/profit/dashboard.csv', $q + ['table' => 'days'])), null, 'from');
        self::assertMatchesRegularExpression('/^-?\d+\.\d$/', $days['2026-11-03']['margin_pct'] ?? '', 'a day with sales: its margin a number');
        self::assertSame('', $days['2026-11-01']['margin_pct'] ?? 'missing', 'a day without sales: no margin (an empty cell, never "-")');
    }

    /** Codex 28: the card fees' waterfall step says "estimated" only when the payment card says so (no fees here: not estimated). */
    public function testTheCardFeesAreEstimatedOnlyWhenTheyAre(): void
    {
        $shops = self::shopsWithDays();
        $web = $this->signIn($this->uiUser('finance'));
        $page = $web->get('/ui/profit/dashboard', ['store' => (string) $shops['vapeandgo'], 'period' => 'choose', 'from' => '2026-11-01', 'to' => '2026-11-30']);
        self::assertSame(200, $page->status, $page->describe());
        $gp = null;
        foreach ((new \DOMXPath($page->dom()))->query("//*[contains(@class, 'wf-chart')]//title") ?: [] as $t) {
            $gp = str_contains((string) $t->textContent, Words::DASH['wf_gp']) ? trim((string) $t->textContent) : $gp;
        }
        self::assertNotNull($gp, 'the card fees step');
        self::assertStringNotContainsString(' - ' . Words::DASH['estimated'], $gp, 'no fee estimated: not marked');
    }

    /** Codex 13: the ordinary account tool never makes the business owner's job (it prints a password and the 2-step secret). */
    public function testCreateStaffRefusesTheLimitedJob(): void
    {
        self::switchOwner(true);
        try {
            (new StaffAdmin(self::$db))->create(Caller::system('create_staff'), 'owner.f1@test.example', ['owner_view'], self::$box, 'Owner F1');
            self::fail('create_staff made the business owner\'s job with a password');
        } catch (CwException $e) {
            self::assertSame('limited_by_signup', $e->errorCode);
        }
        self::assertNull(self::$db->value("SELECT id FROM staff_user WHERE email = 'owner.f1@test.example'"), 'no account made');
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

    /** Codex 14: a second account is never given the job while one holds it; the same account again writes nothing. */
    public function testAddRefusesASecondHolderAndARetryIsANoOp(): void
    {
        self::threeShops();
        self::switchOwner(true);
        $first = self::ownerCli('--add', '--email=owner.a@test.example', '--name=Owner A', '--apply');
        self::assertSame(0, $first['code'], $first['out']);
        $wrong = self::ownerCli('--add', '--email=owner.b@test.example', '--name=Owner B', '--apply');
        self::assertNotSame(0, $wrong['code'], 'a second holder refused: ' . $wrong['out']);
        self::assertNull(self::$db->value("SELECT id FROM staff_user WHERE email = 'owner.b@test.example'"), 'no second account');
        self::assertStringNotContainsString('owner.a@', $wrong['out'], 'the holder named by staff id, never by address');
        $again = self::ownerCli('--add', '--email=owner.a@test.example', '--name=Owner A', '--apply');
        self::assertSame(0, $again['code'], 'the same account again: ' . $again['out']);
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM staff_role WHERE role = 'owner_view' AND revoked_at IS NULL"), 'one holder');
        $id = (int) self::$db->value("SELECT id FROM staff_user WHERE email = 'owner.a@test.example'");
        self::assertSame(['owner_view'], StaffRoles::of(self::$db, $id));
    }

    /** Codex 15: a stored row leaving Profit to the owner's job alone is read as the code's map (Finance keeps it; the switch off leaves a holder). */
    public function testARestoredRowWithOnlyTheOwnerJobIsNotReadAsItIs(): void
    {
        self::switchOwner(true);
        self::storedRow('profit.view', 'owner_view');
        RoleMap::load(self::$db);
        self::assertContains('finance', Permissions::holders('profit.view'), 'Finance keeps Profit');
        self::switchOwner(false);
        RoleMap::load(self::$db);
        self::assertNotSame([], Permissions::holders('profit.view'), 'the switch off still leaves a holder');
    }

    /** The "Keep this shop" button's token. */
    private static function keepToken(UiResponse $r): string
    {
        $b = (new \DOMXPath($r->dom()))->query("//form//button[@name='pick']")->item(0);
        self::assertInstanceOf(\DOMElement::class, $b, 'the Keep this shop button');
        return $b->getAttribute('value');
    }

    /** Codex 25 and Fable L4: a switch token works once (an older one never again) and for a short time; its macs never use the master key. */
    public function testAnOldSwitchLinkKeepsNothingAndTheMacsUseADerivedKey(): void
    {
        $shops = self::threeShops();
        $owner = $this->ownerUser();
        $mgr = $this->uiUser('people_manager');
        (new StaffAdmin(self::$db))->setDefaultShop(Caller::staff($mgr['id']), $owner['id'], $shops['vapeandgo'], '');
        $web = $this->signIn($owner);
        $now = time();
        StoreChoice::$clock = static fn (): int => $now;
        $old = self::keepToken($web->get('/ui/profit/real'));
        self::assertSame(303, $web->get('/ui/profit/real', ['store' => (string) $shops['electrofag'], 'pick' => $old])->status, 'the first switch is kept');
        StoreChoice::$clock = static fn (): int => $now + 5;
        $later = self::keepToken($web->get('/ui/profit/real'));
        self::assertSame(303, $web->get('/ui/profit/real', ['store' => (string) $shops['vapebig'], 'pick' => $later])->status, 'a later switch is kept');
        // the old link again: the shop for that page only, the later choice stays
        $again = $web->get('/ui/profit/real', ['store' => (string) $shops['electrofag'], 'pick' => $old]);
        self::assertSame(200, $again->status, 'an old switch link keeps nothing: ' . $again->describe());
        $sel = (new \DOMXPath($web->get('/ui/profit/real')->dom()))->query("//select[@name='store']/option[@selected]")->item(0);
        self::assertSame((string) $shops['vapebig'], $sel instanceof \DOMElement ? $sel->getAttribute('value') : '', 'the later choice stays');
        // L4: the kept shop's mac is not an HMAC with the master key itself
        $cookie = (string) ($web->cookies[StoreChoice::COOKIE] ?? '');
        self::assertSame(1, preg_match('/^(all|\d+)\.(\d+)\.([0-9a-f]{64})$/D', $cookie, $m), 'the kept shop: ' . $cookie);
        $sid = (string) self::$db->value('SELECT id FROM staff_session WHERE staff_user_id = ? AND revoked = 0 ORDER BY created_at DESC LIMIT 1', [$owner['id']]);
        self::assertNotSame(hash_hmac('sha256', 'cw_shop|' . $sid . '|' . $m[1] . '|' . $m[2], self::$uiKey), $m[3], 'never signed with the master key itself');
        // a token past its time keeps nothing either (drawn after the last one used, then used too late)
        StoreChoice::$clock = static fn (): int => $now + 10;
        $stale = self::keepToken($web->get('/ui/profit/real'));
        StoreChoice::$clock = static fn (): int => $now + 10 + StoreChoice::PICK_SECONDS + 1;
        self::assertSame(200, $web->get('/ui/profit/real', ['store' => (string) $shops['electrofag'], 'pick' => $stale])->status, 'an expired token keeps nothing');
        StoreChoice::$clock = null;
    }

    /** Codex 26: a password change made after the owner's own session limit ran out writes nothing. */
    public function testThePasswordChangeRechecksTheOwnersSessionLimits(): void
    {
        $owner = $this->ownerUser();
        $this->signIn($owner);
        $sid = (string) self::$db->value('SELECT id FROM staff_session WHERE staff_user_id = ? AND revoked = 0 ORDER BY created_at DESC LIMIT 1', [$owner['id']]);
        self::setting('session.owner_absolute_hours', '1');
        self::$db->exec('UPDATE staff_session SET created_at = NOW(6) - INTERVAL 2 HOUR WHERE id = ?', [$sid]);
        $hash = (string) self::$db->value('SELECT password_hash FROM staff_user WHERE id = ?', [$owner['id']]);
        $r = $this->loginService()->changePassword($owner['id'], $sid, '127.0.0.1', null, $owner['password'], 'A brand new long password 42');
        self::assertSame('wrong_current', $r['status'], 'the session is past the owner\'s own limit');
        self::assertSame($hash, (string) self::$db->value('SELECT password_hash FROM staff_user WHERE id = ?', [$owner['id']]), 'the password unchanged');
    }

    /** Fable L2: the Roles and permissions list still says "everyone with a job" for a task every job but the owner's holds. */
    public function testTheRolesListReadsAsBefore(): void
    {
        $web = $this->signIn($this->uiUser('reviewer'));
        $page = $web->get('/ui/reference/access');
        self::assertSame(200, $page->status, $page->describe());
        $xp = new \DOMXPath($page->dom());
        $who = null;
        foreach ($xp->query("//div[contains(@class, 'set-row') and contains(@class, 'task')]") ?: [] as $row) {
            if (trim((string) $xp->evaluate("string(.//p[@class='set-kt'])", $row)) === Words::of('PERMISSION', 'catalogue.view')) {
                $who = trim((string) $xp->evaluate("string(.//p[@class='set-kd'])", $row));
            }
        }
        self::assertSame('everyone with a job', $who);
    }

    /** Fable L9: the sign-in page has no new empty line. */
    public function testTheSignInPageHasNoNewEmptyLine(): void
    {
        $view = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Ui/views/login.php');
        self::assertStringNotContainsString("<?php endif; ?>\n\n<?php if (\$error !== null): ?>", $view);
    }
}
