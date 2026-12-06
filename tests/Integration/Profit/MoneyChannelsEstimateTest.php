<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Profit\DeliveryEstimates;
use CW\Profit\DeliveryViews;
use CW\Tests\Support\EstTestCase;
use CW\Tests\Support\RmBill;
use CW\Tests\Support\RmFixtures;

/**
 * CW-1230 round 2 (the builder's own report, b and c; docs/decisions.md MC10): a money channel's order whose Royal Mail label went on it by its
 * REFERENCE (no CW parcel of the label's tracking number) and that has a parcel of another tracking number: the delivery estimate never counts
 * that parcel as well (a Woo parcel is never estimated), the order's page lists the reference's label at the ORDER's level and a parcel keeps its
 * "not billed yet" until a label of its own is billed (round 3, A3-L2). Made-up rows only.
 */
final class MoneyChannelsEstimateTest extends EstTestCase
{
    private ?string $savedFrom = null;

    protected function tearDown(): void
    {
        if ($this->savedFrom !== null) {
            self::$db->exec("UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = 'profit.money_from_hayativapes'", [$this->savedFrom]);
        }
        parent::tearDown();
    }

    public function testAnOrderWithAReferencesLabelIsNotEstimatedAgainAndItsPageListsTheLabel(): void
    {
        $hy = (int) $this->site('hayativapes', 'shadow')->channelId;
        self::$db->exec("UPDATE channel SET kind = 'orders_only', name = 'Hayati Vapes' WHERE id = ?", [$hy]);
        $this->savedFrom = (string) self::$db->value("SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = 'profit.money_from_hayativapes'");
        self::$db->exec("UPDATE app_setting SET value_json = JSON_QUOTE('2026-11-01') WHERE setting_key = 'profit.money_from_hayativapes'");
        self::$db->exec("UPDATE delivery_party SET channel_id = ?, channel_from = '2026-11-01' WHERE id = ?", [$hy, $this->rmFix['hayati']]);
        // the rate's basis: a Vape and Go parcel billed; Hayati's order 5009: a parcel of one number, its label made with another (its reference)
        self::rmOrder($this->vpg, '1', '3000001', '2026-11-24', 'JV000000001GB');
        self::order($hy, '5009', '5009', '2026-11-24', [['wpa:1', 'JV000000501GB', 'royal_mail', '2026-11-24 10:00:00']]);
        self::$db->exec("UPDATE sale_order SET placed_at = '2026-11-24 08:00:00' WHERE channel_id = ?", [$hy]);
        // and 5010: a parcel and no label of any kind (estimated as ever)
        self::order($hy, '5010', '5010', '2026-11-24', [['wpa:2', 'JV000000503GB', 'royal_mail', '2026-11-24 10:00:00']]);
        self::$db->exec("UPDATE sale_order SET placed_at = '2026-11-24 08:00:00' WHERE channel_id = ?", [$hy]);
        $this->labels([RmFixtures::label('JV000000001GB', 'TPL48HV', '2026-11-24', '3000001'),
            RmFixtures::label('JV000000502GB', 'TPL48HV', '2026-11-24', '#5009', ['channel_code' => 'woocommerce'])]);
        $this->rmBill([RmBill::line('2026-11-24', 'TPL', 2, 2 * 254, '943')], '9070000101', 'Nov 26, 2026');
        self::assertSame(['order', null], array_values((array) self::$db->one("SELECT a.dest, a.parcel_ref FROM carrier_allocation a JOIN carrier_label l ON l.id = a.label_id "
            . "WHERE l.tracking_no = 'JV000000502GB' AND a.ended_at IS NULL AND a.kind = 'label'")), 'the label went on 5009 by its reference');
        // the estimate reads only the shops' dispatch parcels (odl:): a Woo parcel (wpa:) is never estimated, so the label on the order is counted once
        // (the round-1 report's risk b does not arise today); the order page's own test says the parcel has its base charge (the order's label)
        $ev = self::ev();
        self::assertSame(['not read', 'not read'], [self::st($ev, $hy, '5009', 'wpa:1'), self::st($ev, $hy, '5010', 'wpa:2')]);
        // round 3 (A3-L2): a reference's charge stays at the order's level: a parcel's base charge is only its OWN evidence
        self::assertSame([false, false], [DeliveryEstimates::hasBase(self::$db, $hy, '5009', 'wpa:1', 'royal_mail'),
            DeliveryEstimates::hasBase(self::$db, $hy, '5010', 'wpa:2', 'royal_mail')]);
        // the order's page: the reference's label listed (it has no parcel row of its own), the parcel not "not billed yet"
        $parcels = self::$db->all('SELECT * FROM sale_parcel WHERE channel_id = ? AND order_ref = ?', [$hy, '5009']);
        $d = DeliveryViews::order(self::$db, $hy, '5009', $parcels, []);
        self::assertSame([254, ['9070000101']], [$d['by_reference']['pence'] ?? null, $d['by_reference']['bills'] ?? null]);
        self::assertSame([254, 1, true], [$d['cost'], $d['not_billed'], $d['parcels'][0]['not_billed']],
            'A3-L2: the reference\'s label is listed at the order\'s level; the parcel keeps its own "not billed yet" (no label of its own)');
        $d10 = DeliveryViews::order(self::$db, $hy, '5010', self::$db->all('SELECT * FROM sale_parcel WHERE channel_id = ? AND order_ref = ?', [$hy, '5010']), []);
        self::assertSame([null, 1, true], [$d10['by_reference'], $d10['not_billed'], $d10['parcels'][0]['not_billed']], 'no label at all: not billed yet, as ever');
    }
}
