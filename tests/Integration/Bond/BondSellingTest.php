<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Bond;

use CW\Availability;
use CW\Bond\BondSwitch;
use CW\Bond\ReleaseList;
use CW\Caller;
use CW\ChannelAdmin;
use CW\Clock;
use CW\Invariants;
use CW\Purchasing;
use CW\Reorder\DemandMath;
use CW\Reorder\SalesFold;
use CW\Settings;
use CW\SiteWriter\SiteView;
use CW\Tests\Support\BondTestCase;
use CW\Tests\Support\TestDb;
use DateTimeImmutable;

/**
 * CW-1279 B2, the selling side (PLAN s6, s7, s18 R3-3, R3-4, R3-8, R3-9; Codex round 1 #2 #3 #5 #6 #22 #23). The owner, 18 Dec 2026: the websites
 * show BOTH buildings ("this one. i am ok with the risk"); orders reserve, ship, cancel and return only here (MAIN). Every test ends with the
 * nightly invariants (the bond's BI1-BI9 among them).
 */
final class BondSellingTest extends BondTestCase
{
    /** @return array<string, mixed> */
    private function switchTo(bool $on, ?Caller $who = null, ?int $seen = null): array
    {
        return (new BondSwitch(self::$db, $this->stock))->set($who ?? self::sys(), $on, $on ? 'show the bond on the shops' : 'the bond off the shops', $seen);
    }

    private static function head(): int
    {
        return (int) (self::$db->value('SELECT MAX(seq) FROM stock_change') ?? 0);
    }

    /** @return list<array<string, mixed>> */
    private static function events(): array
    {
        return array_map(static fn (array $r): array => ['wh' => (int) $r['warehouse_id'], 'kind' => (string) $r['kind'], 'shortfall' => (int) $r['shortfall'],
            'after' => (int) $r['available_after']], self::$db->all('SELECT warehouse_id, kind, shortfall, available_after FROM oversell_event ORDER BY id'));
    }

    /** One count of a bond place: what it finds of one item. */
    private function countPlace(string $code, int $sku, int $counted, string $reason = 'counted on the shelf'): void
    {
        $sheet = $this->bond->openCount(self::sys(), self::form(), self::place($code));
        $this->bond->postCount(self::sys(), $sheet['doc_id'], $sheet['version'], [['sku_id' => $sku, 'counted' => $counted, 'reason' => $reason]]);
    }

    // ---- the figure (PLAN s6.1; Availability::availableSql, one text for every reader) ------------------------------------------------------------

    public function testTheShopsFigureIsHerePlusTheBondOnlyWhileTheSwitchIsOn(): void
    {
        $this->makeBond();
        $vpg = $this->site('vpg', 'live');
        $hay = $this->site('hayati', 'live');
        self::$db->exec("UPDATE channel SET kind = 'orders_only' WHERE id = ?", [$hay->channelId]);
        $sku = $this->bondItem(100);
        $this->listing($vpg, 'V1', $sku);
        $this->listing($vpg, 'V10', $sku, 10);
        $this->putIn($sku, 'B1-01', 40);
        self::assertSame(60, $this->view($vpg, 'V1')['available'], 'switch off: the shops see here only');

        $seq = self::head();
        $r = $this->switchTo(true);
        self::assertSame([true, true, ['hayati', 'vpg']], [$r['changed'], $r['on'], $r['channels']]);
        self::assertSame([100, 10], [$this->view($vpg, 'V1')['available'], $this->view($vpg, 'V10')['available']], 'here 60 + bond 40');
        // a full re-snapshot of every channel selling from MAIN (channel-wide rows), in the switch's transaction
        self::assertEqualsCanonicalizing([(int) $vpg->channelId, (int) $hay->channelId], array_map('intval', self::$db->column(
            'SELECT channel_id FROM stock_change WHERE seq > ? AND channel_id IS NOT NULL AND sku_id IS NULL AND listing_id IS NULL', [$seq])));
        self::assertTrue($this->avail->changes((int) $vpg->channelId, $seq, 5000, 0)['resync']);
        // the orders_only read (/v1/items/stock) tells the same figure (one SQL text)
        $code = sprintf('CW-%06d', $sku);
        self::assertSame(100, $this->avail->itemStock((int) $hay->channelId, [$code])['items'][0]['available']);
        self::assertStringContainsString(Availability::FIGURE_ROWS, Availability::availableSql('s.id', '?'));

        // a take-out moves nothing the shops see; the packing shelf (peek) stays here only
        $this->takeOut($sku, 'B1-01', 10);
        self::assertSame(100, $this->view($vpg, 'V1')['available']);
        self::assertSame(['shelf' => 70, 'on_way' => 0], array_intersect_key($this->avail->peek((int) $vpg->channelId, ['V1'])[0], ['shelf' => 1, 'on_way' => 1]));
        // stock elsewhere (VERIFY) is still counted by nobody
        $this->book('goods_in', $sku, 2, 'VERIFY');
        self::assertSame(100, $this->view($vpg, 'V1')['available']);

        $r = $this->switchTo(false);
        self::assertSame([true, false], [$r['changed'], $r['on']]);
        self::assertSame(70, $this->view($vpg, 'V1')['available'], 'switch off: here only again');
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM channel_warehouse WHERE shows_stock = 1'));
    }

