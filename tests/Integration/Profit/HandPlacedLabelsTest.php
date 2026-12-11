<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Caller;
use CW\CwException;
use CW\Profit\DeliveryBills;
use CW\Profit\LabelDestinations;
use CW\Profit\OrderSnapshots;
use CW\Profit\ProfitDays;
use CW\Profit\RoyalMailBills;
use CW\Tests\Support\RmBill;
use CW\Tests\Support\RmFixtures;
use CW\Tests\Support\StockTestCase;
use CW\Tests\Support\TestDb;

/**
 * CW-1247 (docs/decisions.md MC39; migration 0100): Royal Mail labels made by hand (channel `manual`, a bare order number) held `shop_unknown`,
 * placed by hand on their orders of the two money channels through RoyalMailBills::placeLabels and the plan's own guarded write. Made-up numbers
 * in the shape of production's (account 0706703000: rule 1 names nobody for a manual label; Hayati's party served from 2020 and in CW from 1 Nov;
 * Elux Salt's served and in CW only from 5 Dec, so its hand labels of November are before its link). Checked: the dry run writes nothing and shows
 * the profit days the write then moves (to the penny); the labels stay on their orders through the nightly; the undo gives back the same
 * allocations and figures; every refusal leaves everything as it was; a busy order leaves its day due and a run again finishes; a pin comes first,
 * a placement on a gone order or a website is not followed; the write reads the placements again under its guards.
 */
final class HandPlacedLabelsTest extends HandLabelsTestCase
{
    // ---- the run ---------------------------------------------------------------------------------------------------------------------------------

    public function testHeldBeforeAsProduction(): void
    {
        $l = self::labels();
        foreach (array_keys($this->hand) as $t) {
            self::assertSame('held||||shop_unknown', $l[$t], "{$t}: a manual label is held shop_unknown (rule 1 names nobody)");
        }
        self::assertSame('held||||shop_unknown', $l['JV000005534GB']);
        self::assertSame(-225, (int) self::$db->value("SELECT SUM(pence) FROM carrier_allocation WHERE ended_at IS NULL AND kind = 'day_line' AND dest = 'held'"),
            'the held holder\'s share of 24 Nov\'s day line');
    }

    public function testDryShowsThePlanAndWritesNothing(): void
    {
        $before = $this->state();
        $r = self::rm()->placeLabels(self::system(), $this->acct['account'], $this->list(), self::TICKET);
        self::assertSame(['dry', 'start'], [$r['result'], $r['state']]);
        self::assertSame($before, $this->state(), 'a dry run writes nothing (the placements were rolled back)');
        self::assertSame($this->expectedMoves(), $r['moves'], 'the profit days the write will move');
        foreach ($r['labels'] as $l) {
            self::assertSame('ok', $l['verdict']);
        }
        self::assertSame(['before' => 1719, 'after' => 338], $r['held'], 'held shop_unknown: only the parked label is left');
        $shops = ["order:{$this->hy}" => ['label' => 676], "order:{$this->ex}" => ['label' => 930], "shop:{$this->ex}" => ['day_line' => -225],
            'held:shop_unknown' => ['day_line' => 225, 'label' => -1606]];
        ksort($shops);
        self::assertSame($shops, $r['shops'], 'label prices and day-line shares apart');
        self::assertSame([$this->bill => ['net' => 2282, 'before' => 2282, 'after' => 2282]], $r['bills'], 'the bill\'s allocations stay its net');
        $orders = ["{$this->ex}|80446" => 338, "{$this->ex}|80447" => 338, "{$this->ex}|80464" => 254, "{$this->hy}|72975" => 338, "{$this->hy}|73056" => 338];
        ksort($orders, SORT_STRING);
        self::assertSame($orders, $r['orders']);
        self::assertCount(6, $r['plan']['end'], 'five label prices and the held day-line share end');
        self::assertCount(6, $r['plan']['add']);
    }

