<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Profit\DeliveryBills;
use CW\Profit\Parcel2Go;
use CW\Tests\Support\P2gFixtures;
use CW\Tests\Support\P2gTestCase;
use CW\Tests\Support\TestDb;

/**
 * DL92, the final Astra review (Medium): a Parcel2Go label whose price meets CW's OWN lock held elsewhere (the delivery bills' lock while a Royal
 * Mail bill is stored with a long hold) stays due with its tries as they were: CW being busy is never a try of Parcel2Go's price, so it never
 * becomes refused (the pulls bring back only Parcel2Go's own refusals); a later pull prices it.
 */
final class Parcel2GoLocalBusyTest extends P2gTestCase
{
    private int $wait = DeliveryBills::LOCK_WAIT_SEC;

    protected function p2g(): Parcel2Go
    {
        $now = $this->clockAt;
        return new Parcel2Go(self::$db, static fn (): \DateTimeImmutable => new \DateTimeImmutable($now, new \DateTimeZone('UTC')), $this->wait);
    }

    public function testALabelThatMeetsCwsOwnLockStaysDueWithItsTries(): void
    {
        $this->on();
        self::order($this->vpg, '1570101', '2026-11-23T09:00:00Z', ['H00TST0000000101' => '2026-11-24T09:30:00Z']);
        $line = P2gFixtures::apiLine(150000101, 95000101, '2026-11-24T10:00:00Z');
        $text = P2gFixtures::invoiceText(95000101, '24/11/2026', [[150000101, 'Evri Europe Standard Parcelshop', 1, 1132, 0]]);
        $tracking = [150000101 => ['H00TST0000000101']];
        $this->clockAt = '2026-11-24 12:00:00';
        $this->pull([$line], [], $tracking); // its invoice not there yet: due, one try
        self::assertSame(['due', 1], [self::p2gLine(150000101)['price_state'], (int) self::p2gLine(150000101)['price_tries']]);
        // its sixth try failed too: the next one is its last before refused
        self::$db->exec('UPDATE p2g_line SET price_tries = 6, next_try_at = NULL WHERE order_line_id = 150000101');

        // CW's delivery lock held elsewhere (a Royal Mail bill being stored): the invoice is read, its store is busy
        $other = TestDb::connect();
        self::assertSame(1, (int) $other->value('SELECT GET_LOCK(?, 0)', ['cw_delivery_bills:' . (string) self::$db->value('SELECT DATABASE()')]));
        $this->wait = 1;
        try {
            [$r] = $this->pull([$line], [95000101 => $text], $tracking);
        } finally {
            $other->value('SELECT RELEASE_ALL_LOCKS()');
        }
        $l = self::p2gLine(150000101);
        self::assertSame(['due', 6, 'busy'], [$l['price_state'], (int) $l['price_tries'], $l['refuse_code']], 'never refused for CW being busy; its tries as they were');
        self::assertSame([0, 0], [$r['refused'], $r['priced']]);
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM carrier_invoice WHERE carrier = 'parcel2go'"), 'nothing stored');

        // a later pull prices it
        $this->wait = DeliveryBills::LOCK_WAIT_SEC;
        $this->clockAt = '2026-11-24 12:20:00';
        [$r] = $this->pull([$line], [95000101 => $text], $tracking);
        self::assertSame([1, 'priced'], [$r['priced'], self::p2gLine(150000101)['price_state']]);
        self::assertSame(1132, DeliveryBills::orderCost(self::$db, $this->vpg, '1570101'));
        $this->assertClean();
    }
}
