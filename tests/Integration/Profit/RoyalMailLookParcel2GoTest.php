<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Caller;
use CW\Profit\RoyalMailBills;
use CW\Profit\RoyalMailLook;
use CW\Profit\RoyalMailViews;
use CW\Tests\Support\P2gFixtures;
use CW\Tests\Support\P2gTestCase;
use CW\Tests\Support\RmBill;
use CW\Tests\Support\RmFixtures;

/**
 * CW-1246 (the owner, 10 Dec 2026: "Yes, build it", after "check it first. Is it the right thing to do?"): a CW parcel sent through Parcel2Go
 * (staff typed its Royal Mail-shape number into the shop by hand) is in no Click & Drop report of a Royal Mail account. When Parcel2Go's bill
 * already has its price on that same order, it is NOT listed as "in no report" on the Royal Mail "needs a look" list; the list says how many it
 * leaves out. A Parcel2Go label whose money is on no order (two CW parcels with its number), and one whose Parcel2Go bill is undone, stay listed.
 */
final class RoyalMailLookParcel2GoTest extends P2gTestCase
{
    private const RM = 'Royal Mail Tracked 48 Small Parcel';
    private const DAY = '2026-11-20';

    private int $rmAccount;

    protected function setUp(): void
    {
        parent::setUp();
        // the Royal Mail account of Vape and Go and Electrofag, its days covered by a report (none of these parcels is in it)
        $this->rmAccount = RmFixtures::account(self::$db, $this->vpg, $this->ef, 'active', RmFixtures::ACCOUNT, true)['account'];
    }

    /** Parcel2Go's run with these labels: P2G number => [basket, tracking number, pence]; every label paid on DAY at 09:00. */
    private function p2gLabels(array $labels): void
    {
        $lines = [];
        $invoices = [];
        $tracking = [];
        foreach ($labels as $olid => [$tx, $t, $pence]) {
            $lines[] = P2gFixtures::apiLine($olid, $tx, self::DAY . 'T09:00:00Z', 1, 'OrderProcess', self::RM);
            $invoices[$tx] = P2gFixtures::invoiceText($tx, '20/11/2026', [[$olid, self::RM, 1, $pence, intdiv($pence, 5)]]);
            $tracking[$olid] = [$t];
        }
        $this->pull($lines, $invoices, $tracking);
    }

    /** @return list<string> the "in no report" parcels of DAY (their numbers), and how many Parcel2Go parcels the list leaves out */
    private function missing(?int &$left = null): array
    {
        return array_column(array_values(array_filter(RoyalMailLook::forDays(self::$db, $this->rmAccount, [self::DAY], [], [], false, $left),
            static fn (array $i): bool => $i['kind'] === 'parcel_missing')), 'tracking_no');
    }

    private function threeParcels(): void
    {
        self::order($this->vpg, '1570401', '2026-11-19T09:00:00Z', ['YD000000401GB' => self::DAY . 'T10:00:00Z']); // sent through Parcel2Go
        self::order($this->vpg, '1570402', '2026-11-19T09:00:00Z', ['YD000000402GB' => self::DAY . 'T10:05:00Z']); // in no report, not Parcel2Go
        // one Parcel2Go number on two CW orders: Parcel2Go's money is on no order ("two CW parcels have this tracking number")
        self::order($this->vpg, '1570403', '2026-11-19T09:00:00Z', ['YD000000403GB' => self::DAY . 'T10:10:00Z']);
        self::order($this->vpg, '1570404', '2026-11-19T09:00:00Z', ['YD000000403GB' => self::DAY . 'T10:15:00Z']);
    }

    public function testAParcelWhoseParcel2GoPriceIsOnItsOrderIsLeftOffAndCounted(): void
    {
        $this->threeParcels();
        self::assertSame(['YD000000401GB', 'YD000000402GB', 'YD000000403GB', 'YD000000403GB'], $this->missing(),
            'before Parcel2Go\'s bill: all four CW parcels are in no report');
        $this->on();
        $this->clockAt = '2026-11-25 12:00:00';
        $this->p2gLabels([150000401 => [96000401, 'YD000000401GB', 319], 150000403 => [96000403, 'YD000000403GB', 313]]);
        self::assertSame(['order|vpg|label' => 319, 'shop|vpg|two_parcels' => 313], $this->where(), 'Parcel2Go: 401 on its order; 403 on two orders: the main shop');
        $left = -1;
        self::assertSame(['YD000000402GB', 'YD000000403GB', 'YD000000403GB'], $this->missing($left),
            '401 (Parcel2Go\'s price on its order) is left off; 402 and both 403s (Parcel2Go money on no order) stay');
        self::assertSame(1, $left, 'one parcel left off, counted');
        $this->assertClean();
    }