    /** R3-4 (Codex #5): a change of the bond writes the item's feed row whether or not a channel shows the bond. */
    public function testEveryChangeOfTheBondWritesTheItemsFeedRowShownOrNot(): void
    {
        $this->makeBond();
        $site = $this->site('vpg', 'live');
        $sku = $this->bondItem(10);
        $this->listing($site, 'V1', $sku);
        $this->putIn($sku, 'B1-01', 10);
        $seq = self::head();
        $this->countPlace('B1-01', $sku, 8, 'two boxes broken');
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM stock_change WHERE seq > ? AND sku_id = ?', [$seq, $sku]), 'no channel shows the bond: a row all the same');
        $this->switchTo(true);
        self::assertSame(8, $this->view($site, 'V1')['available']);
        $seq = self::head();
        $this->countPlace('B1-01', $sku, 7, 'one more broken');
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM stock_change WHERE seq > ? AND sku_id = ?', [$seq, $sku]));
        self::assertSame(7, $this->view($site, 'V1')['available']);
    }

    // ---- the switch (R3-3; Codex #2) ------------------------------------------------------------------------------------------------------------

    public function testTheSwitchIsOneLockedSettingForEveryChannelSellingFromMain(): void
    {
        $vpg = $this->site('vpg', 'live');
        $ef = $this->site('ef', 'live');
        self::$db->exec("INSERT INTO warehouse (code, name, is_sellable) VALUES ('MAIN2', 'Second building', 1)");
        $vb = $this->site('vb', 'live', 'MAIN2');
        self::refused(409, 'no_bond', fn () => $this->switchTo(true));
        $bondId = $this->makeBond();
        // bond.setup only: not a buyer, not the bond keeper (view + record)
        self::refused(403, 'role_not_allowed', fn () => $this->switchTo(true, $this->staffUser('buyer')));
        self::refused(403, 'role_not_allowed', fn () => $this->switchTo(true, $this->staffUser('bond_keeper')));
        self::refused(403, 'staff_required', fn () => $this->switchTo(true, Caller::channel((int) $vpg->channelId, 'vpg')));
        // never through the Settings page or bin/settings.php
        self::refused(400, 'reserved_setting', fn () => (new Settings(self::$db))->set(self::sys(), BondSwitch::SETTING, 'on', 'flip it here'));

        $state = BondSwitch::state(self::$db);
        self::assertSame([false, ['ef', 'vpg']], [$state['on'], array_column($state['channels'], 'code')]);
        $controller = $this->staffUser('stock_controller');
        $r = $this->switchTo(true, $controller, $state['version']);
        self::assertSame(['ef', 'vpg'], $r['channels']);
        self::assertTrue(BondSwitch::isOn(self::$db));
        $rows = static fn (): array => array_map(static fn (array $x): string => "{$x['channel_id']}:{$x['warehouse_id']}:{$x['is_sellable']}",
            self::$db->all('SELECT channel_id, warehouse_id, is_sellable FROM channel_warehouse WHERE shows_stock = 1 ORDER BY channel_id'));
        self::assertSame(["{$vpg->channelId}:{$bondId}:0", "{$ef->channelId}:{$bondId}:0"], $rows(), 'MAIN channels only (not Vape Big on MAIN2)');
        self::refused(409, 'changed_meanwhile', fn () => $this->switchTo(false, $controller, $state['version']));
        self::assertSame(false, $this->switchTo(true, $controller, $r['version'])['changed'], 'the same value: nothing written');
        self::assertSame($r['version'], BondSwitch::state(self::$db)['version']);
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'bond.shops_switch'"));

        // a channel showing the bond never moves to another warehouse; one moving TO MAIN while it is on shows it from then on
        $moved = $this->stock->assignSellableWarehouse(self::staff(), (int) $vpg->channelId, 'MAIN2', $this->key('wh'));
        self::assertSame([409, 'shows_bond'], [$moved->status, $moved->body['error']]);
        self::assertStringContainsString('shows the bond', implode(' ', (new ChannelAdmin(self::$db))->moveWarehouse('ef', 'MAIN2', 'tester', false)['warnings']),
            'the dry run says it first');
        self::refused(409, 'shows_bond', fn () => (new ChannelAdmin(self::$db))->moveWarehouse('ef', 'MAIN2', 'tester', true));
        $this->ok($this->stock->assignSellableWarehouse(self::staff(), (int) $vb->channelId, 'MAIN', $this->key('wh')));
        $made = (new ChannelAdmin(self::$db))->create('newshop', 'A new shop', 'MAIN');
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM channel_warehouse WHERE channel_id = ? AND warehouse_id = ? AND shows_stock = 1', [$vb->channelId, $bondId]));
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM channel_warehouse WHERE channel_id = ? AND warehouse_id = ? AND shows_stock = 1', [$made['id'], $bondId]));
        self::assertSame([], Invariants::check(self::$db));

        // BI9: a shows_stock row of a channel that does not sell from MAIN is found
        self::$db->exec('UPDATE channel_warehouse SET warehouse_id = ? WHERE channel_id = ? AND is_sellable = 1', [self::warehouseId('MAIN2'), $made['id']]);
        self::assertSame(1, count(array_filter(Invariants::check(self::$db), static fn (string $v): bool => str_starts_with($v, 'BI9 '))));
        self::$db->exec('UPDATE channel_warehouse SET warehouse_id = ? WHERE channel_id = ? AND is_sellable = 1', [self::warehouseId('MAIN'), $made['id']]);

        $off = $this->switchTo(false, $controller);
        self::assertSame([true, false], [$off['changed'], $off['on']]);
        self::assertSame([], $rows());
        // the history: the baseline, on, off
        self::assertSame(['baseline', 'change', 'change'], array_reverse(array_column(\CW\Admin\ConfigHistory::history(self::$db, 'setting', BondSwitch::SETTING), 'action')));
        // off: moving a channel is free again
        $this->ok($this->stock->assignSellableWarehouse(self::staff(), (int) $vpg->channelId, 'MAIN2', $this->key('wh')));
    }

