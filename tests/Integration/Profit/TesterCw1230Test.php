<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Caller;
use CW\CwException;
use CW\Profit\DeliveryBills;
use CW\Profit\MoneyFees;
use CW\Profit\OrderSnapshots;
use CW\Profit\PartyLink;
use CW\Profit\ProfitDays;
use CW\Profit\ProfitViews;
use CW\Profit\RoyalMailBills;
use CW\Tests\Support\ApiKernelTestCase;
use CW\Tests\Support\RmBill;
use CW\Tests\Support\RmFixtures;

/**
 * CW-1230 INDEPENDENT TESTER (not the builders'): adversarial checks of the money channels at ad26c647. Made-up rows only.
 *   scripts/remote.sh cw1230t1 vendor/bin/phpunit --filter TesterCw1230Test
 */
final class TesterCw1230Test extends ApiKernelTestCase
{
    private const RUN = 'cw1230-tester-hold';
    /** @var array<string, ?string> */
    private array $restore = [];

    protected function tearDown(): void
    {
        self::$db->exec("UPDATE app_setting SET value_json = JSON_QUOTE('') WHERE setting_key = ?", [RoyalMailBills::HOLD_SETTING]);
        foreach ($this->restore as $key => $json) {
            if ($json === null) {
                self::$db->exec('DELETE FROM app_setting WHERE setting_key = ?', [$key]);
            } else {
                self::$db->exec('UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = ?', [$json, $key]);
            }
        }
        $this->restore = [];
        parent::tearDown();
    }

    private function setting(string $key, string $value): void
    {
        if (!array_key_exists($key, $this->restore)) {
            $old = self::$db->value('SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = ?', [$key]);
            $this->restore[$key] = $old === null ? null : (string) $old;
        }
        self::$db->exec("INSERT INTO app_setting (setting_key, value_type, value_json, provisional, decision, description) VALUES (?, 'string', JSON_QUOTE(?), 0, 'T', 'test') "
            . 'ON DUPLICATE KEY UPDATE value_json = JSON_QUOTE(?)', [$key, $value, $value]);
    }

    private static function sys(): Caller
    {
        return Caller::system('cw1230_tester');
    }

    private static function code(callable $fn): string
    {
        try {
            $fn();
        } catch (CwException $e) {
            return $e->errorCode;
        }
        return 'none';
    }

    /** @return array<string, string> */
    private static function row(string $sql, array $p): array
    {
        return array_map(static fn ($v): string => (string) $v, (array) self::$db->one($sql, $p));
    }

    // ---- 3. money: the task-3 Hayati order through the API, to the penny ----------------------------------------------------------------

    /** The connector's own body for the task-3 order (printed from woo_money.php de116630, tests/woo/pure_money_tester_test.php tt_task3), codes CW-9003xx. */
    private static function task3Body(): array
    {
        $json = '{"v":1,"version":1764410000000,"order_no":"4401","status":"completed","placed_at":"2026-11-29T10:15:00Z","paid_at":"2026-11-29T10:16:02Z","gateway":"paypal",'
            . '"currency":"GBP","parent_ref":null,"sub_of":null,"lines":[{"line_id":"911001","variant_id":"CW-900301","qty":1,"price_inc":500,"discount_inc":60,"cancelled":false,'
            . '"refund_inc":0,"free":false},{"line_id":"911002","variant_id":"CW-900301","qty":1,"price_inc":500,"discount_inc":60,"cancelled":false,"refund_inc":0,"free":false},'
            . '{"line_id":"911003","variant_id":"CW-900301","qty":1,"price_inc":500,"discount_inc":59,"cancelled":false,"refund_inc":441,"free":false},{"line_id":"912001",'
            . '"variant_id":"CW-900302","qty":1,"price_inc":500,"discount_inc":59,"cancelled":false,"refund_inc":0,"free":false},{"line_id":"912002","variant_id":"CW-900302",'
            . '"qty":1,"price_inc":499,"discount_inc":59,"cancelled":false,"refund_inc":0,"free":false}],"delivery":{"method_id":null,"method":"Royal Mail Tracked 48",'
            . '"charged_inc":399,"refund_inc":0},"order_refund_inc":50,"grand_inc":2601,"payment_fee_pence":121,"parcels":[]}';
        return json_decode($json, true, 32, JSON_THROW_ON_ERROR);
    }

    private static function price(int $sku, int $e4): void
    {
        $at = '2026-10-01 00:00:00';
        self::$db->exec("INSERT INTO item_cost (sku_id, unit_cost_e4, start_source, started_at, updated_at) VALUES (?, ?, 'erp_bin', ?, ?) AS n "
            . 'ON DUPLICATE KEY UPDATE unit_cost_e4 = n.unit_cost_e4', [$sku, $e4, $at, $at]);
        self::$db->exec('INSERT INTO item_cost_event (sku_id, at, source_at, kind, source_key, new_cost_e4) VALUES (?, ?, ?, ?, ?, ?)',
            [$sku, $at, $at, 'start', 'start:' . $sku . ':' . bin2hex(random_bytes(4)), $e4]);
        self::$db->exec("INSERT INTO profit_job (job, mark_at) VALUES ('item_cost', '2030-01-01') AS n ON DUPLICATE KEY UPDATE mark_at = n.mark_at");
    }