    /** @return list<string> the "in no report" parcels of DAY by their order */
    private function missingOrders(?int &$left = null): array
    {
        return array_column(array_values(array_filter(RoyalMailLook::forDays(self::$db, $this->rmAccount, [self::DAY], [], [], false, $left),
            static fn (array $i): bool => $i['kind'] === 'parcel_missing')), 'order_ref');
    }

    public function testAnExtraPaymentAloneDoesNotLeaveAParcelOff(): void
    {
        // the Codex final review M1: the label's own basket cannot be read (its price is on no order), a later basket's Extra Payment of it is on
        // its parcel: Parcel2Go's PRICE is not on the order, so the parcel stays listed
        self::order($this->vpg, '1570401', '2026-11-19T09:00:00Z', ['YD000000401GB' => self::DAY . 'T10:00:00Z']);
        $this->on();
        $this->clockAt = '2026-11-21 12:00:00';
        $this->pull([P2gFixtures::apiLine(150000401, 96000401, self::DAY . 'T09:00:00Z', 1, 'OrderProcess', self::RM)], [], [150000401 => ['YD000000401GB']]);
        $this->clockAt = '2026-11-23 12:00:00';
        $this->pull([P2gFixtures::apiLine(150000410, 96000410, '2026-11-22T09:00:00Z', 1, 'OrderProcess', self::RM),
            P2gFixtures::apiLine(150000401, 96000401, self::DAY . 'T09:00:00Z', 1, 'OrderProcess', self::RM)],
            [96000410 => P2gFixtures::invoiceText(96000410, '22/11/2026', [[150000401, 'Extra Payment', 1, 293, 0], [150000410, self::RM, 1, 319, 64]])],
            [150000410 => ['YD000000410GB']]);
        self::assertSame(293, (int) self::$db->value("SELECT COALESCE(SUM(a.pence), 0) FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id "
            . "AND i.status = 'live' AND i.carrier = 'parcel2go' WHERE a.ended_at IS NULL AND a.dest = 'order' AND a.order_ref = '1570401'"),
            'only the Extra Payment is on its order');
        $left = -1;
        self::assertSame(['YD000000401GB'], $this->missing($left), 'its price is on no order: listed');
        self::assertSame(0, $left);
    }

    public function testAParcelAnotherCarrierAccountAlsoCostsStaysListed(): void
    {
        // the Codex final review M2: Parcel2Go priced the parcel, then ANOTHER Royal Mail account's report and bill put a price on it too: it
        // is costed twice, so it stays on this account's list
        self::order($this->vpg, '1570401', '2026-11-19T09:00:00Z', ['YD000000401GB' => self::DAY . 'T10:00:00Z']);
        $this->on();
        $this->clockAt = '2026-11-25 12:00:00';
        $this->p2gLabels([150000401 => [96000401, 'YD000000401GB', 319]]);
        $left = -1;
        self::assertSame([], $this->missing($left));
        self::assertSame(1, $left);
        $other = RmFixtures::account(self::$db, $this->vpg, null, 'active', '0739190000', true)['account'];
        $rm = new RoyalMailBills(self::$db);
        RmFixtures::report($rm, Caller::system('rm_test'), $other, [RmFixtures::label('YD000000401GB', 'TPL48HV', self::DAY, '1570401')], self::DAY, self::DAY);
        $rm->upload(Caller::system('rm_test'), $other, RmBill::page([RmBill::line(self::DAY, 'TPL', 1, 254, '943')], ['invoice' => '9070002246',
            'date' => 'Nov 23, 2026', 'account' => '0739190000']));
        self::assertSame(254, (int) self::$db->value("SELECT COALESCE(SUM(a.pence), 0) FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id "
            . "AND i.status = 'live' AND i.carrier = 'royal_mail' WHERE a.ended_at IS NULL AND a.dest = 'order' AND a.order_ref = '1570401'"),
            'the other account\'s price is on the same parcel');
        self::assertSame(['YD000000401GB'], $this->missing($left), 'costed twice: listed');
        self::assertSame(0, $left);
    }