    /** R3-3: the switch and a channel's move (or a new channel) take the same lock, the setting row, before any channel lock or the feed clock. */
    public function testTheSwitchAndAChannelsMoveWaitForEachOther(): void
    {
        $this->makeBond();
        $vpg = $this->site('vpg', 'live');
        self::$db->exec("INSERT INTO warehouse (code, name, is_sellable) VALUES ('MAIN2', 'Second building', 1)");
        $waits = static function (callable $fn): bool {
            try {
                $fn();
            } catch (\Throwable $e) {
                for ($x = $e; $x !== null; $x = $x->getPrevious()) {
                    if ($x instanceof \PDOException && \CW\Db::driverCode($x) === 1205) {
                        return true;
                    }
                }
                throw $e;
            }
            return false;
        };
        $was = (int) self::$db->value('SELECT @@SESSION.innodb_lock_wait_timeout');
        $other = TestDb::connect();
        self::$db->exec('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $other->pdo()->beginTransaction();
            $other->one('SELECT setting_key FROM app_setting WHERE setting_key = ? FOR SHARE', [BondSwitch::SETTING]); // a channel's move in flight
            self::assertTrue($waits(fn () => $this->switchTo(true)), 'the switch waits for the move');
            $other->pdo()->rollBack();
            $other->pdo()->beginTransaction();
            $other->one('SELECT setting_key FROM app_setting WHERE setting_key = ? FOR UPDATE', [BondSwitch::SETTING]); // the switch in flight
            self::assertTrue($waits(fn () => $this->stock->assignSellableWarehouse(self::staff(), (int) $vpg->channelId, 'MAIN2', $this->key('wh'))));
            self::assertTrue($waits(fn () => (new ChannelAdmin(self::$db))->create('newshop', 'A new shop', 'MAIN')));
            $other->pdo()->rollBack();
        } finally {
            if ($other->pdo()->inTransaction()) {
                $other->pdo()->rollBack();
            }
            self::$db->exec('SET SESSION innodb_lock_wait_timeout = ' . $was);
        }
        $this->ok($this->stock->assignSellableWarehouse(self::staff(), (int) $vpg->channelId, 'MAIN2', $this->key('wh')));
    }

