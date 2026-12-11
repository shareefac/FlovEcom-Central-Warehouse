<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Caller;
use CW\Clock;
use CW\Profit\DeliveryBills;
use CW\Profit\LabelDestinations;
use CW\Profit\OrderSnapshots;
use CW\Profit\RoyalMailBills;
use CW\Tests\Support\RecordingStatement;
use CW\Tests\Support\RmBill;
use CW\Tests\Support\RmFixtures;
use CW\Tests\Support\TestDb;

/**
 * CW-1247 (docs/decisions.md MC39; migration 0100): Royal Mail labels made by hand (channel `manual`, a bare order number) held `shop_unknown`,
 * placed by hand on their orders of the two money channels through RoyalMailBills::placeLabels: the dry run's plan made in a transaction rolled
 * back; the apply ONE guarded write (the placements and the allocations together, the approved plan or nothing: R1), its final state recorded
 * (R2); the undo proved from the placement row and the label's price as it is now (R3); an order later unpaid keeps its label (R4); never inside
 * an open transaction (R5); a plan reads the placements once and nothing with no money channel on (R8); the real guarded write rolled back when
 * its evidence changes while it waits (R10 a); production's shape: a WooCommerce order's ref is its number, several held day lines on one key
 * (R10 d); an error after the commit is "written" (R11). Made-up numbers in the shape of production's.
 */