    public function testASecondParcelWithTheSameNumberAfterThePinStaysListed(): void
    {
        // the Codex final review L4: Parcel2Go's price is pinned to the first parcel; a second CW parcel typed later with the same number is
        // not left off by the number alone
        self::order($this->vpg, '1570401', '2026-11-19T09:00:00Z', ['YD000000401GB' => self::DAY . 'T10:00:00Z']);
        $this->on();
        $this->clockAt = '2026-11-25 12:00:00';
        $this->p2gLabels([150000401 => [96000401, 'YD000000401GB', 319]]);
        self::order($this->vpg, '1570405', '2026-11-19T09:00:00Z', ['YD000000401GB' => self::DAY . 'T11:00:00Z']);
        $left = -1;
        self::assertSame(['1570405'], $this->missingOrders($left), 'the second parcel is listed, the first left off');
        self::assertSame(1, $left);
    }

    public function testAParcelIsListedAgainWhenItsParcel2GoBillIsUndone(): void
    {
        $this->threeParcels();
        $this->on();
        $this->clockAt = '2026-11-25 12:00:00';
        $this->p2gLabels([150000401 => [96000401, 'YD000000401GB', 319]]);
        $left = -1;
        self::assertNotContains('YD000000401GB', $this->missing($left));
        self::assertSame(1, $left);
        $this->p2g()->switchOff(self::sys(), 'p2g_vapeandgo');
        $this->p2g()->undoAll(self::sys(), 'p2g_vapeandgo');
        self::assertSame([], $this->where(), 'no live Parcel2Go money');
        self::assertSame('YD000000401GB', (string) self::$db->value('SELECT tracking_no FROM p2g_parcel WHERE order_line_id = 150000401'), 'its number stays known');
        self::assertSame(['YD000000401GB', 'YD000000402GB', 'YD000000403GB', 'YD000000403GB'], $this->missing($left), 'its price is on no order any more: listed again');
        self::assertSame(0, $left);
        $this->assertClean();
    }

    public function testTheAccountListTheBillPageAndTheBillCheckCountTheParcelsLeftOff(): void
    {
        $this->threeParcels();
        $this->on();
        $this->clockAt = '2026-11-25 12:00:00';
        $this->p2gLabels([150000401 => [96000401, 'YD000000401GB', 319]]);
        $now = new \DateTimeImmutable('2026-11-25 12:00:00', new \DateTimeZone('UTC'));
        // the account's list (Profit > Delivery bills' count and the health alert's days)
        $left = -1;
        $recent = RoyalMailLook::recent(self::$db, $this->rmAccount, $now, RoyalMailBills::REPLAN_DAYS, false, $left);
        self::assertSame(['YD000000402GB', 'YD000000403GB', 'YD000000403GB'], array_column(array_values(array_filter($recent,
            static fn (array $i): bool => $i['kind'] === 'parcel_missing')), 'tracking_no'));
        self::assertSame(1, $left);
        $red = -1;
        RoyalMailLook::recent(self::$db, $this->rmAccount, $now, RoyalMailBills::REPLAN_DAYS, true, $red);
        self::assertSame(0, $red, 'the health alert reads no parcel: nothing counted');
        $views = new RoyalMailViews(self::$db, static fn (): \DateTimeImmutable => $now);
        self::assertSame(3, (int) array_column($views->accounts(), 'look', 'account_no')[RmFixtures::ACCOUNT], 'the account\'s count leaves the Parcel2Go parcel off');
        // a bill of the day checked (by a person) and stored: its page's list says one was left off
        $rm = new RoyalMailBills(self::$db);
        $person = Caller::staff(self::$db->insert("INSERT INTO staff_user (username, email, display_name, password_hash) VALUES ('rm1246', 'rm1246@example.com', 'Staff rm1246', 'x')"));
        self::$db->exec("INSERT INTO staff_role (staff_user_id, role) VALUES (?, 'delivery_bills')", [$person->staffUserId]);
        $page = RmBill::page([RmBill::line(self::DAY, 'TPL', 3, 762, '943')], ['invoice' => '9070001246', 'date' => 'Nov 23, 2026']);
        $c = $rm->check($person, $this->rmAccount, $page);
        self::assertSame(1, $c['preview']['look_p2g'], 'the bill check counts it');
        $id = (int) $rm->upload(Caller::system('rm_test'), $this->rmAccount, $page)['invoice_id'];
        $bill = $views->bill($id);
        self::assertSame(1, $bill['look_p2g'], 'the bill page counts it');
        self::assertNotContains('YD000000401GB', array_column($bill['look'], 'tracking_no'));
        $this->assertClean();
    }
}