    // ---- reservations (PLAN s6.3; Codex #3) -----------------------------------------------------------------------------------------------------

    public function testAStrictReserveCountsTheShownBondAndItsExtensionReadsTheSameFigure(): void
    {
        $this->makeBond();
        $site = $this->site('vpg', 'live');
        $sku = $this->bondItem(10);
        $this->listing($site, 'V1', $sku);
        $this->putIn($sku, 'B1-01', 10);
        $r = $this->reserve($site, 'O0', [self::line('V1', 'x1')]);
        self::assertSame([409, 'short', 0], [$r->status, $r->body['lines'][0]['result'], $r->body['lines'][0]['available']], 'switch off: "only 0 left"');

        $this->switchTo(true);
        $five = self::line('V1', 'a', 'b', 'c', 'd', 'e');
        $r = $this->reserve($site, 'O1', [$five]);
        self::assertSame([201, 'held', 5], [$r->status, $r->body['lines'][0]['result'], $r->body['lines'][0]['available']]);
        $this->assertBal(0, 0, 5, $sku);
        $r = $this->reserve($site, 'O2', [self::line('V1', 'f', 'g', 'h', 'i', 'j', 'k')]);
        self::assertSame([409, 'short', 5], [$r->status, $r->body['lines'][0]['result'], $r->body['lines'][0]['available']], 'here + bond = 5 free, not 6');
        // the extension of the hold: the same combined read
        $r = $this->reserve($site, 'O1', [$five]);
        self::assertSame([200, 'extended', 5], [$r->status, $r->body['result'], $r->body['lines'][0]['available']]);
        $this->takeOut($sku, 'B1-01', 3);
        self::assertSame(5, $this->reserve($site, 'O1', [$five])->body['lines'][0]['available'], 'a take-out changes nothing the shop sees');
    }

    // ---- oversell (PLAN s6.4; Codex #6; R3-4) ---------------------------------------------------------------------------------------------------