final class HandPlacedLabelsTest extends HandLabelsTestCase
{
    /** A plan sha256 no dry run printed: for the runs refused before any plan is compared (D2: a write always names one). */
    private const ANY_PLAN = '0000000000000000000000000000000000000000000000000000000000000000';
    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} the dry run and the apply naming its plan */
    private function dryThenApply(?array $list = null, bool $undo = false): array
    {
        $list ??= $this->list();
        $dry = self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, $undo);
        self::assertSame('dry', $dry['result']);
        $r = self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, $undo, true, $dry['plan_sha256']);
        self::assertSame($undo ? 'undone' : 'applied', $r['result'], implode('; ', $r['settled']['why'] ?? []));
        return [$dry, $r];
    }

    /** The live identities a plan leaves: $ids less what it ends, with what it adds. @param list<string> $ids */
    private static function after(array $ids, array $plan): array
    {
        foreach ($plan['end'] as $e) {
            $i = array_search($e, $ids, true);
            self::assertNotFalse($i, 'an ended allocation was live');
            array_splice($ids, (int) $i, 1);
        }
        $ids = [...$ids, ...$plan['add']];
        sort($ids, SORT_STRING);
        return $ids;
    }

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
        self::assertSame('446', self::$db->value("SELECT order_ref FROM sale_order WHERE channel_id = ? AND order_no = '446'", [$this->ex]), 'a Woo order\'s ref is its number');
    }

    public function testDryShowsThePlanAndWritesNothing(): void
    {
        $before = $this->state();
        $r = self::rm()->placeLabels(self::system(), $this->acct['account'], $this->list(), self::TICKET);
        self::assertSame(['dry', 'start'], [$r['result'], $r['state']]);
        self::assertSame($before, $this->state(), 'a dry run writes nothing (the placements were rolled back)');
        self::assertSame(['F|2026-11-12|TPM', 'F|2026-11-20|TPM', 'F|2026-11-24|TPM', 'F|2026-12-02|TPL'], $r['keys'], 'only the labels\' own day x product keys');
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
        $orders = ["{$this->ex}|446" => 338, "{$this->ex}|447" => 338, "{$this->ex}|464" => 254, "{$this->hy}|2975" => 338, "{$this->hy}|3056" => 338];
        ksort($orders, SORT_STRING);
        self::assertSame($orders, $r['orders']);
        self::assertCount(6, $r['plan']['end'], 'five label prices and the held day-line share end');
        self::assertCount(6, $r['plan']['add']);
    }

    public function testTheApplyIsOneWriteOfTheApprovedPlanAndTheNightlyKeepsIt(): void
    {
        $ids = self::identities();
        $figures = self::figures();
        $vpgBefore = self::$db->all('SELECT * FROM carrier_allocation WHERE ended_at IS NULL AND channel_id = ? ORDER BY id', [$this->vpg]);
        [$dry, $r] = $this->dryThenApply();
        self::assertSame(self::after($ids, $dry['plan']), self::identities(), 'the write left exactly the dry run\'s plan (the plan-only dry run = the real write)');
        self::assertSame($dry['moves'], self::moved($figures, self::figures()), 'and moved exactly its profit days');
        self::assertSame($dry['plan_sha256'], $r['plan_sha256']);
        self::assertIsFloat($r['held_sec'], 'how long its order guards were held (DL92)');
        $l = self::labels();
        self::assertSame(["order|{$this->hy}|2975||", "order|{$this->hy}|3056||", "order|{$this->ex}|446||", "order|{$this->ex}|447||", "order|{$this->ex}|464||",
            'held||||shop_unknown'], [$l['JV000002975GB'], $l['JV000003056GB'], $l['JV000000446GB'], $l['JV000000447GB'], $l['JV000000464GB'], $l['JV000005534GB']]);
        self::assertSame([338, 338, 338, 338, 254], [DeliveryBills::orderCost(self::$db, $this->hy, '2975'), DeliveryBills::orderCost(self::$db, $this->hy, '3056'),
            DeliveryBills::orderCost(self::$db, $this->ex, '446'), DeliveryBills::orderCost(self::$db, $this->ex, '447'), DeliveryBills::orderCost(self::$db, $this->ex, '464')]);
        self::assertSame(2282, (int) self::$db->value('SELECT SUM(pence) FROM carrier_allocation WHERE invoice_id = ? AND ended_at IS NULL', [$this->bill]));
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM carrier_label WHERE cw_order_ref IS NOT NULL AND cw_channel_id IN (?, ?)', [$this->hy, $this->ex]),
            'a placed label is never pinned');
        self::assertSame([], self::$db->column('SELECT invoice_id FROM carrier_pin_due'), 'its pins due drained (none of a reference\'s)');
        self::assertSame([], self::$db->column('SELECT day FROM carrier_replan_due'), 'nothing left due: one write');
        self::assertSame(5, (int) self::$db->value("SELECT COUNT(*) FROM carrier_label_placed WHERE ended_at IS NULL AND ticket = 'CW-1247' AND placed_actor = 'system:cw1247_place_labels'"));
        $audit = json_decode((string) self::$db->value("SELECT detail FROM audit_log WHERE action = 'delivery_label.place'"), true);
        self::assertSame([5, 1606, 'CW-1247', $dry['plan_sha256']], [$audit['labels'], $audit['label_pence'], $audit['ticket'], $audit['plan_sha256']]);
        self::assertCount(5, $audit['final_labels'], 'R2: the approved plan\'s final state recorded with the write');
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $audit['final_rows_sha256']);
        self::assertSame(array_map(static fn (array $a): string => \CW\Profit\PooledPlanner::identity($a), $vpgBefore),
            array_map(static fn (array $a): string => \CW\Profit\PooledPlanner::identity($a), self::$db->all('SELECT * FROM carrier_allocation WHERE ended_at IS NULL '
                . 'AND channel_id = ? ORDER BY id', [$this->vpg])), 'Vape and Go\'s allocations did not move (its day-line share is the same)');
        $this->assertRebuilds();
        // the nightly (and any replan) leaves them on their orders: a placement is followed by every plan
        $now = self::identities();
        self::rm()->replan(self::system(), null, 3650);
        self::assertSame($now, self::identities(), 'the nightly moves nothing back');
        // R2: run again: 'same' only with the recorded plan and the recorded final state
        self::assertSame('same', self::rm()->placeLabels(self::system(), $this->acct['account'], $this->list(), self::TICKET, false, true, $dry['plan_sha256'])['result']);
        self::assertSame('plan_changed', self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $this->list(), self::TICKET, false, true,
            str_repeat('0', 64)))->errorCode, 'another plan than the recorded one');
        // a label of 24 Nov comes in later (planned at once): the key's rows are no longer the recorded final state
        RmFixtures::labels(self::rm(), self::system(), $this->acct['account'], [RmFixtures::label('JV000001003GB', 'TPM24HV', '2026-11-24', '1360003')], 'report');
        $again = self::rm()->placeLabels(self::system(), $this->acct['account'], $this->list(), self::TICKET, false, true, $dry['plan_sha256']);
        self::assertSame('differs', $again['result'], 'never "same" when the live state is not the recorded one');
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

    /** R5: a write never runs inside a caller's open transaction (its guards would be let go before the caller's commit); a dry run may. */
    public function testAnApplyInsideAnOpenTransactionIsRefused(): void
    {
        $list = $this->list();
        $before = $this->state();
        self::$db->pdo()->beginTransaction();
        try {
            self::assertSame('in_transaction', self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true))->errorCode);
            self::assertSame('in_transaction', self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, true, true))->errorCode);
            self::assertSame('dry', self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET)['result'], 'a dry run: its own savepoint');
            self::assertTrue(self::$db->pdo()->inTransaction(), 'the caller\'s transaction is still open (never committed or ended: lesson 62)');
        } finally {
            self::$db->pdo()->rollBack();
        }
        self::assertSame($before, $this->state());
    }

    public function testUndoPutsBackTheSameAllocationsAndFigures(): void
    {
        $ids = self::identities();
        $figures = self::figures();
        $list = $this->list();
        $this->dryThenApply($list);
        [$dry] = $this->dryThenApply($list, true);
        $back = $this->expectedMoves();
        foreach ($back as $k => $v) {
            $back[$k] = -$v;
        }
        self::assertSame($back, $dry['moves'], 'the undo moves the same figures back');
        self::assertSame($ids, self::identities(), 'the same allocations as before the apply (new rows, the same identities)');
        self::assertSame([], self::moved($figures, self::figures()), 'the profit days as before');
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM carrier_label_placed WHERE ended_at IS NULL'));
        self::assertSame(5, (int) self::$db->value("SELECT COUNT(*) FROM carrier_label_placed WHERE ended_actor = 'system:cw1247_place_labels'"), 'the placements are kept, ended');
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'delivery_label.unplace'"));
        $this->assertRebuilds();
        self::assertSame('same', self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, true, true, $dry['plan_sha256'])['result'],
            'undo again: nothing to do');
        // placed again later: the same list (its held allocations were ended and made again) is refused; a new list is needed
        self::assertSame('not_proven', self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET))->errorCode);
        self::assertSame('dry', self::rm()->placeLabels(self::system(), $this->acct['account'], $this->list(), self::TICKET)['result']);
    }

    // ---- R3: the undo from the placement row and the label's price as it is now ----------------------------------------------------------------

    public function testUndoAfterTheBillWasReplaced(): void
    {
        $list = $this->list();
        $this->dryThenApply($list);
        // a corrected file of the bill (one more row): every allocation of it made again, on new rows of a new bill; the labels stay on their orders
        self::assertSame('stored', self::rm()->replace(self::system(), $this->bill, RmBill::page([RmBill::line('2026-11-12', 'TPM', 2, 676, '943'),
            RmBill::line('2026-11-20', 'TPM', 2, 676, '943'), RmBill::line('2026-11-24', 'TPM', 2, 676, '943'), RmBill::line('2026-11-30', 'TPM', 1, 338, '943'),
            RmBill::line('2026-12-02', 'TPL', 1, 254, '943')]))['result']);
        self::assertSame("order|{$this->ex}|446||", self::labels()['JV000000446GB']);
        [$dry] = $this->dryThenApply($list, true);
        self::assertSame('start', $dry['state']);
        $l = self::labels();
        foreach (array_keys($this->hand) as $t) {
            self::assertSame('held||||shop_unknown', $l[$t], "{$t}: held again (its price on the new bill)");
        }
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM carrier_label_placed WHERE ended_at IS NULL'));
        $this->assertRebuilds();
    }

    /** R4 + R3: an order later not paid keeps its placed label (as a pin): it counts on no day; the undo still works (no paid check). */
    public function testAnOrderLaterNotPaidKeepsItsLabelAndTheUndoStillWorks(): void
    {
        $list = $this->list();
        $this->dryThenApply($list);
        $day = self::figures()["2026-11-21|{$this->ex}|delivery_cost"];
        $this->order($this->ex, '446', '446', null, 2, '2026-11-21T10:00:00Z'); // its paid time gone (a later snapshot)
        self::assertNull(self::$db->value("SELECT day FROM sale_order WHERE channel_id = ? AND order_ref = '446'", [$this->ex]), 'not paid now');
        self::rm()->replan(self::system(), null, 3650);
        self::assertSame("order|{$this->ex}|446||", self::labels()['JV000000446GB'], 'its label stays on its order (as a pinned one)');
        self::assertSame(338, DeliveryBills::orderCost(self::$db, $this->ex, '446'));
        self::assertSame($day - 338, self::figures()["2026-11-21|{$this->ex}|delivery_cost"], 'it counts on no day while the order is not paid');
        $this->assertRebuilds();
        $this->dryThenApply($list, true);
        self::assertSame('held||||shop_unknown', self::labels()['JV000000446GB']);
        $this->assertRebuilds();
    }

    public function testUndoAfterASecondOrderOfTheNumber(): void
    {
        $list = $this->list();
        $this->dryThenApply($list);
        $this->order($this->ex, '9446', '446', '2026-11-22T10:00:00Z'); // a second Elux order 446: the placement names its order by ref
        $this->dryThenApply($list, true);
        self::assertSame('held||||shop_unknown', self::labels()['JV000000446GB']);
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM carrier_label_placed WHERE ended_at IS NULL'));
    }

    public function testUndoWhenAShopsMoneyIsOffEndsItsPlacementsOnly(): void
    {
        $list = $this->list();
        $this->dryThenApply($list);
        $this->setting('profit.money_from_eluxsalt', '');
        self::rm()->replan(self::system(), null, 3650); // the nightly: Elux's placements followed no more, its labels held by the rules again
        self::assertSame('held||||shop_unknown', self::labels()['JV000000446GB']);
        self::assertSame("order|{$this->hy}|2975||", self::labels()['JV000002975GB']);
        [$dry] = $this->dryThenApply($list, true);
        self::assertSame(2, count(array_filter($dry['plan']['end'], static fn (string $e): bool => str_contains($e, '#label#'))), 'only Hayati\'s two prices move; Elux\'s '
            . 'placements just end');
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM carrier_label_placed WHERE ended_at IS NULL'));
        $this->setting('profit.money_from_eluxsalt', '2026-11-01');
        self::rm()->replan(self::system(), null, 3650);
        foreach (array_keys($this->hand) as $t) {
            self::assertSame('held||||shop_unknown', self::labels()[$t]);
        }
    }

    /**
     * The tool runs on production as the app login (cw_app: its grants by Grants::apply, not the admin login the tests use): the dry run, the apply
     * and the undo with exactly those rights.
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
            $dry = self::rm($app)->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET);
            $r = self::rm($app)->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true, $dry['plan_sha256']);
            self::assertSame('applied', $r['result'], implode('; ', $r['settled']['why'] ?? []));
            self::assertSame("order|{$this->ex}|446||", self::labels()['JV000000446GB']);
            $undo = self::rm($app)->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, true);
            self::assertSame('undone', self::rm($app)->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, true, true, $undo['plan_sha256'])['result']);
            self::assertSame($ids, self::identities());
        } finally {
            $server->pdo()->exec("DROP USER IF EXISTS {$account}");
        }
    }

    // ---- refusals: nothing changes ---------------------------------------------------------------------------------------------------------------

    public function testTwoOrdersOfTheNumberUnpaidOrOutOfTheWindowAreNotProven(): void
    {
        $this->order($this->ex, '9446', '446', '2026-11-22T10:00:00Z'); // a second Elux order 446
        $this->order($this->ex, '448', '448', null); // not paid: the list sends label 447 to it
        $this->order($this->hy, '3057', '3057', '2026-11-22T10:00:00Z'); // paid 2 days AFTER label 3056's day: the list sends 3056 to it
        $this->order($this->ex, '465', '465', '2026-11-11T10:00:00Z'); // paid 21 days before label 464's day: the window's last day (+21)
        $list = $this->list();
        $no = array_column($list, 'order_no', 'label_id');
        foreach ($list as $i => $e) {
            $list[$i]['order_no'] = match ($e['order_no']) {
                '447' => '448', '3056' => '3057', '464' => '465', default => $e['order_no'],
            };
        }
        $before = $this->state();
        $e = self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true, self::ANY_PLAN));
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
        $e = self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $vpg, self::TICKET, false, true, self::ANY_PLAN));
        self::assertSame('not_a_money_channel', $e->detail['labels'][$list[0]['label_id']]['verdict']);
        $wrong = $list;
        $wrong[1]['pence'] = 339;
        $e = self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $wrong, self::TICKET, false, true, self::ANY_PLAN));
        self::assertSame('row_differs', $e->detail['labels'][$list[1]['label_id']]['verdict']);
        $day = $list;
        $day[2]['day'] = '2026-11-25';
        $e = self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $day, self::TICKET, false, true, self::ANY_PLAN));
        self::assertSame('row_differs', $e->detail['labels'][$list[2]['label_id']]['verdict']);
        $bad = $list;
        $bad[2]['day'] = '2026-11-31';
        self::assertSame('bad_list', self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $bad, self::TICKET))->errorCode, 'no such day');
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
        self::assertSame('writes_held', self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $this->list(), self::TICKET, false, true, self::ANY_PLAN))->errorCode);
        self::$db->exec('UPDATE app_setting SET value_json = JSON_QUOTE(?) WHERE setting_key = ?', ['', RoyalMailBills::HOLD_SETTING]);
        // another bill write holds the bills' lock: busy, nothing done
        $other = TestDb::connect();
        $name = 'cw_delivery_bills:' . (string) self::$db->value('SELECT DATABASE()');
        self::assertSame(1, (int) $other->value('SELECT GET_LOCK(?, 0)', [$name]));
        try {
            self::assertSame('busy', self::refused(fn () => (new RoyalMailBills(self::$db, null, 1))->placeLabels(self::system(), $this->acct['account'], $this->list(),
                self::TICKET, false, true, self::ANY_PLAN))->errorCode);
        } finally {
            $other->value('SELECT RELEASE_LOCK(?)', [$name]);
        }
        self::assertSame($before, $this->state());
    }

    public function testDriftBeforeThePlacementIsRefused(): void
    {
        // a label of 24 Nov that no plan has taken yet (written past the import): the plan of the key would change it too
        self::$db->exec("INSERT INTO carrier_label (account_id, tracking_no, source, reference, channel_code, service_code, package, weight_g, manifest_no, manifest_day, "
            . "first_at, updated_at) VALUES (?, 'JV000009999GB', 'report', '1360009', 'api', 'TPM24HV', 'parcel', 300, 2288, '2026-11-24', NOW(6), NOW(6))", [$this->acct['account']]);
        $before = $this->state();
        $e = self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $this->list(), self::TICKET, false, true, self::ANY_PLAN));
        self::assertSame('drift', $e->errorCode);
        self::assertSame($before, $this->state());
        self::rm()->replan(self::system(), null, 3650); // the nightly takes it; then the run goes through
        $this->dryThenApply();
    }

    public function testAChangeBetweenTheDryRunAndTheApplyIsRefused(): void
    {
        $list = $this->list();
        $dry = self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET);
        // the bill replaced by a corrected file (one more row): every allocation of the bill is made again with new ids
        self::assertSame('stored', self::rm()->replace(self::system(), $this->bill, RmBill::page([RmBill::line('2026-11-12', 'TPM', 2, 676, '943'),
            RmBill::line('2026-11-20', 'TPM', 2, 676, '943'), RmBill::line('2026-11-24', 'TPM', 2, 676, '943'), RmBill::line('2026-11-30', 'TPM', 1, 338, '943'),
            RmBill::line('2026-12-02', 'TPL', 1, 254, '943')]))['result']);
        $before = $this->state();
        $e = self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true, $dry['plan_sha256']));
        self::assertSame('not_proven', $e->errorCode);
        self::assertSame($before, $this->state(), 'one changed row: nothing written');
    }

    public function testAnotherTicketsPlacementOrALaterChangeIsRefused(): void
    {
        $list = $this->list();
        $this->dryThenApply($list);
        // placing the same labels under another ticket: refused (placed otherwise)
        $e = self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $list, 'CW-1300'));
        self::assertSame('placed_otherwise', $e->detail['labels'][$list[0]['label_id']]['verdict']);
        // a later change: one placement ended by someone else (not this tool's undo): the undo refuses whole
        self::$db->exec("UPDATE carrier_label_placed SET ended_at = NOW(6), ended_actor = 'system:someone' WHERE label_id = ? AND ended_at IS NULL", [$list[4]['label_id']]);
        self::rm()->replan(self::system(), null, 3650);
        $before = $this->state();
        $e = self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, true, true, self::ANY_PLAN));
        self::assertSame('not_proven', $e->errorCode);
        self::assertSame('not_placed_by_this_ticket', $e->detail['labels'][$list[4]['label_id']]['verdict']);
        self::assertSame($before, $this->state(), 'nothing written');
    }

    /** R1: an order busy past the write's budget: the whole apply is refused busy, nothing written (no half of it); then it goes through. */
    public function testABusyOrderRefusesTheWholeApply(): void
    {
        $list = $this->list();
        $dry = self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET);
        $before = $this->state();
        $other = TestDb::connect();
        $guard = OrderSnapshots::lockName($this->ex, '446');
        self::assertSame(1, (int) $other->value('SELECT GET_LOCK(?, 0)', [$guard]));
        try {
            self::assertSame('busy', self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true,
                $dry['plan_sha256']))->errorCode);
        } finally {
            $other->value('SELECT RELEASE_LOCK(?)', [$guard]);
        }
        self::assertSame($before, $this->state(), 'nothing written: no placement, no allocation, nothing due');
        self::assertSame('applied', self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true, $dry['plan_sha256'])['result']);
    }

    // ---- R10 (a): the REAL guarded write, its evidence changed while it waits for a busy order -----------------------------------------------

    /** The nightly's own write: a placement ended by another session while the write waits: its stale attempt is rolled back, none committed. */
    public function testAPlacementEndedWhileTheNightlyWaitsIsNeverWritten(): void
    {
        $label = $this->list(['JV000002975GB'])[0]['label_id'];
        self::$db->exec("INSERT INTO carrier_label_placed (label_id, channel_id, order_ref, ticket, placed_actor, placed_at) VALUES (?, ?, '2975', 'CW-1247', 'system:t', NOW(6))",
            [$label, $this->hy]);
        $child = self::childHold(OrderSnapshots::lockName($this->hy, '2975'), 1.5,
            "UPDATE carrier_label_placed SET ended_at = NOW(6), ended_actor = 'system:other' WHERE label_id = ? AND ended_at IS NULL", [$label]);
        try {
            self::rm()->replan(self::system(), $this->acct['account'], 3650);
        } finally {
            self::childEnd($child);
        }
        self::assertSame('held||||shop_unknown', self::labels()['JV000002975GB'], 'held: the placement ended before the write committed');
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM carrier_allocation WHERE label_id = ? AND dest = 'order'", [$label]),
            'no allocation on the order was ever committed (the attempt planned with the placement was rolled back by its verify)');
    }

    /** The tool's apply: a CW parcel for an unlisted label of one of its keys comes while it waits: rolled back whole, nothing written. */
    public function testAParcelThatComesWhileTheApplyWaitsRollsItBack(): void
    {
        self::vpgOrder($this->vpg, '1003', '1360003', '2026-11-19T09:00:00Z', ['JV000009003GB' => '2026-11-20T10:00:00Z']);
        $list = $this->list();
        $dry = self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET);
        $before = $this->state();
        // the parked label 5534 (20 Nov, the key of 3056) gets a CW parcel: its own destination changes (held ref_differs), in a key the run plans
        $child = self::childHold(OrderSnapshots::lockName($this->ex, '446'), 1.5, "UPDATE sale_parcel SET tracking_no = 'JV000005534GB' WHERE channel_id = ? AND order_ref = '1003'",
            [$this->vpg]);
        try {
            $e = self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true, $dry['plan_sha256']));
        } finally {
            self::childEnd($child);
        }
        self::assertSame('plan_changed', $e->errorCode);
        self::assertSame($before, $this->state(), 'nothing written: the placements, the allocations, the profit days and the audit rolled back');
    }

    // ---- R10 (d): production's shape: several held day lines on one key ----------------------------------------------------------------------

    public function testSeveralHeldDayLinesOnOneKeyMoveWithTheirLabels(): void
    {
        // a second bill with a row of 24 Nov: its money is the key's tail line, split by the holders as the first bill's day line
        self::rm()->upload(self::system(), $this->acct['account'], RmBill::page([RmBill::line('2026-11-24', 'TPM', 1, 300, '943')], ['invoice' => '9070000002']));
        self::assertSame(2, (int) self::$db->value("SELECT COUNT(DISTINCT invoice_id) FROM carrier_allocation WHERE ended_at IS NULL AND dest = 'held' AND kind = 'day_line' "
            . "AND day = '2026-11-24'"), 'two held day lines on one key');
        $ids = self::identities();
        $figures = self::figures();
        [$dry] = $this->dryThenApply();
        self::assertSame(self::after($ids, $dry['plan']), self::identities());
        self::assertSame($dry['moves'], self::moved($figures, self::figures()));
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM carrier_allocation WHERE ended_at IS NULL AND dest = 'held' AND day = '2026-11-24'"),
            'every held share of the key moved with its labels');
        self::assertCount(2, $dry['bills'], 'both bills, each still its net');
        $this->assertRebuilds();
        $this->dryThenApply(null, true);
        self::assertSame($ids, self::identities());
    }

    // ---- R11: an error after the commit ----------------------------------------------------------------------------------------------------

    public function testAnErrorAfterTheCommitIsWritten(): void
    {
        $list = $this->list();
        $dry = self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET);
        $probe = TestDb::connect();
        // the service's clock fails once the placements are COMMITTED (another session sees them): the check after the write cannot run
        $clock = static function () use ($probe): \DateTimeImmutable {
            if ((int) $probe->value('SELECT COUNT(*) FROM carrier_label_placed WHERE ended_at IS NULL') > 0) {
                throw new \RuntimeException('the clock after the commit');
            }
            return Clock::now();
        };
        $rm = new RoyalMailBills(self::$db, $clock);
        $e = self::refused(fn () => $rm->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true, $dry['plan_sha256']));
        self::assertSame('written', $e->errorCode);
        self::assertStringStartsWith('WRITTEN', $e->getMessage());
        self::assertTrue($rm->placeCommitted());
        self::assertSame("order|{$this->ex}|446||", self::labels()['JV000000446GB'], 'committed');
        self::assertSame('same', self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true, $dry['plan_sha256'])['result'],
            'the same command again checks it and says same');
    }

    // ---- round 2 (the lead's D1-D10) ---------------------------------------------------------------------------------------------------------

    /** D1: a snapshot that renumbers order 446 (keeping its paid day) while the apply waits for its guard: plan_changed, nothing written. */
    public function testARenumberedOrderWhileTheApplyWaitsIsRefused(): void
    {
        $list = $this->list();
        $dry = self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET);
        $before = $this->state();
        $body = $this->body($this->ex, '446', '9446', '2026-11-21T10:00:00Z', 2);
        $child = self::childHold(OrderSnapshots::lockName($this->ex, '446'), 1.5, '', [], '(new \CW\Profit\OrderSnapshots($db))->store(' . $this->ex . ", '446', "
            . var_export($body, true) . ", 'api');");
        try {
            $e = self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true, $dry['plan_sha256']));
        } finally {
            self::childEnd($child);
        }
        self::assertSame('plan_changed', $e->errorCode);
        self::assertSame('9446', self::$db->value("SELECT order_no FROM sale_order WHERE channel_id = ? AND order_ref = '446'", [$this->ex]), 'renumbered, its paid day kept');
        self::assertSame($before['alloc'], $this->state()['alloc'], 'no allocation written');
        self::assertSame([], self::$db->all('SELECT * FROM carrier_label_placed'), 'no placement written');
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'delivery_label.%'"));
    }

    /** D1: under the guards the orders are proved again even when no snapshot version moved (a number changed in place): plan_changed. */
    public function testAnOrderNumberChangedUnderTheGuardsIsRefused(): void
    {
        $list = $this->list();
        $dry = self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET);
        $before = $this->state();
        $child = self::childHold(OrderSnapshots::lockName($this->ex, '446'), 1.5, "UPDATE sale_order SET order_no = '9446' WHERE channel_id = ? AND order_ref = '446'", [$this->ex]);
        try {
            $e = self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true, $dry['plan_sha256']));
        } finally {
            self::childEnd($child);
        }
        self::$db->exec("UPDATE sale_order SET order_no = '446' WHERE channel_id = ? AND order_ref = '446'", [$this->ex]); // put back for the invariants
        self::assertSame('plan_changed', $e->errorCode);
        self::assertSame($before, $this->state(), 'nothing written');
    }

    /** D1: a second order of the number stored while the apply waits: plan_changed, nothing written. */
    public function testASecondOrderOfTheNumberWhileTheApplyWaitsIsRefused(): void
    {
        $list = $this->list();
        $dry = self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET);
        $before = $this->state();
        $body = $this->body($this->ex, '9447', '446', '2026-11-22T10:00:00Z');
        $child = self::childHold(OrderSnapshots::lockName($this->ex, '446'), 1.5, '', [], '(new \CW\Profit\OrderSnapshots($db))->store(' . $this->ex . ", '9447', "
            . var_export($body, true) . ", 'api');");
        try {
            $e = self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true, $dry['plan_sha256']));
        } finally {
            self::childEnd($child);
        }
        self::assertSame('plan_changed', $e->errorCode);
        self::assertSame($before['alloc'], $this->state()['alloc']);
        self::assertSame([], self::$db->all('SELECT * FROM carrier_label_placed'));
    }

    /** D2: a write names its plan; the sha is bound to what the run writes or ends: two undos ending different placements never share one. */
    public function testAWriteNamesItsPlanAndTheShaIsBoundToItsTargets(): void
    {
        $list = $this->list();
        $before = $this->state();
        self::assertSame('plan_needed', self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true))->errorCode);
        self::assertSame('plan_needed', self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true, 'abc'))->errorCode);
        self::assertSame($before, $this->state());
        [$dry] = $this->dryThenApply($list);
        self::assertSame('plan_needed', self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, true, true))->errorCode);
        // Elux's money off and the nightly run: its placements are followed no more; undoing one of them ends a placement and moves no price
        $this->setting('profit.money_from_eluxsalt', '');
        self::rm()->replan(self::system(), null, 3650);
        $a = self::rm()->placeLabels(self::system(), $this->acct['account'], $this->listOf($list, ['JV000000446GB']), self::TICKET, true);
        $b = self::rm()->placeLabels(self::system(), $this->acct['account'], $this->listOf($list, ['JV000000447GB']), self::TICKET, true);
        self::assertSame([[], [], [], []], [$a['plan']['end'], $a['plan']['add'], $b['plan']['end'], $b['plan']['add']], 'both only end a placement');
        self::assertNotSame($a['plan_sha256'], $b['plan_sha256'], 'two undos ending different placements: two plans');
        self::assertSame('plan_changed', self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $this->listOf($list, ['JV000000447GB']),
            self::TICKET, true, true, $a['plan_sha256']))->errorCode, 'one undo\'s plan never writes the other');
        self::assertNotSame($dry['plan_sha256'], self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, true)['plan_sha256']);
        $this->setting('profit.money_from_eluxsalt', '2026-11-01');
    }

    /** @param list<array<string, mixed>> $list @param list<string> $tracking @return list<array<string, mixed>> the entries of these labels */
    private function listOf(array $list, array $tracking): array
    {
        $ids = array_map('intval', self::$db->column('SELECT id FROM carrier_label WHERE tracking_no IN (' . implode(', ', array_fill(0, count($tracking), '?')) . ')', $tracking));
        return array_values(array_filter($list, static fn (array $e): bool => in_array($e['label_id'], $ids, true)));
    }

    /** D3: the apply and the undo queue no pin and drain no one else's: an older pending pin of another bill stays as it was. */
    public function testTheRunLeavesOtherBillsPendingPinsAlone(): void
    {
        $other = (int) self::rm()->upload(self::system(), $this->acct['account'], RmBill::page([RmBill::line('2026-11-30', 'TPM', 1, 338, '943')], ['invoice' => '9070000004']))['invoice_id'];
        self::$db->exec("INSERT INTO carrier_pin_due (invoice_id, live_at) VALUES (?, '2026-12-01 00:00:00.000000')", [$other]);
        $pending = self::$db->all('SELECT * FROM carrier_pin_due ORDER BY invoice_id');
        $this->dryThenApply();
        self::assertSame($pending, self::$db->all('SELECT * FROM carrier_pin_due ORDER BY invoice_id'), 'the apply queued no pin and drained none');
        $this->dryThenApply(null, true);
        self::assertSame($pending, self::$db->all('SELECT * FROM carrier_pin_due ORDER BY invoice_id'), 'and so did the undo');
        self::$db->exec('DELETE FROM carrier_pin_due WHERE invoice_id = ?', [$other]);
    }

    /** D4: an undo after a shop's money was switched off and before the nightly: refused, saying what to run first; after it, it goes through. */
    public function testAnUndoBeforeTheNightlySaysWhatToRunFirst(): void
    {
        $list = $this->list();
        $this->dryThenApply($list);
        $this->setting('profit.money_from_eluxsalt', '');
        $before = $this->state();
        $e = self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, true));
        self::assertSame('drift', $e->errorCode);
        // FC2: wait for the scheduled nightly; never the match by hand (it replans every account, DPD too)
        self::assertStringContainsString('WAIT for the scheduled nightly match (03:35 UK), then run this undo again', $e->getMessage());
        self::assertStringContainsString('Never run bin/match_delivery_bills.php by hand', $e->getMessage());
        self::assertSame($before, $this->state());
        self::rm()->replan(self::system(), null, 3650); // the scheduled nightly's own replan
        $this->dryThenApply($list, true);
        $this->setting('profit.money_from_eluxsalt', '2026-11-01');
        self::rm()->replan(self::system(), null, 3650);
    }

    /** D5: 'same' reads the recorded keys' CURRENT rows whole: a credit line a later bill adds to one of them is a difference. */
    public function testALaterCreditLineOnAKeyIsADifference(): void
    {
        [$dry] = $this->dryThenApply();
        self::assertSame('same', self::rm()->placeLabels(self::system(), $this->acct['account'], $this->list(), self::TICKET, false, true, $dry['plan_sha256'])['result']);
        // a later bill: a credit of 24 Nov TPM (on the key of 446 and 447) and a charge of another day
        self::rm()->upload(self::system(), $this->acct['account'], RmBill::page([RmBill::line('2026-11-24', 'TPM', 1, -100, '943'), RmBill::line('2026-11-30', 'TPM', 1, 338, '943')],
            ['invoice' => '9070000005']));
        $r = self::rm()->placeLabels(self::system(), $this->acct['account'], $this->list(), self::TICKET, false, true, $dry['plan_sha256']);
        self::assertSame('differs', $r['result']);
        self::assertStringContainsString('other rows now (1 more, 0 fewer)', implode('; ', $r['settled']['why']));
    }

    /** D6: a fresh apply that committed but whose check after it finds a change made right after the commit: 'unsettled' (written). */
    public function testAFreshApplyWhoseCheckDiffersIsUnsettled(): void
    {
        self::vpgOrder($this->vpg, '1003', '1360003', '2026-11-19T09:00:00Z', ['JV000009003GB' => '2026-11-20T10:00:00Z']);
        $list = $this->list();
        $dry = self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET);
        $probe = TestDb::connect();
        $done = false;
        // right after the commit (another session sees the placements), a CW parcel comes for the parked label of a planned key
        $clock = static function () use ($probe, &$done): \DateTimeImmutable {
            if (!$done && (int) $probe->value('SELECT COUNT(*) FROM carrier_label_placed WHERE ended_at IS NULL') > 0) {
                $done = true;
                $probe->exec("UPDATE sale_parcel SET tracking_no = 'JV000005534GB' WHERE order_ref = '1003'");
            }
            return Clock::now();
        };
        $rm = new RoyalMailBills(self::$db, $clock);
        $r = $rm->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true, $dry['plan_sha256']);
        self::assertSame('unsettled', $r['result']);
        self::assertTrue($rm->placeCommitted());
        self::assertSame("order|{$this->ex}|446||", self::labels()['JV000000446GB'], 'the write stands');
        self::assertStringContainsString('still changes', implode('; ', $r['settled']['why']));
    }

    /** D7: the write's end not confirmed: 'uncertain' with this attempt's id; its audit row is there exactly when it committed. */
    public function testAnUnconfirmedWriteNamesItsAttempt(): void
    {
        $list = $this->list();
        $dry = self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET);
        RoyalMailBills::$placeFault = static function (string $stage): void {
            if ($stage === 'before_commit') {
                throw new \PDOException('the connection went away before the commit');
            }
        };
        $e = self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true, $dry['plan_sha256']));
        self::assertSame('uncertain', $e->errorCode);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/D', $e->detail['attempt']);
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE JSON_UNQUOTE(JSON_EXTRACT(detail, '$.attempt')) = ?", [$e->detail['attempt']]),
            'not committed: no record of it');
        self::assertSame([], self::$db->all('SELECT * FROM carrier_label_placed'));
        RoyalMailBills::$placeFault = static function (string $stage): void {
            if ($stage === 'after_commit') {
                throw new \PDOException('the answer of the commit was lost');
            }
        };
        $e = self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true, $dry['plan_sha256']));
        RoyalMailBills::$placeFault = null;
        self::assertSame('uncertain', $e->errorCode);
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE JSON_UNQUOTE(JSON_EXTRACT(detail, '$.attempt')) = ?", [$e->detail['attempt']]),
            'committed: its record is there');
        self::assertSame('same', self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true, $dry['plan_sha256'])['result']);
    }

    /** D10: the write's last check reads the money channels itself: a shop's money switched off since the plan makes the plan old. */
    public function testTheVerifyReadsTheMoneyChannelsItself(): void
    {
        $label = $this->list(['JV000000446GB'])[0]['label_id'];
        self::$db->exec("INSERT INTO carrier_label_placed (label_id, channel_id, order_ref, ticket, placed_actor, placed_at) VALUES (?, ?, '446', 'CW-1247', 'system:t', NOW(6))",
            [$label, $this->ex]);
        $account = \CW\Profit\CarrierSettings::account(self::$db, $this->acct['account']);
        $ctx = (new \ReflectionMethod(RoyalMailBills::class, 'ctx'))->invoke(null, self::$db, $account);
        $s = (new \ReflectionMethod(RoyalMailBills::class, 'scope'))->invoke(null, self::$db, $account, $ctx, ['F|2026-11-24|TPM'], [], [], null);
        self::assertSame('order', $s['dests'][$label]['dest']);
        self::assertTrue(($s['verify'])(self::$db));
        $this->setting('profit.money_from_eluxsalt', '');
        self::assertFalse(($s['verify'])(self::$db), 'its shop\'s money off since the plan: the placement is followed no more, the plan is old');
        $this->setting('profit.money_from_eluxsalt', '2026-11-01');
        self::$db->exec("UPDATE carrier_label_placed SET ended_at = NOW(6), ended_actor = 'system:t' WHERE ended_at IS NULL");
    }

    // ---- the final review (the lead's FC1-FC8) -------------------------------------------------------------------------------------------------

    /** FC1: the placed order's ref must BE its number (as every order of these WooCommerce shops has it). */
    public function testAnOrderWhoseRefIsNotItsNumberIsNotProven(): void
    {
        $this->order($this->ex, '7465', '4640', '2026-12-02T10:00:00Z'); // a ref that is not its number
        $list = $this->list();
        foreach ($list as $i => $e) {
            if ($e['order_no'] === '464') {
                $list[$i]['order_no'] = '4640';
                $label = $e['label_id'];
            }
        }
        $before = $this->state();
        $e = self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET));
        self::assertSame('not_proven', $e->errorCode);
        self::assertSame('ref_is_not_its_number', $e->detail['labels'][$label]['verdict']);
        self::assertSame($before, $this->state());
    }

    /** FC3: the undo ends exactly the placement rows it proved: one replaced (same label, ticket, order, new row) while it waits: plan_changed. */
    public function testAnUndoEndsOnlyThePlacementsItProved(): void
    {
        $list = $this->list();
        $this->dryThenApply($list);
        $udry = self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, true);
        $label = $this->list(['JV000000446GB'])[0]['label_id'];
        $code = '$db->exec("UPDATE carrier_label_placed SET ended_at = NOW(6), ended_actor = \'system:other\' WHERE label_id = ' . $label . ' AND ended_at IS NULL");'
            . ' $db->exec("INSERT INTO carrier_label_placed (label_id, channel_id, order_ref, ticket, placed_actor, placed_at) VALUES (' . $label . ', ' . $this->ex
            . ', \'446\', \'CW-1247\', \'system:other\', NOW(6))");';
        $child = self::childHold(OrderSnapshots::lockName($this->ex, '446'), 1.5, '', [], $code);
        try {
            $e = self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, true, true, $udry['plan_sha256']));
        } finally {
            self::childEnd($child);
        }
        self::assertSame('plan_changed', $e->errorCode);
        self::assertSame('system:other', self::$db->value('SELECT placed_actor FROM carrier_label_placed WHERE label_id = ? AND ended_at IS NULL', [$label]),
            'the replacement placement is NOT ended by the undo');
        self::assertSame(4, (int) self::$db->value("SELECT COUNT(*) FROM carrier_label_placed WHERE ended_at IS NULL AND placed_actor = 'system:cw1247_place_labels'"),
            'nothing written: the other four still live');
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'delivery_label.unplace'"));
        self::$db->exec("UPDATE carrier_label_placed SET ended_at = NOW(6), ended_actor = 'system:other' WHERE ended_at IS NULL");
    }

    /** FC4: the undo works on a carrier account switched off since (proved from the placements); placing still needs it on. */
    public function testAnUndoWorksOnAnAccountSwitchedOff(): void
    {
        $list = $this->list();
        $this->dryThenApply($list);
        self::$db->exec("UPDATE carrier_account SET state = 'off' WHERE id = ?", [$this->acct['account']]);
        try {
            $this->dryThenApply($list, true);
            self::assertSame('held||||shop_unknown', self::labels()['JV000000446GB']);
            self::assertSame('account_off', self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $this->list(), self::TICKET))->errorCode);
        } finally {
            self::$db->exec("UPDATE carrier_account SET state = 'active' WHERE id = ?", [$this->acct['account']]);
        }
    }

    /** FC6: the held shop_unknown balances the owner is shown are inside the plan: another held charge since the dry run = plan_changed. */
    public function testAnotherHeldChargeSinceTheDryRunChangesThePlan(): void
    {
        $list = $this->list();
        $dry = self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET);
        RmFixtures::labels(self::rm(), self::system(), $this->acct['account'], [RmFixtures::label('JV000007777GB', 'TPM24HV', '2026-11-30', '9999', ['channel_code' => 'manual'])],
            'report');
        self::rm()->upload(self::system(), $this->acct['account'], RmBill::page([RmBill::line('2026-11-30', 'TPM', 1, 338, '943')], ['invoice' => '9070000006']));
        self::assertSame($dry['held']['before'] + 338, (int) self::$db->value("SELECT SUM(pence) FROM carrier_allocation WHERE ended_at IS NULL AND dest = 'held' "
            . "AND held_reason = 'shop_unknown'"), 'a held charge of another day: none of the keys');
        $before = $this->state();
        self::assertSame('plan_changed', self::refused(fn () => self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, false, true,
            $dry['plan_sha256']))->errorCode);
        self::assertSame($before, $this->state());
    }

    /** FC8: an undo run again once done makes the pins its write left to make (its labels on a CW parcel, not pinned yet). */
    public function testAnUndoRunAgainMakesItsMissingPins(): void
    {
        $list = $this->list();
        $this->dryThenApply($list);
        $this->order($this->hy, '2975', '2975', '2026-11-07T10:00:00Z', 2, null, ['JV000002975GB' => ['2026-11-12T10:00:00Z', 'TPM24HV']]);
        [$udry] = $this->dryThenApply($list, true);
        $label = $this->list(['JV000002975GB'])[0]['label_id'];
        self::assertSame('wpa:29750', self::$db->value('SELECT cw_parcel_ref FROM carrier_label WHERE id = ?', [$label]), 'pinned by the undo\'s own write');
        self::$db->exec('UPDATE carrier_label SET cw_channel_id = NULL, cw_order_ref = NULL, cw_parcel_ref = NULL WHERE id = ?', [$label]); // its pin never made
        $r = self::rm()->placeLabels(self::system(), $this->acct['account'], $list, self::TICKET, true, true, $udry['plan_sha256']);
        self::assertSame(['same', 1], [$r['result'], $r['pinned']]);
        self::assertSame('wpa:29750', self::$db->value('SELECT cw_parcel_ref FROM carrier_label WHERE id = ?', [$label]), 'pinned now');
    }

    // ---- what the plan follows -------------------------------------------------------------------------------------------------------------------

    public function testAPinComesFirstAndOnlyAMoneyChannelsOrderCWHoldsIsFollowed(): void
    {
        $list = $this->list(['JV000002975GB']);
        $label = $list[0]['label_id'];
        $labels = [$label => ['id' => $label, 'tracking_no' => 'JV000002975GB', 'reference' => '2975', 'channel_code' => 'manual', 'manifest_day' => '2026-11-12']];
        $account = \CW\Profit\CarrierSettings::account(self::$db, $this->acct['account']);
        $placed = fn (): array => LabelDestinations::placed(self::$db, $this->acct['account'], $labels, \CW\ChannelKind::moneyIds(self::$db));
        $place = static function (int $ch, string $ref) use ($label): void {
            self::$db->exec("INSERT INTO carrier_label_placed (label_id, channel_id, order_ref, ticket, placed_actor, placed_at) VALUES (?, ?, ?, 'CW-1247', 'system:t', NOW(6))",
                [$label, $ch, $ref]);
        };
        $end = static function () use ($label): void {
            self::$db->exec("UPDATE carrier_label_placed SET ended_at = NOW(6), ended_actor = 'system:t' WHERE label_id = ? AND ended_at IS NULL", [$label]);
        };
        $place($this->hy, '2975');
        self::assertSame([$label], array_keys($placed()));
        $v = [];
        self::assertSame(['dest' => 'order', 'channel_id' => $this->hy, 'order_ref' => '2975', 'parcel_ref' => null, 'party_id' => null, 'held_reason' => null],
            LabelDestinations::resolve(self::$db, $account, $labels, [], $v, $placed())[$label]);
        self::assertSame(["{$this->hy}|2975"], array_keys($v), 'the order\'s snapshot guards the write (DL68)');
        $pin = ['dest' => 'order', 'channel_id' => $this->vpg, 'order_ref' => '1001', 'parcel_ref' => 'odl:10010', 'party_id' => null, 'held_reason' => null];
        self::assertSame($pin, LabelDestinations::resolve(self::$db, $account, $labels, [$label => $pin], $v, $placed())[$label], 'a pin comes first');
        // a placement on an order CW does not hold, or on a website's: not followed (the rules: held)
        $end();
        $place($this->hy, '99999');
        self::assertSame([], $placed(), 'its order is not in CW');
        self::assertSame('held', LabelDestinations::resolve(self::$db, $account, $labels, [], $v, $placed())[$label]['dest']);
        $end();
        $place($this->vpg, '1001');
        self::assertSame([], $placed(), 'a website\'s order: no money channel');
        $end();
        $place($this->hy, '2975');
        self::assertNotSame([], $placed());
        self::assertSame([], LabelDestinations::placed(self::$db, $this->acct['account'], $labels, []), 'no money channel on: not even read');
        $end();
        // at most one live placement a label (0100's unique live key)
        $place($this->hy, '2975');
        try {
            $place($this->hy, '2975');
            self::fail('a second live placement of a label');
        } catch (\PDOException $e) {
            self::assertSame(1062, \CW\Db::driverCode($e));
        }
        $end();
    }

    public function testTheWriteReadsThePlacementsAgainUnderItsGuards(): void
    {
        $label = $this->list(['JV000002975GB'])[0]['label_id'];
        self::$db->exec("INSERT INTO carrier_label_placed (label_id, channel_id, order_ref, ticket, placed_actor, placed_at) VALUES (?, ?, '2975', 'CW-1247', 'system:t', NOW(6))",
            [$label, $this->hy]);
        self::rm()->replan(self::system(), null, 3650);
        self::assertSame("order|{$this->hy}|2975||", self::labels()['JV000002975GB'], 'the nightly follows a placement');
        $account = \CW\Profit\CarrierSettings::account(self::$db, $this->acct['account']);
        $ctx = (new \ReflectionMethod(RoyalMailBills::class, 'ctx'))->invoke(null, self::$db, $account);
        $s = (new \ReflectionMethod(RoyalMailBills::class, 'scope'))->invoke(null, self::$db, $account, $ctx, ['F|2026-11-12|TPM'], [], [], null);
        self::assertSame("order|{$this->hy}|2975", $s['dests'][$label]['dest'] . '|' . $s['dests'][$label]['channel_id'] . '|' . $s['dests'][$label]['order_ref']);
        self::assertTrue(($s['verify'])(self::$db), 'nothing changed: the plan stands');
        self::$db->exec("UPDATE carrier_label_placed SET ended_at = NOW(6), ended_actor = 'system:t' WHERE label_id = ?", [$label]);
        self::assertFalse(($s['verify'])(self::$db), 'the placement ended since the plan: the plan is old (made again)');
        self::rm()->replan(self::system(), null, 3650);
        self::assertSame('held||||shop_unknown', self::labels()['JV000002975GB'], 'no placement: the rules again');
    }

    /** R8: a plan reads the account's placements in ONE statement (its verify once more), no money read of its own; nothing while no money is on. */
    public function testAPlanReadsThePlacementsOnceAndNothingWhenNoMoneyIsOn(): void
    {
        $account = \CW\Profit\CarrierSettings::account(self::$db, $this->acct['account']);
        $rec = TestDb::connect();
        $rec->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class, []]);
        $ctx = (new \ReflectionMethod(RoyalMailBills::class, 'ctx'))->invoke(null, $rec, $account);
        $scope = new \ReflectionMethod(RoyalMailBills::class, 'scope');
        $keys = ['F|2026-11-12|TPM', 'F|2026-11-20|TPM', 'F|2026-11-24|TPM', 'F|2026-12-02|TPL'];
        $count = static function (string $needle): int {
            return count(array_filter(RecordingStatement::$sql, static fn (string $q): bool => str_contains($q, $needle)));
        };
        $scope->invoke(null, $rec, $account, $ctx, $keys, [], [], null); // the first plan of a connection also asks whether 0100's table is there (once)
        RecordingStatement::$sql = [];
        $s = $scope->invoke(null, $rec, $account, $ctx, $keys, [], [], null);
        self::assertSame(1, $count('carrier_label_placed'), 'one placement read for the whole plan');
        $moneyOn = $count('profit.money_from_');
        RecordingStatement::$sql = [];
        ($s['verify'])($rec);
        self::assertSame(1, $count('carrier_label_placed'), 'and one more in its verify');
        $this->setting('profit.money_from_eluxsalt', '');
        $this->setting('profit.money_from_hayativapes', '');
        RecordingStatement::$sql = [];
        $scope->invoke(null, $rec, $account, $ctx, $keys, [], [], null);
        self::assertSame(0, $count('carrier_label_placed'), 'no money channel on: no placement read');
        self::assertSame($moneyOn, $count('profit.money_from_'), 'the placements add no money read of their own');
        $this->setting('profit.money_from_eluxsalt', '2026-11-01');
        $this->setting('profit.money_from_hayativapes', '2026-11-01');
    }
}