    public function testApplyPutsTheLabelsOnTheirOrdersAndTheNightlyKeepsThem(): void
    {
        $dry = self::rm()->placeLabels(self::system(), $this->acct['account'], $this->list(), self::TICKET);
        $figures = self::figures();
        $vpgBefore = self::$db->all('SELECT * FROM carrier_allocation WHERE ended_at IS NULL AND channel_id = ? ORDER BY id', [$this->vpg]);
        $r = self::rm()->placeLabels(self::system(), $this->acct['account'], $this->list(), self::TICKET, false, true);
        self::assertSame('applied', $r['result'], implode('; ', $r['settled']['why'] ?? []));
        self::assertSame([], $r['due']);
        self::assertTrue($r['settled']['ok']);
        $l = self::labels();
        self::assertSame(["order|{$this->hy}|72975||", "order|{$this->hy}|73056||", "order|{$this->ex}|80446||", "order|{$this->ex}|80447||", "order|{$this->ex}|80464||",
            'held||||shop_unknown'], [$l['JV000002975GB'], $l['JV000003056GB'], $l['JV000000446GB'], $l['JV000000447GB'], $l['JV000000464GB'], $l['JV000005534GB']]);
        self::assertSame($dry['moves'], self::moved($figures, self::figures()), 'the write moved exactly what the dry run showed (the plan-only dry run = the real write)');
        self::assertSame([338, 338, 338, 338, 254], [DeliveryBills::orderCost(self::$db, $this->hy, '72975'), DeliveryBills::orderCost(self::$db, $this->hy, '73056'),
            DeliveryBills::orderCost(self::$db, $this->ex, '80446'), DeliveryBills::orderCost(self::$db, $this->ex, '80447'), DeliveryBills::orderCost(self::$db, $this->ex, '80464')]);
        self::assertSame(2282, (int) self::$db->value('SELECT SUM(pence) FROM carrier_allocation WHERE invoice_id = ? AND ended_at IS NULL', [$this->bill]));
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM carrier_label WHERE cw_order_ref IS NOT NULL AND cw_channel_id IN (?, ?)', [$this->hy, $this->ex]),
            'a placed label is never pinned');
        self::assertSame(5, (int) self::$db->value("SELECT COUNT(*) FROM carrier_label_placed WHERE ended_at IS NULL AND ticket = 'CW-1247' AND placed_actor = 'system:cw1247_place_labels'"));
        $audit = json_decode((string) self::$db->value("SELECT detail FROM audit_log WHERE action = 'delivery_label.place'"), true);
        self::assertSame([5, 1606, 'CW-1247'], [$audit['labels'], $audit['label_pence'], $audit['ticket']]);
        self::assertSame($dry['plan']['end'], $r['plan']['end'], 'the apply showed the same plan as the dry run');
        self::assertSame($vpgBefore === [] ? [] : array_map(static fn (array $a): string => \CW\Profit\PooledPlanner::identity($a), $vpgBefore),
            array_map(static fn (array $a): string => \CW\Profit\PooledPlanner::identity($a), self::$db->all('SELECT * FROM carrier_allocation WHERE ended_at IS NULL '
                . 'AND channel_id = ? ORDER BY id', [$this->vpg])), 'Vape and Go\'s allocations did not move (its day-line share is the same)');
        $this->assertRebuilds();
        // the nightly (and any replan) leaves them on their orders: a placement is followed by every plan
        $ids = self::identities();
        self::rm()->replan(self::system(), null, 3650);
        self::assertSame($ids, self::identities(), 'the nightly moves nothing back');
        self::assertSame($l, self::labels());
        // run again: nothing to do
        $again = self::rm()->placeLabels(self::system(), $this->acct['account'], $this->list(), self::TICKET, false, true);
        self::assertSame('same', $again['result']);
        self::assertSame($ids, self::identities());
    }

    /** Lesson 18: what the owner was shown is what is written: an apply naming its dry run's plan refuses when the plan changed meanwhile. */
    public function testAnApplyNamingItsDryRunsPlanRefusesAnotherPlan(): void
    {
        $list = $this->list();
        $dry = self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', (string) $dry['plan_sha256']);
        self::assertSame($dry['plan_sha256'], self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET)['plan_sha256'], 'the same plan, the same sha');
        // a Vape and Go label of 24 Nov on no parcel comes in (the report import plans it at once): the day line is split between other holders now
        RmFixtures::labels(self::rm(), self::system(), $this->acct['account'], [RmFixtures::label('JV000001003GB', 'TPM24HV', '2026-11-24', '1360003')], 'report');
        $before = $this->state();
        $e = self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true, $dry['plan_sha256']));
        self::assertSame('plan_changed', $e->errorCode);
        self::assertSame($before, $this->state(), 'nothing written');
        $again = self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET);
        self::assertNotSame($dry['plan_sha256'], $again['plan_sha256']);
        self::assertSame('applied', self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true, $again['plan_sha256'])['result']);
    }

    public function testTheRealWriteInsideARolledBackTransactionIsWhatTheDryRunShows(): void
    {
        $before = $this->state();
        $figures = self::figures();
        $ids = self::identities();
        $list = $this->list();
        $real = null;
        $after = null;
        $moved = null;
        self::$db->pdo()->beginTransaction();
        try {
            $real = self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true);
            $after = self::identities();
            $moved = self::moved($figures, self::figures());
        } finally {
            self::$db->pdo()->rollBack();
        }
        self::assertSame('applied', $real['result']);
        self::assertSame($before, $this->state(), 'rolled back: nothing kept');
        $dry = self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET);
        self::assertSame($moved, $dry['moves'], 'the dry run\'s profit moves are the real write\'s');
        $want = $ids;
        foreach ($dry['plan']['end'] as $e) {
            $i = array_search($e, $want, true);
            self::assertNotFalse($i, 'an ended allocation was live');
            array_splice($want, (int) $i, 1);
        }
        $want = [...$want, ...$dry['plan']['add']];
        sort($want, SORT_STRING);
        self::assertSame($after, $want, 'the dry run\'s plan is exactly what the real write left');
    }

    public function testUndoPutsBackTheSameAllocationsAndFigures(): void
    {
        $ids = self::identities();
        $figures = self::figures();
        $list = $this->list();
        self::assertSame('applied', self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true)['result']);
        $dry = self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, true);
        self::assertSame(['dry', 'start'], [$dry['result'], $dry['state']]);
        $back = $this->expectedMoves();
        foreach ($back as $k => $v) {
            $back[$k] = -$v;
        }
        self::assertSame($back, $dry['moves'], 'the undo moves the same figures back');
        $u = self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, true, true);
        self::assertSame('undone', $u['result'], implode('; ', $u['settled']['why'] ?? []));
        self::assertSame($ids, self::identities(), 'the same allocations as before the apply (new rows, the same identities)');
        self::assertSame([], self::moved($figures, self::figures()), 'the profit days as before');
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM carrier_label_placed WHERE ended_at IS NULL'));
        self::assertSame(5, (int) self::$db->value("SELECT COUNT(*) FROM carrier_label_placed WHERE ended_actor = 'system:cw1247_place_labels'"), 'the placements are kept, ended');
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'delivery_label.unplace'"));
        $this->assertRebuilds();
        self::assertSame('same', self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, true, true)['result'], 'undo again: nothing to do');
        // and placed again later: the same list (its allocations ended and made again: refused as not as listed) needs a new list
        self::assertSame('not_proven', self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET))->errorCode);
        self::assertSame('dry', self::rm()->placeLabels(self::system(), $this->acct['account'], $this->list(), self::TICKET)['result']);
    }

    /**
     * The tool runs on production as the app login (cw_app: its grants by Grants::apply, not the admin login the tests use): the dry run, the apply
     * and the undo with exactly those rights (a row lock on a table it may only end rows of, a write it has no right to, would be refused there).
     */
    public function testTheRunWorksWithTheAppLoginsRights(): void
    {
        $user = substr('cw_h_' . preg_replace('/[^a-z0-9_]/', '', substr(TestDb::name(), strlen('cw_test_'))), 0, 32);
        $password = bin2hex(random_bytes(16)) . 'Aa1-';
        $server = TestDb::server();
        $account = \CW\Schema\Grants::account($user);
        $server->pdo()->exec("DROP USER IF EXISTS {$account}");
        $server->pdo()->exec("CREATE USER {$account} IDENTIFIED BY " . $server->pdo()->quote($password) . ' REQUIRE SSL');
        try {
            \CW\Schema\Grants::apply(self::$db, TestDb::name(), $user);
            $app = \CW\Db::connect(TestDb::config()->dbAdmin()->withCredentials($user, $password)->withDatabase(TestDb::name()));
            $list = $this->list();
            $ids = self::identities();
            self::assertSame('dry', self::rm($app)->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET)['result']);
            $r = self::rm($app)->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true);
            self::assertSame('applied', $r['result'], implode('; ', $r['settled']['why'] ?? []));
            self::assertSame("order|{$this->ex}|80446||", self::labels()['JV000000446GB']);
            self::assertSame('dry', self::rm($app)->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, true)['result']);
            self::assertSame('undone', self::rm($app)->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, true, true)['result']);
            self::assertSame($ids, self::identities());
        } finally {
            $server->pdo()->exec("DROP USER IF EXISTS {$account}");
        }
    }

    // ---- refusals: nothing changes ---------------------------------------------------------------------------------------------------------------

    public function testTwoOrdersOfTheNumberUnpaidOrOutOfTheWindowAreNotProven(): void
    {
        $this->order($this->ex, '90446', '446', '2026-11-22T10:00:00Z'); // a second Elux order 446
        $this->order($this->ex, '80448', '448', null); // not paid: the list sends label 447 to it
        $this->order($this->hy, '73057', '3057', '2026-11-22T10:00:00Z'); // paid 2 days AFTER label 3056's day: the list sends 3056 to it
        $this->order($this->ex, '80465', '465', '2026-11-11T10:00:00Z'); // paid 21 days before label 464's day: the window's last day (+21)
        $list = $this->list();
        $no = array_column($list, 'order_no', 'label_id');
        foreach ($list as $i => $e) {
            $list[$i]['order_no'] = match ($e['order_no']) {
                '447' => '448', '3056' => '3057', '464' => '465', default => $e['order_no'],
            };
        }
        $before = $this->state();
        $e = self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true));
        self::assertSame('not_proven', $e->errorCode);
        $v = [];
        foreach ($e->detail['labels'] as $id => $l) {
            $v[$no[$id]] = $l['verdict'];
        }
        self::assertSame(['two_orders_of_the_number', 'not_paid', 'out_of_window', 'ok', 'ok'], [$v['446'], $v['447'], $v['3056'], $v['2975'], $v['464']]);
        self::assertSame($before, $this->state(), 'one label not proven: nothing written');
    }

    public function testAWebsiteOrderAPinnedLabelOrAWrongRowIsNotProven(): void
    {
        $list = $this->list();
        $vpg = $list;
        $vpg[0]['channel_id'] = $this->vpg;
        $vpg[0]['order_no'] = '1360001';
        $before = $this->state();
        $e = self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $vpg, self::TICKET, false, true));
        self::assertSame('not_a_money_channel', $e->detail['labels'][$list[0]['label_id']]['verdict']);
        $wrong = $list;
        $wrong[1]['pence'] = 339;
        $e = self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $wrong, self::TICKET, false, true));
        self::assertSame('row_differs', $e->detail['labels'][$list[1]['label_id']]['verdict']);
        $day = $list;
        $day[2]['day'] = '2026-11-25';
        $e = self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $day, self::TICKET, false, true));
        self::assertSame('row_differs', $e->detail['labels'][$list[2]['label_id']]['verdict']);
        self::assertSame($before, $this->state());
        self::$db->exec("UPDATE carrier_label SET cw_channel_id = ?, cw_order_ref = '1001', cw_parcel_ref = 'odl:10010' WHERE id = ?", [$this->vpg, $list[0]['label_id']]);
        $e = self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET));
        self::assertSame('pinned_to_a_parcel', $e->detail['labels'][$list[0]['label_id']]['verdict']);
        self::$db->exec('UPDATE carrier_label SET cw_channel_id = NULL, cw_order_ref = NULL, cw_parcel_ref = NULL WHERE id = ?', [$list[0]['label_id']]);
    }

    public function testAStaffCallerHeldWritesABadListOrATicketAreRefused(): void
    {
        $before = $this->state();
        $staff = self::staff();
        self::assertSame('forbidden', self::refused(fn () => self::rm()->placeLabels($staff, $this->acct['account'], $this->list(), self::TICKET, false, true))->errorCode);
        self::assertSame('forbidden', self::refused(fn () => self::rm()->placeLabels(Caller::channel($this->hy, 'hayativapes'), $this->acct['account'], $this->list(),
            self::TICKET))->errorCode, 'a shop\'s key never places a label');
        self::assertSame('bad_list', self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $this->list(), 'cw1247'))->errorCode);
        $twice = $this->list();
        $twice[] = $twice[0];
        self::assertSame('bad_list', self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $twice, self::TICKET))->errorCode);
        $zero = $this->list();
        $zero[0]['pence'] = 0;
        self::assertSame('bad_list', self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $zero, self::TICKET))->errorCode, 'a credit is never placed');
        $str = $this->list();
        $str[0]['order_no'] = 2975;
        self::assertSame('bad_list', self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $str, self::TICKET))->errorCode);
        $extra = $this->list();
        $extra[0]['name'] = 'x';
        self::assertSame('bad_list', self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $extra, self::TICKET))->errorCode);
        self::$db->exec('UPDATE app_setting SET value_json = JSON_QUOTE(?) WHERE setting_key = ?', ['some-kit-run', RoyalMailBills::HOLD_SETTING]);
        self::assertSame('writes_held', self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $this->list(), self::TICKET, false, true))->errorCode);
        self::$db->exec('UPDATE app_setting SET value_json = JSON_QUOTE(?) WHERE setting_key = ?', ['', RoyalMailBills::HOLD_SETTING]);
        // another bill write holds the bills' lock: busy, nothing done
        $other = TestDb::connect();
        $name = 'cw_delivery_bills:' . (string) self::$db->value('SELECT DATABASE()');
        self::assertSame(1, (int) $other->value('SELECT GET_LOCK(?, 0)', [$name]));
        try {
            self::assertSame('busy', self::refused(fn () => (new RoyalMailBills(self::$db, null, 1))->placeLabels(self::system(), $this->acct['account'], $this->list(),
                self::TICKET, false, true))->errorCode);
        } finally {
            $other->value('SELECT RELEASE_LOCK(?)', [$name]);
        }
        self::assertSame($before, $this->state());
    }

    public function testDriftBeforeThePlacementIsRefused(): void
    {
        // a label of 24 Nov that no plan has taken yet (written past the import): the plan of the day would change it too
        self::$db->exec("INSERT INTO carrier_label (account_id, tracking_no, source, reference, channel_code, service_code, package, weight_g, manifest_no, manifest_day, "
            . "first_at, updated_at) VALUES (?, 'JV000009999GB', 'report', '1360009', 'api', 'TPM24HV', 'parcel', 300, 2288, '2026-11-24', NOW(6), NOW(6))", [$this->acct['account']]);
        $before = $this->state();
        $e = self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $this->list(), self::TICKET, false, true));
        self::assertSame('drift', $e->errorCode);
        self::assertSame($before, $this->state());
        self::rm()->replan(self::system(), null, 3650); // the nightly takes it; then the run goes through
        self::assertSame('applied', self::rm()->placeLabels(self::system(), $this->acct['account'], $this->list(), self::TICKET, false, true)['result']);
    }

    public function testAChangeBetweenTheDryRunAndTheApplyIsRefused(): void
    {
        $list = $this->list();
        self::assertSame('dry', self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET)['result']);
        // the bill replaced by a corrected file (one more row): every allocation of the bill is made again with new ids
        $page = RmBill::page([RmBill::line('2026-11-12', 'TPM', 2, 676, '943'), RmBill::line('2026-11-20', 'TPM', 2, 676, '943'),
            RmBill::line('2026-11-24', 'TPM', 2, 676, '943'), RmBill::line('2026-11-30', 'TPM', 1, 338, '943'), RmBill::line('2026-12-02', 'TPL', 1, 254, '943')]);
        self::assertSame('stored', self::rm()->replace(self::system(), $this->bill, $page)['result']);
        $before = $this->state();
        $e = self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true));
        self::assertSame('not_proven', $e->errorCode);
        self::assertSame($before, $this->state(), 'one changed row: nothing written');
    }

    public function testAnotherTicketsPlacementOrALaterMoveIsRefused(): void
    {
        $list = $this->list();
        self::assertSame('applied', self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true)['result']);
        // placing the same labels under another ticket: refused (placed otherwise)
        $e = self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $list, 'CW-1300'));
        self::assertSame('placed_otherwise', $e->detail['labels'][$list[0]['label_id']]['verdict']);
        // a later change: one placement ended by hand and the day planned again (the label back to held): the undo refuses whole
        self::$db->exec("UPDATE carrier_label_placed SET ended_at = NOW(6), ended_actor = 'system:someone' WHERE label_id = ? AND ended_at IS NULL", [$list[4]['label_id']]);
        self::rm()->replan(self::system(), null, 3650);
        $before = $this->state();
        $e = self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, true, true));
        self::assertSame('not_proven', $e->errorCode);
        self::assertSame('moved_since_the_apply', $e->detail['labels'][$list[4]['label_id']]['verdict']);
        self::assertSame($before, $this->state(), 'nothing written');
    }

    public function testABusyOrderLeavesItsDayDueAndARunAgainFinishes(): void
    {
        $list = $this->list();
        $other = TestDb::connect();
        $guard = OrderSnapshots::lockName($this->ex, '80446');
        self::assertSame(1, (int) $other->value('SELECT GET_LOCK(?, 0)', [$guard]));
        try {
            $r = self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true);
        } finally {
            $other->value('SELECT RELEASE_LOCK(?)', [$guard]);
        }
        self::assertSame('pending', $r['result']);
        self::assertSame(['2026-11-24'], $r['due'], 'the busy order\'s day stays due (the nightly, or a run again, finishes it)');
        $l = self::labels();
        self::assertSame(['held||||shop_unknown', "order|{$this->hy}|72975||"], [$l['JV000000446GB'], $l['JV000002975GB']]);
        $again = self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET);
        self::assertSame(['resume', 'resume'], [$again['result'], $again['state']], 'the dry run sees the written run to finish');
        $done = self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true);
        self::assertSame('applied', $done['result'], implode('; ', $done['settled']['why'] ?? []));
        self::assertSame("order|{$this->ex}|80446||", self::labels()['JV000000446GB']);
        self::assertSame([], self::$db->column('SELECT day FROM carrier_replan_due'));
        $this->assertRebuilds();
    }

    // ---- what the plan follows -------------------------------------------------------------------------------------------------------------------

    public function testAPinComesFirstAndOnlyAMoneyChannelsOrderCWHoldsIsFollowed(): void
    {
        $list = $this->list(['JV000002975GB']);
        $label = $list[0]['label_id'];
        $labels = [$label => ['id' => $label, 'tracking_no' => 'JV000002975GB', 'reference' => '2975', 'channel_code' => 'manual', 'manifest_day' => '2026-11-12']];
        $account = \CW\Profit\CarrierSettings::account(self::$db, $this->acct['account']);
        $place = static function (int $ch, string $ref) use ($label): void {
            self::$db->exec("INSERT INTO carrier_label_placed (label_id, channel_id, order_ref, ticket, placed_actor, placed_at) VALUES (?, ?, ?, 'CW-1247', 'system:t', NOW(6))",
                [$label, $ch, $ref]);
        };
        $place($this->hy, '72975');
        $placed = LabelDestinations::placed(self::$db, $labels);
        self::assertSame([$label], array_keys($placed));
        $v = [];
        self::assertSame(['dest' => 'order', 'channel_id' => $this->hy, 'order_ref' => '72975', 'parcel_ref' => null, 'party_id' => null, 'held_reason' => null],
            LabelDestinations::resolve(self::$db, $account, $labels, [], $v, $placed)[$label]);
        self::assertSame(["{$this->hy}|72975"], array_keys($v), 'the order\'s snapshot guards the write (DL68)');
        $pin = ['dest' => 'order', 'channel_id' => $this->vpg, 'order_ref' => '1001', 'parcel_ref' => 'odl:10010', 'party_id' => null, 'held_reason' => null];
        self::assertSame($pin, LabelDestinations::resolve(self::$db, $account, $labels, [$label => $pin], $v, $placed)[$label], 'a pin comes first');
        // a placement on an order CW does not hold, or on a website's: not followed (the rules: held)
        self::$db->exec("UPDATE carrier_label_placed SET ended_at = NOW(6), ended_actor = 'system:t' WHERE label_id = ?", [$label]);
        $place($this->hy, '99999');
        self::assertSame([], LabelDestinations::placed(self::$db, $labels), 'its order is not in CW');
        self::assertSame('held', LabelDestinations::resolve(self::$db, $account, $labels, [], $v, LabelDestinations::placed(self::$db, $labels))[$label]['dest']);
        self::$db->exec("UPDATE carrier_label_placed SET ended_at = NOW(6), ended_actor = 'system:t' WHERE label_id = ? AND ended_at IS NULL", [$label]);
        $place($this->vpg, '1001');
        self::assertSame([], LabelDestinations::placed(self::$db, $labels), 'a website\'s order: no money channel');
        // and the money switch off for the shop: not followed either
        self::$db->exec("UPDATE carrier_label_placed SET ended_at = NOW(6), ended_actor = 'system:t' WHERE label_id = ? AND ended_at IS NULL", [$label]);
        $place($this->hy, '72975');
        self::assertNotSame([], LabelDestinations::placed(self::$db, $labels));
        $this->setting('profit.money_from_hayativapes', '');
        self::assertSame([], LabelDestinations::placed(self::$db, $labels), 'its shop no money channel now');
        $this->setting('profit.money_from_hayativapes', '2026-11-01');
        self::$db->exec("UPDATE carrier_label_placed SET ended_at = NOW(6), ended_actor = 'system:t' WHERE label_id = ? AND ended_at IS NULL", [$label]);
        // at most one live placement a label (0100's unique live key)
        $place($this->hy, '72975');
        try {
            $place($this->hy, '72975');
            self::fail('a second live placement of a label');
        } catch (\PDOException $e) {
            self::assertSame(1062, \CW\Db::driverCode($e));
        }
        self::$db->exec("UPDATE carrier_label_placed SET ended_at = NOW(6), ended_actor = 'system:t' WHERE ended_at IS NULL");
    }

    public function testTheWriteReadsThePlacementsAgainUnderItsGuards(): void
    {
        $list = $this->list(['JV000002975GB']);
        $label = $list[0]['label_id'];
        self::$db->exec("INSERT INTO carrier_label_placed (label_id, channel_id, order_ref, ticket, placed_actor, placed_at) VALUES (?, ?, '72975', 'CW-1247', 'system:t', NOW(6))",
            [$label, $this->hy]);
        self::rm()->replan(self::system(), null, 3650);
        self::assertSame("order|{$this->hy}|72975||", self::labels()['JV000002975GB'], 'the nightly follows a placement');
        $account = \CW\Profit\CarrierSettings::account(self::$db, $this->acct['account']);
        $ctx = (new \ReflectionMethod(RoyalMailBills::class, 'ctx'))->invoke(null, self::$db, $account);
        $s = (new \ReflectionMethod(RoyalMailBills::class, 'scope'))->invoke(null, self::$db, $account, $ctx, ['F|2026-11-12|TPM'], [], [], null);
        self::assertSame("order|{$this->hy}|72975", $s['dests'][$label]['dest'] . '|' . $s['dests'][$label]['channel_id'] . '|' . $s['dests'][$label]['order_ref']);
        self::assertTrue(($s['verify'])(self::$db), 'nothing changed: the plan stands');
        self::$db->exec("UPDATE carrier_label_placed SET ended_at = NOW(6), ended_actor = 'system:t' WHERE label_id = ?", [$label]);
        self::assertFalse(($s['verify'])(self::$db), 'the placement ended since the plan: the plan is old (made again)');
        self::rm()->replan(self::system(), null, 3650);
        self::assertSame('held||||shop_unknown', self::labels()['JV000002975GB'], 'no placement: the rules again');
    }
}