    public function testACommitIsShortOnlyWhenHerePlusTheShownBondIsShort(): void
    {
        $this->makeBond();
        $site = $this->site('vpg', 'live');
        $sku = $this->bondItem(10);
        $this->listing($site, 'V1', $sku);
        $this->putIn($sku, 'B1-01', 10);
        $this->switchTo(true);
        $r = $this->commit($site, 'O1', [self::line('V1', 'a1', 'a2', 'a3', 'a4', 'a5')], 'unreserved');
        self::assertSame([], $r->body['oversell'], 'here -5, bond 10: not short');
        $r = $this->commit($site, 'O2', [self::line('V1', 'b1', 'b2', 'b3', 'b4', 'b5', 'b6', 'b7')], 'unreserved');
        self::assertSame([['kind' => 'outage_order', 'shortfall' => 2, 'available_after' => -2]],
            array_map(static fn (array $o): array => array_diff_key($o, ['sku_code' => 1]), $r->body['oversell']));
        self::assertSame([['wh' => self::warehouseId('MAIN'), 'kind' => 'outage_order', 'shortfall' => 2, 'after' => -2]], self::events());
    }

    public function testOversellNetsHereAndTheShownBondPerItem(): void
    {
        $this->makeBond();
        $site = $this->site('vpg', 'live');
        $sku = $this->bondItem(10);
        $this->listing($site, 'V1', $sku);
        $this->commit($site, 'O1', [self::line('V1', 'a1', 'a2', 'a3', 'a4', 'a5', 'a6', 'a7', 'a8')], 'unreserved');
        // a put-in is a move between our own buildings: never a "stock change left too little" (B1 lead decision), shown or not
        $this->putIn($sku, 'B1-01', 9);
        self::assertSame([], self::events());
        $this->switchTo(true);
        // here 1 - 8 = -7, the bond 9: the shops see 2. A write-off of 1 here leaves 1: not short.
        $this->book('write_off', $sku, 1);
        self::assertSame([], self::events());
        // Codex #6: the bond's count finds 5 of 9: the shops' figure falls by 4 to -3: a real shortage of 3, flagged though the bond stays above 0
        $this->countPlace('B1-01', $sku, 5, 'four boxes missing');
        self::assertSame([['wh' => self::warehouseId('MAIN'), 'kind' => 'movement_short', 'shortfall' => 3, 'after' => -3]], self::events());
        // a take-out is net 0 (here +2, bond -2): nothing
        $this->takeOut($sku, 'B1-01', 2);
        self::assertCount(1, self::events());
        // a fall here when the shops' figure is already below 0: its own units
        $this->book('adjustment', $sku, -1);
        self::assertSame(['movement_short', 1, -4], [self::events()[1]['kind'], self::events()[1]['shortfall'], self::events()[1]['after']]);
    }

    /** R3-4: switched off, the units the bond covered are short at once: flagged in the switch's transaction (a hold's conversion raises nothing). */
    public function testSwitchingOffFlagsWhatTheBondWasCovering(): void
    {
        $this->makeBond();
        $site = $this->site('vpg', 'live');
        $sku = $this->bondItem(5);
        $calm = $this->bondItem(10);
        $this->listing($site, 'V1', $sku);
        $this->listing($site, 'C1', $calm);
        $this->putIn($sku, 'B1-01', 5);
        $this->putIn($calm, 'B1-02', 4);
        $this->switchTo(true);
        $five = self::line('V1', 'a', 'b', 'c', 'd', 'e');
        self::assertSame(201, $this->reserve($site, 'O1', [$five])->status);
        $off = $this->switchTo(false);
        self::assertSame([['sku_id' => $sku, 'sku_code' => sprintf('CW-%06d', $sku), 'shortfall' => 5, 'available_after' => -5]], $off['shortages']);
        self::assertSame([['wh' => self::warehouseId('MAIN'), 'kind' => BondSwitch::OVERSELL_KIND, 'shortfall' => 5, 'after' => -5]], self::events());
        $this->commit($site, 'O1', [$five]);
        self::assertCount(1, self::events(), 'the conversion of the hold is the same shortage');
    }

    // ---- not on the shelf (R3-8) ----------------------------------------------------------------------------------------------------------------