    public function testTask3HayatiOrderThroughTheApiToThePenny(): void
    {
        [$hy, $key] = $this->apiSite('hayativapes', 'shadow');
        $ch = (int) $hy->channelId;
        self::$db->exec("UPDATE channel SET kind = 'orders_only', name = 'Hayati Vapes' WHERE id = ?", [$ch]);
        [$ex, $exKey] = $this->apiSite('eluxsalt', 'shadow');
        self::$db->exec("UPDATE channel SET kind = 'orders_only', name = 'Elux Salt' WHERE id = ?", [(int) $ex->channelId]);
        $a = $this->item('legacy');
        $b = $this->item('legacy');
        self::$db->exec("UPDATE sku SET code = 'CW-900301' WHERE id = ?", [$a]);
        self::$db->exec("UPDATE sku SET code = 'CW-900302' WHERE id = ?", [$b]);
        self::price($a, 20000); // 2.00 a unit
        self::price($b, 15000); // 1.50 a unit
        $body = self::task3Body();
        // switch OFF: the base's answers (403 at the kernel, 422 in the service)
        self::envelope($this->call('PUT', '/v1/orders/4401/snapshot', $key, $body), 403, 'not_for_this_channel');
        self::assertSame('orders_only_channel', self::code(static fn () => (new OrderSnapshots(self::$db))->accept($ch, '4401', $body, 'api', true)));
        $this->setting('profit.money_from_hayativapes', '2026-11-01');
        self::assertSame(['result' => 'stored', 'version' => 1764410000000], self::data($this->call('PUT', '/v1/orders/4401/snapshot', $key, $body)));
        self::envelope($this->call('PUT', '/v1/orders/4401/snapshot', $exKey, $body), 403, 'not_for_this_channel'); // Elux stays off
        self::assertSame(1, (new OrderSnapshots(self::$db))->applyQueued()['applied']);
        // sale_order: inc figures as sent; ex VAT at 20%: lines 440,440,0,441,440 -> 367+367+0+368+367 = 1469; order refund 50 within the lines:
        // 1469 x 50 / 1761 = 41.7 -> 42; sale_ex 1469 - 42 = 1427; delivery 399 / 1.2 = 332.5 -> 333; fee 121 (the shop's own)
        $o = self::row('SELECT units, goods_inc, discount_inc, line_refund_inc, order_refund_inc, order_refund_ex, sale_inc, sale_ex, delivery_charged_inc, delivery_ex, '
            . 'grand_inc, cost, pay_fee, pay_fee_est, COALESCE(pay_fee_rate_e4, -1) AS r, pay_fee_unknown, day FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$ch, '4401']);
        self::assertSame(['units' => '5', 'goods_inc' => '2499', 'discount_inc' => '297', 'line_refund_inc' => '441', 'order_refund_inc' => '50', 'order_refund_ex' => '42',
            'sale_inc' => '1711', 'sale_ex' => '1427', 'delivery_charged_inc' => '399', 'delivery_ex' => '333', 'grand_inc' => '2601', 'cost' => '900', 'pay_fee' => '121',
            'pay_fee_est' => '0', 'r' => '-1', 'pay_fee_unknown' => '0', 'day' => '2026-11-29'], $o);
        $lines = self::$db->all('SELECT line_id, sku_id, sale_inc, sale_ex, cost FROM sale_line WHERE channel_id = ? ORDER BY line_id', [$ch]);
        self::assertSame([['911001', $a, 440, 367, 200], ['911002', $a, 440, 367, 200], ['911003', $a, 0, 0, 200], ['912001', $b, 441, 368, 150], ['912002', $b, 440, 367, 150]],
            array_map(static fn (array $r): array => [(string) $r['line_id'], (int) $r['sku_id'], (int) $r['sale_inc'], (int) $r['sale_ex'], (int) $r['cost']], $lines));
        $d = self::row('SELECT orders, units, sale_ex, order_refund_ex, cost, delivery_ex, gp_fee, gp_fee_est FROM profit_day WHERE channel_id = ? AND day = ?', [$ch, '2026-11-29']);
        self::assertSame(['orders' => '1', 'units' => '5', 'sale_ex' => '1469', 'order_refund_ex' => '42', 'cost' => '900', 'delivery_ex' => '333', 'gp_fee' => '121',
            'gp_fee_est' => '0'], $d);
        self::assertSame([], array_values(array_filter(ProfitDays::differences(self::$db, $ch, '2026-11-29'), static fn (string $l): bool => !str_contains($l, 'row of zeros'))));
        self::assertSame(['state' => 'actual', 'fee' => 121, 'base' => 2601, 'rate' => null, 'month' => null], (new ProfitViews(self::$db))->order($ch, '4401')['gp']);
        // A3-L1: a fee the shop reported as 0 is a known 0 (a line of 0.00), never "not known" and never no line
        $zero = ['order_no' => '4402', 'payment_fee_pence' => 0, 'lines' => array_map(static fn (array $l): array => ['line_id' => '8' . $l['line_id']] + $l, $body['lines'])] + $body;
        self::assertSame('stored', self::data($this->call('PUT', '/v1/orders/4402/snapshot', $key, $zero))['result']);
        (new OrderSnapshots(self::$db))->applyQueued();
        self::assertSame(['state' => 'actual', 'fee' => 0, 'base' => 2601, 'rate' => null, 'month' => null], (new ProfitViews(self::$db))->order($ch, '4402')['gp']);
        // the same body again at a higher version: same, nothing moves; a lower version: older_ignored
        self::assertSame('same', self::data($this->call('PUT', '/v1/orders/4401/snapshot', $key, ['version' => 1764410000001] + $body))['result']);
        self::assertSame('older_ignored', self::data($this->call('PUT', '/v1/orders/4401/snapshot', $key, ['version' => 5] + $body))['result']);
    }

    // ---- 3b. Elux: the rate's estimate rounded half up; no rate = fee not known, never 0 ------------------------------------------------

    public function testEluxEstimateHalfUpAndUnsetIsNotKnown(): void
    {
        [$ex] = $this->apiSite('eluxsalt', 'shadow');
        $ch = (int) $ex->channelId;
        self::$db->exec("UPDATE channel SET kind = 'orders_only', name = 'Elux Salt' WHERE id = ?", [$ch]);
        $this->setting('profit.money_from_eluxsalt', '2026-12-01');
        $a = $this->item('legacy');
        $code = (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$a]);
        $body = static fn (string $ref, int $grand): array => ['v' => 1, 'version' => 1, 'order_no' => $ref, 'status' => 'completed', 'placed_at' => '2026-12-04T10:00:00Z',
            'paid_at' => '2026-12-04T10:01:00Z', 'gateway' => 'viva', 'currency' => 'GBP', 'parent_ref' => null, 'sub_of' => null,
            'lines' => [['line_id' => $ref . '001', 'variant_id' => $code, 'qty' => 1, 'price_inc' => $grand, 'discount_inc' => 0, 'cancelled' => false, 'refund_inc' => 0,
                'free' => false]], 'delivery' => ['method_id' => null, 'method' => null, 'charged_inc' => 0, 'refund_inc' => 0], 'order_refund_inc' => 0, 'grand_inc' => $grand,
            'parcels' => []];
        $s = new OrderSnapshots(self::$db);
        // no rate: not known (flag 1), 0 in the day, the order page says "unknown", never a confirmed 0
        self::assertSame('stored', $s->store($ch, '7101', $body('7101', 5000), 'api')['result']);
        self::assertSame(['0', '0', '1'], array_values(self::row('SELECT pay_fee, pay_fee_est, pay_fee_unknown FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$ch, '7101'])));
        self::assertSame('unknown', (new ProfitViews(self::$db))->order($ch, '7101')['gp']['state']);
        // the owner's 1.69: 5000 x 1.69% = 84.5 -> 85 (half up); 7071 x 1.69% = 119.4999 -> 119
        (new \CW\Settings(self::$db))->checkRule('profit.card_rate_eluxsalt', '1.69'); // the rule takes the owner's rate (throws if not)
        $this->setting('profit.card_rate_eluxsalt', '1.69');
        self::assertSame(1, MoneyFees::catchUp(self::$db, $s)['orders']);
        self::assertSame('stored', $s->store($ch, '7102', $body('7102', 7071), 'api')['result']);
        self::assertSame(['85', '85', '16900', '0'], array_values(self::row('SELECT pay_fee, pay_fee_est, pay_fee_rate_e4, pay_fee_unknown FROM sale_order WHERE channel_id = ? '
            . 'AND order_ref = ?', [$ch, '7101'])));
        self::assertSame(['119', '119', '16900', '0'], array_values(self::row('SELECT pay_fee, pay_fee_est, pay_fee_rate_e4, pay_fee_unknown FROM sale_order WHERE channel_id = ? '
            . 'AND order_ref = ?', [$ch, '7102'])));
        self::assertSame(['204', '204'], array_values(self::row('SELECT gp_fee, gp_fee_est FROM profit_day WHERE channel_id = ? AND day = ?', [$ch, '2026-12-04'])));
        // taken away again: both back to not known (never a silent 0 that reads as known)
        $this->setting('profit.card_rate_eluxsalt', '');
        MoneyFees::catchUp(self::$db, $s);
        self::assertSame(['2'], array_values(self::row('SELECT SUM(pay_fee_unknown) AS n FROM sale_order WHERE channel_id = ?', [$ch])));
        self::assertSame([], array_values(array_filter(ProfitDays::differences(self::$db, $ch, '2026-12-04'), static fn (string $l): bool => !str_contains($l, 'row of zeros'))));
    }

    // ---- 4. Royal Mail: window edges, unpaid, two orders of a number, tracking + reference once; the round trip byte for byte ------------

    /** @return array{vpg: int, ef: int, hy: int, acct: array<string, mixed>} */
    private function rmSetup(): array
    {
        $vpg = (int) $this->site('vapeandgo', 'live')->channelId;
        $ef = (int) $this->site('electrofag', 'live')->channelId;
        $hy = (int) $this->site('hayativapes', 'shadow')->channelId;
        self::$db->exec("UPDATE channel SET kind = 'orders_only', name = 'Hayati Vapes' WHERE id = ?", [$hy]);
        foreach ([$vpg, $ef] as $c) {
            self::$db->exec("INSERT INTO reservation (channel_id, order_ref, status, committed_at, created_at) VALUES (?, '9000000', 'committed', ?, ?)",
                [$c, '2026-10-28 10:28:00.000000', '2026-10-28 10:28:00.000000']);
        }
        $this->setting('profit.money_from_hayativapes', '2026-11-01');
        return ['vpg' => $vpg, 'ef' => $ef, 'hy' => $hy, 'acct' => RmFixtures::account(self::$db, $vpg, $ef)];
    }

    private function hayati(int $hy, string $ref, ?string $paid, array $parcels = [], string $placed = '2026-11-01T09:00:00Z'): void
    {
        $p = [];
        $i = 0;
        foreach ($parcels as $tracking => $label) {
            $p[] = ['parcel_ref' => 'wpa:' . ((int) $ref * 10 + $i++), 'tracking_no' => $tracking, 'carrier' => 'royal_mail', 'service_code' => 'TPL48HV', 'service' => '',
                'status' => 'generated', 'label_at' => $label, 'shipped_at' => $label, 'manual' => false, 'partial' => false];
        }
        $sku = $this->item('legacy');
        $r = (new OrderSnapshots(self::$db))->store($hy, $ref, ['v' => 1, 'version' => 1, 'order_no' => $ref, 'status' => $paid === null ? 'pending' : 'completed',
            'placed_at' => $placed, 'paid_at' => $paid, 'gateway' => 'paypal', 'currency' => 'GBP', 'parent_ref' => null,
            'lines' => [['line_id' => (string) ((int) $ref * 1000 + 1), 'variant_id' => (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$sku]), 'qty' => 1,
                'price_inc' => 1200, 'discount_inc' => 0, 'cancelled' => false, 'refund_inc' => 0, 'free' => false]],
            'delivery' => ['method_id' => null, 'method' => null, 'charged_inc' => 399, 'refund_inc' => 0], 'order_refund_inc' => 0, 'grand_inc' => 1599, 'parcels' => $p,
            'payment_fee_pence' => 50], 'api');
        self::assertSame('stored', $r['result'], 'order ' . $ref . ' stored: ' . json_encode($r));
        self::assertSame($paid === null ? null : substr($paid, 0, 10), self::$db->value('SELECT day FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$hy, $ref]),
            'order ' . $ref . ' on its paid day');
    }

    private static function siteOrder(int $ch, string $ref, string $no, string $paid, array $parcels): void
    {
        $p = [];
        $i = 0;
        foreach ($parcels as $tracking => $label) {
            $p[] = ['parcel_ref' => 'odl:' . ((int) $ref * 10 + $i++), 'tracking_no' => $tracking, 'carrier' => 'royal_mail', 'service_code' => '', 'service' => '',
                'status' => 'generated', 'label_at' => $label, 'shipped_at' => $label, 'manual' => false, 'partial' => false];
        }
        (new OrderSnapshots(self::$db))->store($ch, $ref, ['v' => 1, 'version' => 1, 'order_no' => $no, 'status' => 'completed', 'placed_at' => '2026-11-01T09:00:00Z',
            'paid_at' => $paid, 'gateway' => 'globalpay', 'currency' => 'GBP', 'parent_ref' => null,
            'lines' => [['line_id' => (string) (8000000 + (int) $ref), 'variant_id' => '40123', 'qty' => 1, 'price_inc' => 1200, 'discount_inc' => 0, 'cancelled' => false,
                'refund_inc' => 0, 'free' => false]],
            'delivery' => ['method_id' => '5', 'method' => 'Royal Mail', 'charged_inc' => 399, 'refund_inc' => 0], 'order_refund_inc' => 0, 'grand_inc' => 1599,
            'parcels' => $p], 'api');
    }

    /** @return array<string, string> label tracking => "dest|shop or party|order|parcel|reason" */
    private static function labels(): array
    {
        $out = [];
        foreach (self::$db->all("SELECT l.tracking_no, a.dest, a.channel_id, a.order_ref, a.parcel_ref, a.held_reason, a.party_id FROM carrier_allocation a JOIN carrier_label l "
            . "ON l.id = a.label_id WHERE a.ended_at IS NULL AND a.kind = 'label' ORDER BY l.tracking_no") as $r) {
            $out[(string) $r['tracking_no']] = implode('|', [$r['dest'], $r['channel_id'] ?? $r['party_id'] ?? '', $r['order_ref'] ?? '', $r['parcel_ref'] ?? '', $r['held_reason'] ?? '']);
        }
        return $out;
    }

    /** Everything a round trip must give back: every live allocation (no ids or times), every pin, every kept day figure of every shop. */
    private static function world(): array
    {
        $alloc = self::$db->all('SELECT invoice_id, row_no, label_id, kind, how, dest, channel_id, order_ref, parcel_ref, party_id, held_reason, day, pence FROM carrier_allocation '
            . 'WHERE ended_at IS NULL ORDER BY invoice_id, row_no, label_id, kind, dest, channel_id, order_ref, party_id');
        $pins = self::$db->all('SELECT id, cw_channel_id, cw_order_ref, cw_parcel_ref FROM carrier_label ORDER BY id');
        $days = self::$db->all('SELECT channel_id, day, ' . implode(', ', ProfitDays::DAY_FIELDS) . ' FROM profit_day ORDER BY channel_id, day');
        $orders = [];
        foreach (self::$db->all('SELECT channel_id, order_ref FROM sale_order ORDER BY channel_id, order_ref') as $o) {
            $orders[$o['channel_id'] . '|' . $o['order_ref']] = DeliveryBills::orderCost(self::$db, (int) $o['channel_id'], (string) $o['order_ref']);
        }
        return ['alloc' => $alloc, 'pins' => $pins, 'days' => $days, 'orders' => $orders];
    }

    public function testReferenceWindowEdgesAndTheLinkRoundTripGivesEveryPennyBack(): void
    {
        ['vpg' => $vpg, 'ef' => $ef, 'hy' => $hy, 'acct' => $acct] = $this->rmSetup();
        $this->hayati($hy, '6001', '2026-11-09T09:00:00Z'); // label 11-08: one day BEFORE its paid day -> in
        $this->hayati($hy, '6002', '2026-11-09T09:00:00Z'); // label 11-07: two days before -> out
        $this->hayati($hy, '6003', '2026-11-09T09:00:00Z'); // label 11-30: 21 days after -> in
        $this->hayati($hy, '6004', '2026-11-09T09:00:00Z'); // label 12-01: 22 days after -> out
        $this->hayati($hy, '6006', null); // not paid -> out
        $this->hayati($hy, '6007', '2026-11-09T09:00:00Z', ['JV000000607GB' => '2026-11-10T10:00:00Z']); // its parcel's label carries #6007 too -> once
        $this->hayati($hy, '6008', '2026-11-09T09:00:00Z', ['JV000000608GB' => '2026-11-10T10:00:00Z']); // its parcel's label + a 2nd label by reference
        self::siteOrder($vpg, '1001', '1360001', '2026-11-09T09:00:00Z', ['JV000000001GB' => '2026-11-10T10:00:00Z']);
        self::siteOrder($ef, '2001', '2833', '2026-11-09T09:00:00Z', ['JV000000002GB' => '2026-11-10T10:00:00Z']);
        $woo = ['channel_code' => 'woocommerce'];
        $rm = new RoyalMailBills(self::$db);
        RmFixtures::labels($rm, self::sys(), $acct['account'], [
            RmFixtures::label('JV000000001GB', 'TPL48HV', '2026-11-10', '1360001'),
            RmFixtures::label('JV000000002GB', 'TPL48HV', '2026-11-10', '2833'),
            RmFixtures::label('JV000000601GB', 'TPL48HV', '2026-11-08', '#6001', $woo),
            RmFixtures::label('JV000000602GB', 'TPL48HV', '2026-11-07', '#6002', $woo),
            RmFixtures::label('JV000000603GB', 'TPL48HV', '2026-11-30', '#6003', $woo),
            RmFixtures::label('JV000000604GB', 'TPL48HV', '2026-12-01', '#6004', $woo),
            RmFixtures::label('JV000000606GB', 'TPL48HV', '2026-11-10', '#6006', $woo),
            RmFixtures::label('JV000000607GB', 'TPL48HV', '2026-11-10', '#6007', $woo),
            RmFixtures::label('JV000000608GB', 'TPL48HV', '2026-11-10', '#6008', $woo),
            RmFixtures::label('JV000000609GB', 'TPL48HV', '2026-11-10', '#6008', $woo),
        ], 'report');
        $id = $rm->upload(self::sys(), $acct['account'], RmBill::page([RmBill::line('2026-11-07', 'TPL', 1, 254, '943'), RmBill::line('2026-11-08', 'TPL', 1, 254, '943'),
            RmBill::line('2026-11-10', 'TPL', 6, 6 * 254, '943'), RmBill::line('2026-11-30', 'TPL', 1, 254, '943'), RmBill::line('2026-12-01', 'TPL', 1, 254, '943')]))['invoice_id'];
        self::assertGreaterThan(0, $id);
        $before = self::world();
        $h = $acct['hayati'];
        $kit = new RoyalMailBills(self::$db);
        $kit->setHold(self::sys(), null, self::RUN);
        // held: no other Royal Mail writer (the nightly, an upload) gets in
        self::assertSame('writes_held', self::code(static fn () => (new RoyalMailBills(self::$db))->replan(self::sys(), null, 3650)));
        self::assertSame('writes_held', self::code(static fn () => (new RoyalMailBills(self::$db))->upload(self::sys(), $acct['account'],
            RmBill::page([RmBill::line('2026-11-11', 'TPL', 1, 254, '944')], ['invoice' => '9070000002']))));
        $link = new PartyLink(self::$db, 1);
        // A3-H1 the other half: while a link holds the bills' lock, the hold cannot be let go (setHold waits for the same lock)
        $other = \CW\Tests\Support\TestDb::connect();
        $name = 'cw_delivery_bills:' . (string) self::$db->value('SELECT DATABASE()');
        self::assertSame(1, (int) $other->value('SELECT GET_LOCK(?, 0)', [$name]));
        try {
            self::assertSame('busy', self::code(static fn () => (new RoyalMailBills(self::$db, null, 1))->setHold(self::sys(), self::RUN, null)));
        } finally {
            $other->value('SELECT RELEASE_LOCK(?)', [$name]);
        }
        self::assertSame(self::RUN, RoyalMailBills::heldBy(self::$db));
        self::assertSame('link', $link->link(self::sys(), 'hayativapes', 'hayativapes', '2026-11-01', true, 'tester', self::RUN)['result']);
        $link->cutoverReplan(self::sys(), self::RUN);
        $l = self::labels();
        self::assertSame("order|{$hy}|6001||", $l['JV000000601GB'], '-1 day: on its order');
        self::assertSame("order|{$hy}|6003||", $l['JV000000603GB'], '+21 days: on its order');
        self::assertStringStartsNotWith('order|', $l['JV000000602GB'], '-2 days: not on an order');
        self::assertStringStartsNotWith('order|', $l['JV000000604GB'], '+22 days: not on an order');
        self::assertStringStartsNotWith('order|', $l['JV000000606GB'], 'not paid: not on an order');
        self::assertSame("order|{$hy}|6007|wpa:60070|", $l['JV000000607GB'], 'tracking AND reference: once, on its parcel');
        self::assertSame(["order|{$hy}|6008|wpa:60080|", "order|{$hy}|6008||"], [$l['JV000000608GB'], $l['JV000000609GB']], 'two labels, two charges');
        self::assertSame(["order|{$vpg}|1001|odl:10010|", "order|{$ef}|2001|odl:20010|"], [$l['JV000000001GB'], $l['JV000000002GB']]);
        self::assertSame([254, 254, 254, 508, 0, 0], [DeliveryBills::orderCost(self::$db, $hy, '6001'), DeliveryBills::orderCost(self::$db, $hy, '6003'),
            DeliveryBills::orderCost(self::$db, $hy, '6007'), DeliveryBills::orderCost(self::$db, $hy, '6008'), DeliveryBills::orderCost(self::$db, $hy, '6002'),
            DeliveryBills::orderCost(self::$db, $hy, '6006')]);
        self::assertSame(10 * 254, (int) self::$db->value('SELECT SUM(pence) FROM carrier_allocation WHERE invoice_id = ? AND ended_at IS NULL', [$id]), 'every penny once');
        $mid = self::world();
        self::assertSame(array_values(array_filter($before['alloc'], static fn (array $r): bool => in_array((int) $r['channel_id'], [$vpg, $ef], true))),
            array_values(array_filter($mid['alloc'], static fn (array $r): bool => in_array((int) $r['channel_id'], [$vpg, $ef], true))), 'the websites did not move');
        self::assertSame(array_values(array_filter($before['days'], static fn (array $r): bool => (int) $r['channel_id'] !== $hy)),
            array_values(array_filter($mid['days'], static fn (array $r): bool => (int) $r['channel_id'] !== $hy)), 'the websites\' days did not move');
        foreach ([$vpg, $ef, $hy] as $c) {
            foreach (['2026-11-07', '2026-11-08', '2026-11-09', '2026-11-10', '2026-11-30', '2026-12-01'] as $day) {
                self::assertSame([], array_values(array_filter(ProfitDays::differences(self::$db, $c, $day), static fn (string $x): bool => !str_contains($x, 'row of zeros'))),
                    "shop {$c} day {$day}: a rebuild from scratch gives the kept figures (money channel on and linked)");
            }
        }
        $kit->setHold(self::sys(), self::RUN, null);
        // the normal nightly after the hold: nothing more moves (the cutover was the plan from scratch)
        (new RoyalMailBills(self::$db))->replan(self::sys(), null, 3650);
        self::assertSame($mid['alloc'], self::world()['alloc'], 'the nightly after the cutover moves nothing');
        self::assertSame([], RoyalMailBills::drift(self::$db, $acct['account']));
        // the way back under a new hold: every penny where it was, byte for byte (allocations, pins, days, orders' delivery cost)
        $kit->setHold(self::sys(), null, self::RUN);
        self::assertSame('unlink', $link->link(self::sys(), 'hayativapes', null, null, true, 'tester', self::RUN)['result']);
        $link->cutoverReplan(self::sys(), self::RUN);
        $kit->setHold(self::sys(), self::RUN, null);
        $after = self::world();
        self::assertSame($before['alloc'], $after['alloc'], 'allocations back');
        self::assertSame($before['pins'], $after['pins'], 'pins back');
        self::assertSame($before['days'], $after['days'], 'every shop\'s days back');
        self::assertSame($before['orders'], $after['orders'], 'every order\'s delivery cost back');
        self::assertSame("party|{$h}|||", self::labels()['JV000000601GB']);
    }

    // ---- 2. a website's pin left undone, WITH a money channel on and its party linked: as the base release -------------------------------

    public function testAWebsitesPinLeftUndoneBehavesAsTheBaseWithAMoneyChannelOnAndLinked(): void
    {
        ['vpg' => $vpg, 'ef' => $ef, 'hy' => $hy, 'acct' => $acct] = $this->rmSetup();
        $kit = new RoyalMailBills(self::$db);
        $kit->setHold(self::sys(), null, self::RUN);
        (new PartyLink(self::$db))->link(self::sys(), 'hayativapes', 'hayativapes', '2026-11-01', true, 'tester', self::RUN);
        $kit->setHold(self::sys(), self::RUN, null);
        self::siteOrder($ef, '2001', '2833', '2026-11-09T09:00:00Z', ['JV000000005GB' => '2026-11-10T10:00:00Z']);
        $this->hayati($hy, '6107', '2026-11-09T09:00:00Z', ['JV000000707GB' => '2026-11-10T10:00:00Z']);
        $rm = new RoyalMailBills(self::$db);
        RmFixtures::labels($rm, self::sys(), $acct['account'], [RmFixtures::label('JV000000005GB', 'TPL48HV', '2026-11-10', '2833'),
            RmFixtures::label('JV000000707GB', 'TPL48HV', '2026-11-10', '#6107', ['channel_code' => 'woocommerce'])], 'report');
        $rm->upload(self::sys(), $acct['account'], RmBill::page([RmBill::line('2026-11-10', 'TPL', 2, 2 * 254, '943')]));
        self::assertSame(['JV000000005GB' => "order|{$ef}|2001|odl:20010|", 'JV000000707GB' => "order|{$hy}|6107|wpa:61070|"], self::labels());
        self::assertSame(['odl:20010', 'wpa:61070'], array_map('strval', self::$db->column("SELECT cw_parcel_ref FROM carrier_label WHERE tracking_no IN ('JV000000005GB', 'JV000000707GB') "
            . 'ORDER BY tracking_no')));
        // the website's pin taken off and its shop's membership gone before the nightly pins it again: pinned and on its order, as the base does
        self::$db->exec("UPDATE carrier_label SET cw_channel_id = NULL, cw_order_ref = NULL, cw_parcel_ref = NULL WHERE tracking_no = 'JV000000005GB'");
        self::$db->exec('DELETE FROM carrier_account_party WHERE party_id = ?', [$acct['ef_party']]);
        (new RoyalMailBills(self::$db))->replan(self::sys(), null, 3650);
        self::assertSame('odl:20010', self::$db->value("SELECT cw_parcel_ref FROM carrier_label WHERE tracking_no = 'JV000000005GB'"), 'the website: pinned again as the base');
        self::assertSame("order|{$ef}|2001|odl:20010|", self::labels()['JV000000005GB'], 'and on its order');
        self::assertSame("order|{$hy}|6107|wpa:61070|", self::labels()['JV000000707GB'], 'the money channel\'s pinned label stays');
    }

    // ---- A3-M3: a reference's allocation on a bill OLDER than the replan window moves on the link and back on the unlink --------------------

    public function testAnOldBillsReferenceLabelMovesOnTheLinkAndBackOnTheUnlink(): void
    {
        ['hy' => $hy, 'acct' => $acct] = $this->rmSetup();
        $this->setting('profit.money_from_hayativapes', '2026-07-01');
        // the websites' CW start moved to 1 June, so a July label is after the main shop's start (only its AGE is tested: 139 days > the 120-day window)
        self::$db->exec("UPDATE reservation SET committed_at = '2026-06-01 10:00:00.000000', created_at = '2026-06-01 10:00:00.000000' WHERE order_ref = '9000000'");
        $this->hayati($hy, '6201', '2026-07-20T09:00:00Z', [], '2026-07-20T08:00:00Z'); // paid 139 days before 6 Dec: past the 120-day window
        $rm = new RoyalMailBills(self::$db);
        RmFixtures::labels($rm, self::sys(), $acct['account'], [RmFixtures::label('JV000000801GB', 'TPL48HV', '2026-07-21', '#6201', ['channel_code' => 'woocommerce'])],
            'report');
        $rm->upload(self::sys(), $acct['account'], RmBill::page([RmBill::line('2026-07-21', 'TPL', 1, 254, '943')], ['invoice' => '9070000011', 'date' => 'Jul 26, 2026']));
        $h = $acct['hayati'];
        self::assertSame("party|{$h}|||", self::labels()['JV000000801GB'], 'not linked: the party\'s line');
        $before = self::world();
        $kit = new RoyalMailBills(self::$db);
        $link = new PartyLink(self::$db);
        $kit->setHold(self::sys(), null, self::RUN);
        $link->link(self::sys(), 'hayativapes', 'hayativapes', '2026-07-01', true, 'tester', self::RUN);
        $link->cutoverReplan(self::sys(), self::RUN);
        $kit->setHold(self::sys(), self::RUN, null);
        self::assertSame("order|{$hy}|6201||", self::labels()['JV000000801GB'], 'linked: on its order by its reference, old as it is');
        self::assertSame(254, DeliveryBills::orderCost(self::$db, $hy, '6201'));
        $kit->setHold(self::sys(), null, self::RUN);
        $link->link(self::sys(), 'hayativapes', null, null, true, 'tester', self::RUN);
        $link->cutoverReplan(self::sys(), self::RUN);
        $kit->setHold(self::sys(), self::RUN, null);
        self::assertSame("party|{$h}|||", self::labels()['JV000000801GB'], 'unlinked: back on the party\'s line');
        $after = self::world();
        self::assertSame([$before['alloc'], $before['days'], $before['orders']], [$after['alloc'], $after['days'], $after['orders']], 'every penny back');
    }

    // ---- probe (A3-M3's rule "no allocation of the party or the shop left as it was"): an OLD label on the shop's own parcel, held other_shop
    //      before the link (no party had the shop), is not the party's nor the shop's allocation: is its day made due by the link? -----------

    public function testProbeAnOldBillsParcelLabelHeldBeforeTheLinkGoesOnItsOrder(): void
    {
        ['hy' => $hy, 'acct' => $acct] = $this->rmSetup();
        $this->setting('profit.money_from_hayativapes', '2026-07-01');
        // the websites' CW start moved to 1 June, so a July label is after the main shop's start (only its AGE is tested: 139 days > the 120-day window)
        self::$db->exec("UPDATE reservation SET committed_at = '2026-06-01 10:00:00.000000', created_at = '2026-06-01 10:00:00.000000' WHERE order_ref = '9000000'");
        $this->hayati($hy, '6301', '2026-07-20T09:00:00Z', ['JV000000901GB' => '2026-07-21T10:00:00Z'], '2026-07-20T08:00:00Z');
        $rm = new RoyalMailBills(self::$db);
        RmFixtures::labels($rm, self::sys(), $acct['account'], [RmFixtures::label('JV000000901GB', 'TPL48HV', '2026-07-21', '#6301', ['channel_code' => 'woocommerce'])],
            'report');
        $rm->upload(self::sys(), $acct['account'], RmBill::page([RmBill::line('2026-07-21', 'TPL', 1, 254, '943')], ['invoice' => '9070000021', 'date' => 'Jul 26, 2026']));
        self::assertSame('held||||other_shop', self::labels()['JV000000901GB'], 'not linked: held (its parcel\'s shop is no party of the account)');
        $kit = new RoyalMailBills(self::$db);
        $link = new PartyLink(self::$db);
        $kit->setHold(self::sys(), null, self::RUN);
        $link->link(self::sys(), 'hayativapes', 'hayativapes', '2026-07-01', true, 'tester', self::RUN);
        $link->cutoverReplan(self::sys(), self::RUN);
        $kit->setHold(self::sys(), self::RUN, null);
        self::assertSame("order|{$hy}|6301|wpa:63010|", self::labels()['JV000000901GB'], 'linked: on its order by its parcel, old as it is');
    }
}