    public function testANotOnShelfCancelOfAPackTheBondCoversIsOnlyFreed(): void
    {
        $this->makeBond();
        $site = $this->site('vpg', 'live');
        $sku = $this->bondItem(10);
        $this->listing($site, 'P10', $sku, 10);
        $this->putIn($sku, 'B1-01', 9);
        $this->switchTo(true);
        $pack = self::line('P10', 'p1');
        self::assertSame(201, $this->reserve($site, 'O1', [$pack])->status);
        $this->commit($site, 'O1', [$pack]);
        $this->assertBal(1, 10, 0, $sku);
        $r = $this->ok($this->res->cancel($site, 'O1', ['p1'], false, $this->key('cancel'), 'not_on_shelf'));
        self::assertSame(['result' => 'cancelled', 'outcome' => 'on_its_way'], array_diff_key($r->body['units'][0], ['unit_id' => 1]), '10 > the 1 here: waiting for the bond');
        $this->assertBal(1, 0, 0, $sku);
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM stock_ledger WHERE sku_id = ? AND movement_type IN ('write_off', 'transfer_out') AND order_ref = 'O1'", [$sku]));
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM count_review WHERE source = 'not_on_shelf'"));

        // an item the bond holds none of: the rule as before (on hand above 0: written off, marked for a count)
        $other = $this->bondItem(1);
        $this->listing($site, 'Q10', $other, 10);
        $this->commit($site, 'O2', [self::line('Q10', 'q1')], 'unreserved');
        $r = $this->ok($this->res->cancel($site, 'O2', ['q1'], false, $this->key('cancel'), 'not_on_shelf'));
        self::assertSame('written_off', $r->body['units'][0]['outcome'] ?? null);
    }

    // ---- the release list (PLAN s7; R3-8, R3-9) -------------------------------------------------------------------------------------------------

    public function testTheReleaseListShowsPaidShortInWholePacksHoldsAndDeficitsApart(): void
    {
        $this->makeBond();
        $vpg = $this->site('vpg', 'live');
        $ef = $this->site('ef', 'live');
        $sku = $this->bondItem(30);
        $this->listing($vpg, 'V1', $sku);
        $this->listing($vpg, 'V10', $sku, 10);
        $this->listing($ef, 'E1', $sku);
        $this->bond->putIn(self::sys(), self::form(), [['sku_id' => $sku, 'place_id' => self::place('B1-01'), 'qty' => 20],
            ['sku_id' => $sku, 'place_id' => self::place('B1-02'), 'qty' => 10]]);
        $this->switchTo(true);
        $this->commit($vpg, 'O1', [self::line('V10', 'p1')], 'unreserved');
        $first = Clock::iso(Clock::db($this->now));
        $this->now = $this->now->modify('+1 hour');
        $this->commit($ef, 'O2', [self::line('E1', 'e1', 'e2', 'e3')], 'unreserved');
        self::assertSame(201, $this->reserve($vpg, 'O3', [self::line('V1', 'h1', 'h2')])->status);

        $list = (new ReleaseList(self::$db, fn (): DateTimeImmutable => $this->now))->items();
        self::assertSame([true, 'BOND'], [$list['shown'], $list['bond']['code']]);
        self::assertCount(1, $list['items']);
        $i = $list['items'][0];
        self::assertSame(['sku_id' => $sku, 'here' => ['on_hand' => 0, 'allocated' => 13, 'held' => 2, 'incoming' => 0], 'bond_on_hand' => 30, 'paid_short' => 13,
            'packs_waiting' => 4, 'holds_short' => 2, 'deficit' => 0, 'suggest' => 13, 'oldest_waiting_at' => $first],
            array_intersect_key($i, array_flip(['sku_id', 'here', 'bond_on_hand', 'paid_short', 'packs_waiting', 'holds_short', 'deficit', 'suggest', 'oldest_waiting_at'])));
        self::assertSame([['vpg', 'O1', 1, 10], ['ef', 'O2', 3, 3]], array_map(static fn (array $o): array => [$o['channel'], $o['order_ref'], $o['packs'], $o['units']], $i['orders']));
        self::assertSame([['B1-01', 20], ['B1-02', 10]], array_map(static fn (array $p): array => [$p['code'], $p['qty']], $i['places']));
        self::assertSame(13, ReleaseList::paidShort(0, 13));

        // R3-9: a take-out from the list is capped by the paid shortage read under the lock (B1's cap is the same figure)
        self::refused(409, 'over_shortage', fn () => $this->takeOut($sku, 'B1-01', 14, true));
        $this->takeOut($sku, 'B1-01', 5, true);
        $i = (new ReleaseList(self::$db))->items($sku)['items'][0];
        // whole packs: the 5 here pack the three singles, not the ten-pack (it waits for 10)
        self::assertSame([8, 1, ['O1']], [$i['paid_short'], $i['packs_waiting'], array_column($i['orders'], 'order_ref')]);
        $this->takeOut($sku, 'B1-02', 8, true);
        $i = (new ReleaseList(self::$db))->items($sku)['items'][0];
        self::assertSame([0, 0, [], 0, null], [$i['paid_short'], $i['packs_waiting'], $i['orders'], $i['suggest'], $i['oldest_waiting_at']]);

        // an unexplained deficit (here below 0 with no order behind it): shown apart, never suggested
        $gap = $this->bondItem(5);
        $this->putIn($gap, 'B2-01', 5);
        $this->book('adjustment', $gap, -2);
        $g = (new ReleaseList(self::$db))->items($gap)['items'][0];
        self::assertSame([2, 0, 0], [$g['deficit'], $g['paid_short'], $g['suggest']]);
    }

    public function testPaidOrdersWaitingLongerThanTheSettingRaiseTheAlert(): void
    {
        $this->makeBond();
        $site = $this->site('vpg', 'live');
        $sku = $this->bondItem(10);
        $this->listing($site, 'V1', $sku);
        $this->putIn($sku, 'B1-01', 10);
        $this->switchTo(true);
        self::assertSame([], ReleaseList::health(self::$db, $this->now->modify('+5 hours')));
        $this->commit($site, 'O1', [self::line('V1', 'a1', 'a2')], 'unreserved');
        self::assertSame([], ReleaseList::health(self::$db, $this->now->modify('+3 hours')), 'within bond.release_alert_hours (4)');
        $p = ReleaseList::health(self::$db, $this->now->modify('+5 hours'));
        self::assertSame(['bond_release_waiting', 'bond_release_waiting'], [$p[0]['key'], $p[0]['kind']]);
        self::assertSame(['items' => 1, 'oldest_hours' => 5, 'limit' => 4, 'codes' => sprintf('CW-%06d', $sku)], $p[0]['data']);
        $this->takeOut($sku, 'B1-01', 2);
        self::assertSame([], ReleaseList::health(self::$db, $this->now->modify('+5 hours')), 'taken out: nothing waits');
    }

    // ---- reorder (PLAN s6.6; Codex #22, #23) ----------------------------------------------------------------------------------------------------

    public function testBuyingCountsBothBuildingsOnceWhateverTheChannels(): void
    {
        $this->makeBond();
        $vpg = $this->site('vpg', 'live');
        $ef = $this->site('ef', 'live');
        $sku = $this->bondItem(100);
        $this->listing($vpg, 'V1', $sku);
        $this->listing($ef, 'E1', $sku);
        $p = new Purchasing(self::$db);
        $before = $p->stockOf([$sku])[$sku];
        $this->putIn($sku, 'B1-01', 40);
        $this->switchTo(true);
        self::assertSame($before, $p->stockOf([$sku])[$sku], 'a put-in buys nothing more or less');
        self::assertSame(100, $before['available']);
        $this->book('goods_in', $sku, 2, 'VERIFY');
        $row = array_values(array_filter($p->report()['items'], static fn (array $r): bool => $r['sku_id'] === $sku))[0];
        self::assertSame([100, 100, 2], [$row['on_hand'], $row['available'], $row['non_sellable_on_hand']], 'the bond is ours to sell, VERIFY is not');
    }

    public function testASoldOutDayIsHerePlusTheBondOnlyWhileItWasShown(): void
    {
        $this->makeBond();
        $site = $this->site('vpg', 'live');
        $covered = $this->bondItem(10);
        $short = $this->bondItem(6);
        $this->listing($site, 'C1', $covered);
        $this->listing($site, 'S1', $short);
        $this->switchTo(true);
        $this->commit($site, 'O1', [self::line('C1', 'c1', 'c2', 'c3')], 'unreserved');
        $this->commit($site, 'O2', [self::line('S1', 's1', 's2', 's3')], 'unreserved');
        $this->putIn($covered, 'B1-01', 10); // here 10 - 10 - 3 = -3, the bond 10: the shops see 7
        $this->putIn($short, 'B1-02', 6);    // here 6 - 6 - 3 = -3, the bond 6: the shops see 3
        $this->countPlace('B1-02', $short, 3, 'three gone'); // the bond 3: the shops see 0
        self::$db->exec("UPDATE stock_ledger SET created_at = '2026-10-05 10:00:00'");
        $version = (int) self::$db->value("SELECT MAX(version) FROM config_change WHERE subject_type = 'setting' AND subject_key = ?", [BondSwitch::SETTING]);
        $shownAt = static fn (string $utc) => self::$db->exec("UPDATE config_change SET created_at = ? WHERE subject_type = 'setting' AND subject_key = ? AND version = ?",
            [$utc, BondSwitch::SETTING, $version]);
        $oos = static fn (): array => array_map(static fn (array $r): string => "{$r['sku_id']}:{$r['available']}", self::$db->all(
            "SELECT sku_id, available FROM reorder_stock_day WHERE stock_date = '2026-10-05' AND oos = 1 AND warehouse_id = ? ORDER BY sku_id", [self::warehouseId('MAIN')]));
        $fold = new SalesFold(self::$db, null, fn (): DateTimeImmutable => new DateTimeImmutable('2026-10-06 05:00:00', Clock::utc()));

        $shownAt('2026-10-05 08:00:00'); // shown before the day's end: here + bond
        $fold->foldStock([DemandMath::day('2026-10-05')]);
        self::assertSame(["{$short}:0"], $oos(), '-3 + 10 = 7 sells; -3 + 3 = 0 is sold out');
        $shownAt('2026-10-06 08:00:00'); // switched on only the day after: that day is here only, as before
        $fold->foldStock([DemandMath::day('2026-10-05')]);
        self::assertSame(["{$covered}:-3", "{$short}:-3"], $oos());
        self::$db->exec('UPDATE config_change SET created_at = NOW(6) WHERE subject_type = ? AND subject_key = ? AND version = ?', ['setting', BondSwitch::SETTING, $version]);
    }

    // ---- the site's stock log (SiteView::moves, PLAN s6.5) --------------------------------------------------------------------------------------

    public function testTheSitesStockLogShowsTheBondsChangesAndNetsItsTransfers(): void
    {
        $this->makeBond();
        $site = $this->site('vpg', 'live');
        $sku = $this->bondItem(10);
        self::$db->exec("UPDATE stock_ledger SET created_at = '2026-09-26 00:00:00' WHERE sku_id = ?", [$sku]); // the opening stock: long before the page
        $from = (string) self::$db->value('SELECT UTC_TIMESTAMP(6)');
        $this->putIn($sku, 'B1-01', 6);
        $this->switchTo(true);
        $this->takeOut($sku, 'B1-01', 2);
        $this->countPlace('B1-01', $sku, 3, 'one broken');
        $to = (string) self::$db->value('SELECT UTC_TIMESTAMP(6)');
        $moves = SiteView::moves(self::$db, (int) $site->channelId, [$sku], $from, $to)[$sku] ?? [];
        // the put-in (here -6, bond +6) and the take-out (here +2, bond -2) net to nothing; the count's -1 at the bond is the only line
        self::assertSame([['adjustment', -1]], array_map(static fn (array $m): array => [$m['type'], $m['units']], $moves));
    }
}
