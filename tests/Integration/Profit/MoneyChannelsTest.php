<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Caller;
use CW\ChannelKind;
use CW\CwException;
use CW\Expenses\ExpenseViews;
use CW\Invariants;
use CW\Profit\MoneyFees;
use CW\Profit\OrderSnapshots;
use CW\Profit\ProfitDays;
use CW\Profit\ProfitViews;
use CW\Profit\RecostSales;
use CW\Profit\SnapshotImport;
use CW\Settings;
use CW\Tests\Support\ApiKernelTestCase;
use CW\Tests\Unit\MoneySnapshotBodyTest;

/**
 * CW-1230 (docs/decisions.md MC1-MC7, MC12-MC17; DESIGN D1-D3, D5, D6): the money switch of an orders_only WooCommerce shop (Hayati Vapes, Elux
 * Salt). OFF (its day not set): every refusal of HY2 / HY7 as before. ON: its order snapshots through the API and the day files, worked out by the
 * one money path with each line's item by its CW code (an unknown or merged code: no item), its payment fee on its order's row (the shop's own
 * figure; else its rate's estimate, worked out again when the rate changes) and in the day's card fee figures, a rebuild from scratch giving the
 * same days; its boundary (the switch's UK day); the settings' rules; the re-cost by code; the pages that list it; the invariants turned for it.
 * Made-up rows only.
 */
final class MoneyChannelsTest extends ApiKernelTestCase
{
    /** @var array<string, ?string> setting key => value_json to put back (null: the row was not there) */
    private array $restore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = \CW\Clock::now();
    }

    protected function tearDown(): void
    {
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

    /** @return array{0: Caller, 1: string} an orders_only shop with an API key (as bin/create_channel.php --kind=orders_only makes it) */
    private function woo(string $code = 'hayativapes', string $name = 'Hayati Vapes'): array
    {
        [$site, $key] = $this->apiSite($code, 'shadow');
        self::$db->exec("UPDATE channel SET kind = 'orders_only', name = ? WHERE id = ?", [$name, $site->channelId]);
        return [$site, $key];
    }

    private static function code(int $sku): string
    {
        return (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$sku]);
    }

    /** An item's buying price from $at (an event as the cost job writes it), the cost job's mark far ahead (costs fixed at once). */
    private static function price(int $sku, int $e4, string $at = '2026-10-01 00:00:00'): void
    {
        self::$db->exec("INSERT INTO item_cost (sku_id, unit_cost_e4, start_source, started_at, updated_at) VALUES (?, ?, 'erp_bin', ?, ?) AS n "
            . 'ON DUPLICATE KEY UPDATE unit_cost_e4 = n.unit_cost_e4', [$sku, $e4, $at, $at]);
        self::$db->exec('INSERT INTO item_cost_event (sku_id, at, source_at, kind, source_key, new_cost_e4) VALUES (?, ?, ?, ?, ?, ?)',
            [$sku, $at, $at, 'start', 'start:' . $sku . ':' . bin2hex(random_bytes(4)), $e4]);
        self::$db->exec("INSERT INTO profit_job (job, mark_at) VALUES ('item_cost', '2030-01-01') AS n ON DUPLICATE KEY UPDATE mark_at = n.mark_at");
    }

    /** A Hayati-shaped body with these item codes for the two Woo lines (MoneySnapshotBodyTest::hayatiBody). @return array<string, mixed> */
    private static function body(string $a, string $b, array $over = []): array
    {
        $body = MoneySnapshotBodyTest::hayatiBody($over);
        foreach ($body['lines'] as $i => $l) {
            $body['lines'][$i]['variant_id'] = $l['variant_id'] === 'CW-000101' ? $a : $b;
        }
        return $body;
    }

    /** @return array<string, mixed> */
    private static function order(int $ch, string $ref): array
    {
        return (array) self::$db->one('SELECT * FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$ch, $ref]);
    }

    /** The kept days of a shop are what a rebuild from scratch works out (rows of zeros aside). */
    private static function assertRebuilds(int $ch, string ...$days): void
    {
        foreach ($days as $d) {
            self::assertSame([], array_values(array_filter(ProfitDays::differences(self::$db, $ch, $d), static fn (string $l): bool => !str_contains($l, 'row of zeros'))),
                "shop {$ch} day {$d}: the kept figures are what a rebuild works out");
        }
    }

    private static function refused(callable $fn): string
    {
        try {
            $fn();
        } catch (CwException $e) {
            return $e->errorCode;
        }
        self::fail('expected a refusal');
    }

    public function testTheSwitchIsOffUntilItsDayIsSetThenTheSnapshotRouteAndThePagesTakeTheShop(): void
    {
        [, $vpgKey] = $this->apiSite('vapeandgo', 'live');
        [$hy, $key] = $this->woo();
        $a = $this->item('legacy');
        $b = $this->item('legacy');
        $body = self::body(self::code($a), self::code($b));
        // OFF: the route and the service refuse as before (HY2, HY7); no page lists it
        self::envelope($this->call('PUT', '/v1/orders/5001/snapshot', $key, $body), 403, 'not_for_this_channel');
        self::assertSame('orders_only_channel', self::refused(static fn () => (new OrderSnapshots(self::$db))->accept((int) $hy->channelId, '5001', $body, 'api', true)));
        self::assertSame([[], null], [ChannelKind::moneyIds(self::$db), ChannelKind::moneyFrom(self::$db, (int) $hy->channelId)]);
        self::assertSame(['vapeandgo'], array_column((new ProfitViews(self::$db))->stores(), 'code'));
        // ON from 1 Nov: the route takes it (stored, the money job works it out), every profit page lists the shop; the expense shops stay the three
        $this->setting('profit.money_from_hayativapes', '2026-11-01');
        self::assertSame('2026-11-01', ChannelKind::moneyFrom(self::$db, (int) $hy->channelId));
        $d = self::data($this->call('PUT', '/v1/orders/5001/snapshot', $key, $body));
        self::assertSame(['result' => 'stored', 'version' => 1], $d);
        self::assertSame('same', self::data($this->call('PUT', '/v1/orders/5001/snapshot', $key, $body))['result'], 'the same content again');
        self::assertSame(1, (new OrderSnapshots(self::$db))->applyQueued()['applied']);
        self::assertSame(['5001', '2026-11-09'], [self::order((int) $hy->channelId, '5001')['order_no'], self::order((int) $hy->channelId, '5001')['day']]);
        self::assertSame(['vapeandgo', 'hayativapes'], array_column((new ProfitViews(self::$db))->stores(), 'code'));
        self::assertSame(['vapeandgo', 'hayativapes'], array_column((new ExpenseViews(self::$db))->realShops(), 'code'));
        self::assertSame(['vapeandgo'], array_column((new ExpenseViews(self::$db))->shops(), 'code'), 'expenses: the three shops only (EX44)');
        // every other route stays refused to it; a website's snapshot route answers as before
        self::envelope($this->call('GET', '/v1/changes', $key), 403, 'not_for_this_channel');
        self::envelope($this->call('POST', '/v1/reservations', $key, ['x' => 1]), 403, 'not_for_this_channel');
        self::envelope($this->call('PUT', '/v1/orders/5001/snapshot', $vpgKey, $body), 400, 'bad_snapshot');
        // the other orders_only shop stays off
        [, $eluxKey] = $this->woo('eluxsalt', 'Elux Salt');
        self::envelope($this->call('PUT', '/v1/orders/7001/snapshot', $eluxKey, $body), 403, 'not_for_this_channel');
    }

    public function testARealShapedHayatiOrderTakesItsItemsByCodeAndItsFeeAndTheDaysRebuild(): void
    {
        [$hy] = $this->woo();
        $ch = (int) $hy->channelId;
        $this->setting('profit.money_from_hayativapes', '2026-11-01');
        $a = $this->item('legacy');
        $b = $this->item('legacy');
        $kept = $this->item('legacy');
        $gone = $this->item('legacy');
        self::$db->exec('UPDATE sku SET merged_into_sku_id = ? WHERE id = ?', [$kept, $gone]);
        self::price($a, 21000);
        self::price($b, 15000);
        self::price($kept, 9000);
        $body = self::body(self::code($a), self::code($b));
        // two more units: one of an item merged into another (its code is not the item sold now: no item), one of a code that is no CW item
        $body['lines'][] = ['line_id' => '103001', 'variant_id' => self::code($gone), 'qty' => 1, 'price_inc' => 300, 'discount_inc' => 0, 'cancelled' => false, 'refund_inc' => 0,
            'free' => false];
        $body['lines'][] = ['line_id' => '104001', 'variant_id' => 'CW-999999', 'qty' => 1, 'price_inc' => 200, 'discount_inc' => 0, 'cancelled' => false, 'refund_inc' => 0,
            'free' => false];
        self::assertSame(['result' => 'stored', 'version' => 1], (new OrderSnapshots(self::$db))->store($ch, '5001', $body, 'api'));
        $o = self::order($ch, '5001');
        self::assertSame(['7', '2800', '300', '435', '101', '0', null, '399', '2399', 'paypal'], [(string) $o['units'], (string) $o['goods_inc'], (string) $o['discount_inc'],
            (string) $o['line_refund_inc'], (string) $o['pay_fee'], (string) $o['pay_fee_est'], $o['pay_fee_rate_e4'], (string) $o['delivery_charged_inc'],
            (string) $o['grand_inc'], $o['gateway']]);
        $lines = [];
        foreach (self::$db->all('SELECT line_id, variant_id, sku_id, listing_id, units_per_item, cost_source, unit_cost_e4 FROM sale_line WHERE channel_id = ? ORDER BY line_id', [$ch]) as $r) {
            $lines[(string) $r['line_id']] = [$r['sku_id'] === null ? null : (int) $r['sku_id'], $r['listing_id'], (int) $r['units_per_item'], $r['cost_source'],
                $r['unit_cost_e4'] === null ? null : (int) $r['unit_cost_e4']];
        }
        // (`estimate`: a price before CW's own cost start, profit.cost_start, as any shop's sale of 9 Nov)
        self::assertSame(['101001' => [$a, null, 1, 'estimate', 21000], '101002' => [$a, null, 1, 'estimate', 21000], '101003' => [$a, null, 1, 'estimate', 21000],
            '102001' => [$b, null, 1, 'estimate', 15000], '102002' => [$b, null, 1, 'estimate', 15000], '103001' => [null, null, 1, 'none', null],
            '104001' => [null, null, 1, 'none', null]], $lines, 'each unit its code\'s item, one CW unit a line, no listing; merged or unknown: no item');
        self::assertSame(2, (int) $o['units_no_cost']);
        // the payment fee in the day's card fee figures on the paid day; no card-fee or PayPal row of the shop (OO5 stays)
        $day = (array) self::$db->one('SELECT gp_fee, gp_fee_est, orders, units FROM profit_day WHERE channel_id = ? AND day = ?', [$ch, '2026-11-09']);
        self::assertSame(['101', '0', '1', '7'], array_map('strval', array_values($day)));
        self::assertSame([0, 0], [(int) self::$db->value('SELECT COUNT(*) FROM gp_fee_order WHERE channel_id = ?', [$ch]),
            (int) self::$db->value('SELECT COUNT(*) FROM paypal_txn WHERE channel_id = ? OR alloc_channel = ?', [$ch, $ch])]);
        self::assertRebuilds($ch, '2026-11-09');
        // the order's page shows its fee on the card fee line (the shop's own figure)
        self::assertSame(['state' => 'actual', 'fee' => 101, 'base' => 2399, 'rate' => null, 'month' => null], (new ProfitViews(self::$db))->order($ch, '5001')['gp']);
        // a newer version moves the order to another day: its fee goes with it; the refund grows: the fee is what the shop says
        $later = ['version' => 107, 'paid_at' => '2026-11-10T08:00:00Z', 'payment_fee_pence' => 88] + $body;
        self::assertSame('stored', (new OrderSnapshots(self::$db))->store($ch, '5001', $later, 'api')['result']);
        self::assertSame(['0', '88'], [(string) self::$db->value('SELECT gp_fee FROM profit_day WHERE channel_id = ? AND day = ?', [$ch, '2026-11-09']),
            (string) self::$db->value('SELECT gp_fee FROM profit_day WHERE channel_id = ? AND day = ?', [$ch, '2026-11-10'])]);
        self::assertRebuilds($ch, '2026-11-09', '2026-11-10');
        // the re-cost by code: the unknown code becomes an item, its line takes that item and its price (MC6); a website's re-cost reads listings as before
        $late = $this->item('legacy');
        self::$db->exec("UPDATE sku SET code = 'CW-999999' WHERE id = ?", [$late]);
        self::price($late, 5000);
        $r = (new RecostSales(self::$db))->run('2026-11-10', '2026-11-10', ['none'], 'hayativapes', true);
        self::assertSame(1, $r['orders']);
        self::assertSame([$late, 'estimate', 5000], array_values(array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v,
            (array) self::$db->one("SELECT sku_id, cost_source, unit_cost_e4 FROM sale_line WHERE channel_id = ? AND line_id = '104001'", [$ch]))));
        self::assertSame(null, self::$db->value("SELECT sku_id FROM sale_line WHERE channel_id = ? AND line_id = '103001'", [$ch]), 'a merged code stays no item');
        self::assertRebuilds($ch, '2026-11-10');
    }

    public function testEluxFeeIsEstimatedAtItsRateAndWorkedOutAgainWhenTheRateChanges(): void
    {
        [$ex] = $this->woo('eluxsalt', 'Elux Salt');
        $ch = (int) $ex->channelId;
        $this->setting('profit.money_from_eluxsalt', '2026-12-03');
        $a = $this->item('legacy');
        $b = $this->item('legacy');
        $body = self::body(self::code($a), self::code($b), ['order_no' => '7001', 'gateway' => 'viva', 'placed_at' => '2026-12-05T10:00:00Z', 'paid_at' => '2026-12-05T10:01:00Z',
            'parcels' => [['parcel_ref' => 'wpa:4411', 'tracking_no' => 'JV000000401GB', 'carrier' => 'royal_mail', 'service_code' => 'TPL48HV', 'service' => '',
                'status' => 'generated', 'label_at' => '2026-12-05T12:00:00Z', 'shipped_at' => null, 'manual' => false, 'partial' => false]]]);
        unset($body['payment_fee_pence']);
        $s = new OrderSnapshots(self::$db);
        self::assertSame('stored', $s->store($ch, '7001', $body, 'api')['result']);
        self::assertSame(['0', '0', null], [(string) self::order($ch, '7001')['pay_fee'], (string) self::order($ch, '7001')['pay_fee_est'], self::order($ch, '7001')['pay_fee_rate_e4']],
            'no rate: no fee (not known)');
        self::assertSame('wpa:4411', self::$db->value('SELECT parcel_ref FROM sale_parcel WHERE channel_id = ?', [$ch]));
        self::assertSame([], MoneyFees::stale(self::$db));
        // the owner's rate: 1.5% of 2399p = 35.985 -> 36p, estimated; the money job works the order out again
        $this->setting('profit.card_rate_eluxsalt', '1.5');
        self::assertSame([[$ch, '7001']], MoneyFees::stale(self::$db));
        self::assertSame(1, MoneyFees::catchUp(self::$db, $s)['orders']);
        self::assertSame(['36', '36', '15000'], [(string) self::order($ch, '7001')['pay_fee'], (string) self::order($ch, '7001')['pay_fee_est'],
            (string) self::order($ch, '7001')['pay_fee_rate_e4']]);
        self::assertSame(['36', '36'], array_map('strval', array_values((array) self::$db->one('SELECT gp_fee, gp_fee_est FROM profit_day WHERE channel_id = ? AND day = ?',
            [$ch, '2026-12-05']))));
        self::assertSame([], MoneyFees::stale(self::$db), 'done: nothing stale');
        self::assertSame(['state' => 'estimate', 'fee' => 36, 'base' => 2399, 'rate' => '1.5', 'month' => null], (new ProfitViews(self::$db))->order($ch, '7001')['gp']);
        self::assertRebuilds($ch, '2026-12-05');
        // the rate changed: worked out again; taken away: no fee again
        $this->setting('profit.card_rate_eluxsalt', '2');
        MoneyFees::catchUp(self::$db, $s);
        self::assertSame('48', (string) self::order($ch, '7001')['pay_fee']);
        $this->setting('profit.card_rate_eluxsalt', '');
        MoneyFees::catchUp(self::$db, $s);
        self::assertSame(['0', '0'], array_map('strval', array_values((array) self::$db->one('SELECT gp_fee, gp_fee_est FROM profit_day WHERE channel_id = ? AND day = ?',
            [$ch, '2026-12-05']))));
        self::assertRebuilds($ch, '2026-12-05');
    }

    public function testTheBoundaryIsTheSwitchsDayOnTheApiAndInTheDayFiles(): void
    {
        [$hy, $key] = $this->woo();
        $ch = (int) $hy->channelId;
        $this->setting('profit.money_from_hayativapes', '2026-11-01');
        $a = $this->item('legacy');
        $b = $this->item('legacy');
        $before = self::body(self::code($a), self::code($b), ['order_no' => '4999', 'placed_at' => '2026-10-31T23:59:00Z', 'paid_at' => '2026-11-01T00:10:00Z']);
        $on = self::body(self::code($a), self::code($b), ['order_no' => '5000', 'placed_at' => '2026-11-01T00:00:00Z', 'paid_at' => '2026-11-01T00:10:00Z']);
        foreach (['lines'] as $k) {
            foreach ($on[$k] as $i => $l) {
                $on[$k][$i]['line_id'] = (string) (900000 + $i); // other Woo line ids than the first order's
            }
        }
        // round 3 (A3-X, the contract with the connector): the answer names the shop's money day, so the sender sends again only when it moves
        self::assertSame(['money_from' => '2026-11-01', 'result' => 'out_of_range', 'version' => 1], self::data($this->call('PUT', '/v1/orders/4999/snapshot', $key, $before)));
        self::assertSame('stored', self::data($this->call('PUT', '/v1/orders/5000/snapshot', $key, $on))['result']);
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM order_snapshot_queue WHERE channel_id = ? AND order_ref = '4999'", [$ch]), 'nothing stored before it');
        // the day files: the boundary is the switch's day start (its first reservation is not read)
        self::assertSame('2026-11-01 00:00:00.000000', OrderSnapshots::fileBoundary(self::$db, $ch)[0]);
        $dir = sys_get_temp_dir() . '/cw1230-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        try {
            $write = static function (string $day, array $orders) use ($dir): string {
                $path = "{$dir}/snapshots_hayativapes_{$day}.jsonl";
                $text = implode('', array_map(static fn (array $o): string => json_encode($o, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n", $orders));
                file_put_contents($path, $text);
                $lines = array_sum(array_map(static fn (array $o): int => count($o['lines']), $orders));
                $goods = array_sum(array_map(static fn (array $o): int => array_sum(array_map(static fn (array $l): int => $l['price_inc'] - $l['discount_inc'], $o['lines'])), $orders));
                file_put_contents("{$dir}/snapshots_hayativapes_{$day}.sum", json_encode(['channel' => 'hayativapes', 'day' => $day, 'orders' => count($orders),
                    'lines' => $lines, 'goods_inc' => $goods, 'delivery_inc' => array_sum(array_map(static fn (array $o): int => $o['delivery']['charged_inc'], $orders)),
                    'file_sha256' => hash('sha256', $text)], JSON_THROW_ON_ERROR));
                return $path;
            };
            $log = static function (string $m): void {
            };
            $notBefore = OrderSnapshots::fileBoundary(self::$db, $ch)[0];
            $f1 = $write('2026-11-02', [['ref' => '5002'] + self::body(self::code($a), self::code($b), ['order_no' => '5002', 'placed_at' => '2026-11-02T09:00:00Z',
                'paid_at' => '2026-11-02T09:01:00Z', 'lines' => array_map(static fn (array $l): array => ['line_id' => '2' . $l['line_id']] + $l, $on['lines'])])]);
            $r = (new SnapshotImport(self::$db))->file('hayativapes', $f1, false, $log, $notBefore);
            self::assertSame([1, 0, true], [$r['results']['stored'], $r['refused'], $r['sum_ok']]);
            self::assertSame('2026-11-02', (string) self::order($ch, '5002')['day']);
            $f0 = $write('2026-10-31', [['ref' => '4999'] + $before]);
            $r0 = (new SnapshotImport(self::$db))->file('hayativapes', $f0, false, $log, $notBefore);
            self::assertSame([1, 0], [$r0['file_refused'], $r0['results']['stored']], 'an order placed before the switch\'s day: the file refused whole');
        } finally {
            // only the files this test made, by name (lesson 43)
            foreach (['2026-11-02', '2026-10-31'] as $d) {
                foreach (['jsonl', 'sum'] as $ext) {
                    if (is_file("{$dir}/snapshots_hayativapes_{$d}.{$ext}")) {
                        unlink("{$dir}/snapshots_hayativapes_{$d}.{$ext}");
                    }
                }
            }
            rmdir($dir);
        }
        // switched off again with orders held: refused by the settings rule; the kind's refusal is back once off (no orders)
        self::assertSame('bad_value', self::refused(static fn () => (new Settings(self::$db))->checkRule('profit.money_from_hayativapes', '')));
    }

    public function testTheSettingsRulesOfTheSwitchTheRealProfitDayAndTheRate(): void
    {
        $this->site('vapeandgo', 'live');
        [$hy] = $this->woo();
        $ch = (int) $hy->channelId;
        $s = new Settings(self::$db);
        // the switch: a day or empty; never a website's
        $s->checkRule('profit.money_from_hayativapes', '2026-11-01');
        $s->checkRule('profit.money_from_hayativapes', '');
        self::assertSame('bad_value', self::refused(static fn () => $s->checkRule('profit.money_from_hayativapes', '2026-13-01')));
        self::$db->exec("UPDATE channel SET kind = 'site' WHERE id = ?", [$ch]);
        self::assertSame('bad_value', self::refused(static fn () => $s->checkRule('profit.money_from_hayativapes', '2026-11-01')), 'a website');
        self::$db->exec("UPDATE channel SET kind = 'orders_only' WHERE id = ?", [$ch]);
        // the real profit day: never before the first day CW holds the shop's sales (none yet: refused, as the three shops')
        self::assertSame('bad_value', self::refused(static fn () => $s->checkRule('profit.real_from_hayativapes', '2026-11-01')));
        $this->setting('profit.money_from_hayativapes', '2026-11-01');
        $a = $this->item('legacy');
        $b = $this->item('legacy');
        (new OrderSnapshots(self::$db))->store($ch, '5001', self::body(self::code($a), self::code($b)), 'api');
        $s->checkRule('profit.real_from_hayativapes', '2026-11-09');
        self::assertSame('bad_value', self::refused(static fn () => $s->checkRule('profit.real_from_hayativapes', '2026-11-08')));
        // with an order held: never switched off, never moved after its first order; earlier is fine
        self::assertSame('bad_value', self::refused(static fn () => $s->checkRule('profit.money_from_hayativapes', '')));
        self::assertSame('bad_value', self::refused(static fn () => $s->checkRule('profit.money_from_hayativapes', '2026-11-10')));
        $s->checkRule('profit.money_from_hayativapes', '2026-11-09');
        $s->checkRule('profit.money_from_hayativapes', '2026-10-01');
        // the rate: a percent from 0 to 10 with at most four decimals, or empty
        $s->checkRule('profit.card_rate_eluxsalt', '1.2345');
        $s->checkRule('profit.card_rate_eluxsalt', '');
        self::assertSame('bad_value', self::refused(static fn () => $s->checkRule('profit.card_rate_eluxsalt', '11')));
        self::assertSame('bad_value', self::refused(static fn () => $s->checkRule('profit.card_rate_eluxsalt', '1.23456')));
        // the money channel stays out of every list that names websites (the card fees' and PayPal shops: HY7 as before)
        self::assertSame('orders_only_channel', self::refused(static fn () => $s->checkRule('profit.gp_shops_vpg_online', 'vapeandgo,hayativapes')));
        self::assertSame('orders_only_channel', self::refused(static fn () => $s->checkRule('profit.paypal_shops_vapeandgo', 'vapeandgo,hayativapes')));
        // the five rows 0094 made, each with its baseline
        self::assertSame(5, (int) self::$db->value("SELECT COUNT(*) FROM config_change WHERE subject_type = 'setting' AND action = 'baseline' AND subject_key IN "
            . "('profit.money_from_hayativapes', 'profit.money_from_eluxsalt', 'profit.real_from_hayativapes', 'profit.real_from_eluxsalt', 'profit.card_rate_eluxsalt')"));
    }

    public function testTheInvariantsOfAMoneyChannel(): void
    {
        [$hy] = $this->woo();
        $ch = (int) $hy->channelId;
        $this->setting('profit.money_from_hayativapes', '2026-11-09');
        $a = $this->item('legacy');
        $b = $this->item('legacy');
        (new OrderSnapshots(self::$db))->store($ch, '5001', self::body(self::code($a), self::code($b)), 'api');
        $oo = static fn (): array => array_values(array_filter(Invariants::check(self::$db), static fn (string $v): bool => str_starts_with($v, 'OO')));
        self::assertSame([], $oo(), 'its order, snapshot and day rows are a money channel\'s');
        // an order placed before its day; a party linked from before it, or with no day
        $this->setting('profit.money_from_hayativapes', '2026-11-10');
        self::$db->exec("INSERT INTO delivery_party (code, name, channel_id, channel_from) VALUES ('hyparty', 'Hayati party', ?, '2026-11-01')", [$ch]);
        self::assertSame(['OO1: money channel hayativapes has a sale order placed before its money day 2026-11-10: 5001',
            'OO6: money channel hayativapes is the shop of delivery party hyparty from before its money day 2026-11-10'], $oo());
        // switched off: the HY12 rules as before
        $this->setting('profit.money_from_hayativapes', '');
        self::assertSame(['OO1: orders_only channel hayativapes has a sale order 5001', 'OO2: orders_only channel hayativapes has an order snapshot 5001',
            'OO6: orders_only channel hayativapes is the shop of delivery party hyparty'], $oo());
        // put right (the invariants run after the test)
        $this->setting('profit.money_from_hayativapes', '2026-11-09');
        self::$db->exec("UPDATE delivery_party SET channel_from = '2026-11-09' WHERE code = 'hyparty'");
        self::assertSame([], $oo());
    }

    /**
     * Round 2 (Codex 1, A-H3): the money cutoff holds in the import SERVICE whatever the tool asked (--allow-unreserved passes no boundary) and
     * again when the money job works a queued snapshot out (the day moved after it was taken: refused, nothing written); the job reads the
     * switch under a shared lock, so a change of the switch waits for it (a row lock held elsewhere: the order is left for the next run).
     */
    public function testTheMoneyCutoffHoldsInTheImportServiceAndAtTheMoneyJob(): void
    {
        [$hy, $key] = $this->woo();
        $ch = (int) $hy->channelId;
        $this->setting('profit.money_from_hayativapes', '2026-11-01');
        $a = $this->item('legacy');
        $b = $this->item('legacy');
        // the day file of 31 Oct with no boundary from the tool (--allow-unreserved): refused whole by the service
        $dir = sys_get_temp_dir() . '/cw1230-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        $path = "{$dir}/snapshots_hayativapes_2026-10-31.jsonl";
        $sum = "{$dir}/snapshots_hayativapes_2026-10-31.sum";
        try {
            $o = ['ref' => '4999'] + self::body(self::code($a), self::code($b), ['order_no' => '4999', 'placed_at' => '2026-10-31T12:00:00Z', 'paid_at' => '2026-10-31T12:01:00Z']);
            $text = json_encode($o, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
            file_put_contents($path, $text);
            file_put_contents($sum, json_encode(['channel' => 'hayativapes', 'day' => '2026-10-31', 'orders' => 1, 'lines' => 5, 'goods_inc' => 2000, 'delivery_inc' => 399,
                'file_sha256' => hash('sha256', $text)], JSON_THROW_ON_ERROR));
            $r = (new SnapshotImport(self::$db))->file('hayativapes', $path, false, static function (string $m): void {
            }, null);
            self::assertSame([1, 0], [$r['file_refused'], $r['results']['stored']]);
            self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM sale_order WHERE channel_id = ?', [$ch]));
        } finally {
            foreach ([$path, $sum] as $f) {
                if (is_file($f)) {
                    unlink($f);
                }
            }
            rmdir($dir);
        }
        // the API takes an order of 2 Nov; the switch is moved to 3 Nov before the money job works it out (it holds none of the shop's orders yet, so
        // the setting allows it): the job refuses it, nothing written
        self::assertSame('stored', self::data($this->call('PUT', '/v1/orders/5002/snapshot', $key,
            self::body(self::code($a), self::code($b), ['order_no' => '5002', 'placed_at' => '2026-11-02T09:00:00Z', 'paid_at' => '2026-11-02T09:01:00Z'])))['result']);
        (new Settings(self::$db))->checkRule('profit.money_from_hayativapes', '2026-11-03');
        $this->setting('profit.money_from_hayativapes', '2026-11-03');
        $r = (new OrderSnapshots(self::$db))->applyQueued();
        self::assertSame([0, 1], [$r['applied'], $r['refused']]);
        // round 3 (A3-M1): kept apart as DEFERRED (the cutoff), never lost: the day moved back, the money job takes it again by itself
        self::assertStringStartsWith('deferred_cutoff', (string) self::$db->value("SELECT error FROM order_snapshot_queue WHERE channel_id = ? AND order_ref = '5002'", [$ch]));
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM sale_order WHERE channel_id = ?', [$ch]));
        self::assertSame(['applied' => 0, 'refused' => 0], array_intersect_key((new OrderSnapshots(self::$db))->applyQueued(), ['applied' => 1, 'refused' => 1]),
            'still before the day: left deferred, not tried again');
        $this->setting('profit.money_from_hayativapes', '2026-11-01');
        self::assertSame(1, (new OrderSnapshots(self::$db))->applyQueued()['applied'], 'the day moved back: worked out');
        self::assertSame('2026-11-02', (string) self::order($ch, '5002')['day']);
        self::$db->exec("DELETE FROM order_snapshot_queue WHERE channel_id = ? AND order_ref = '5002'", [$ch]);
        $this->setting('profit.money_from_hayativapes', '2026-11-02');
        // serialised with a change of the switch: while another session holds the setting's row (a change being saved), the job waits for it
        $b4 = self::body(self::code($a), self::code($b), ['order_no' => '5004', 'placed_at' => '2026-11-04T09:00:00Z', 'paid_at' => '2026-11-04T09:01:00Z']);
        $b4['lines'] = array_map(static fn (array $l): array => ['line_id' => '4' . $l['line_id']] + $l, $b4['lines']); // its own Woo line ids
        self::assertSame('stored', self::data($this->call('PUT', '/v1/orders/5004/snapshot', $key, $b4))['result']);
        $other = \CW\Tests\Support\TestDb::connect();
        $other->pdo()->beginTransaction();
        $other->value("SELECT value_json FROM app_setting WHERE setting_key = 'profit.money_from_hayativapes' FOR UPDATE");
        try {
            self::$db->exec('SET SESSION innodb_lock_wait_timeout = 1');
            $r = (new OrderSnapshots(self::$db, null, null, 1))->applyQueued();
            self::assertSame([0, 1], [$r['applied'], $r['busy']], 'left for the next run, never worked out past a change being saved');
        } finally {
            $other->pdo()->rollBack();
            self::$db->exec('SET SESSION innodb_lock_wait_timeout = 50');
        }
        self::assertSame(1, (new OrderSnapshots(self::$db))->applyQueued()['applied']);
    }

    /** Round 2 (A-M4): a later snapshot that names ANOTHER CW code on a line (the history's code, then the live one) takes that code's item and cost. */
    public function testALineWhoseCodeChangesTakesTheNewCodesItemAndCost(): void
    {
        [$hy] = $this->woo();
        $ch = (int) $hy->channelId;
        $this->setting('profit.money_from_hayativapes', '2026-11-01');
        $a = $this->item('legacy');
        $b = $this->item('legacy');
        $c = $this->item('legacy');
        self::price($a, 20000);
        self::price($b, 15000);
        self::price($c, 50000);
        $s = new OrderSnapshots(self::$db);
        $s->store($ch, '5001', self::body(self::code($a), self::code($b)), 'api');
        self::assertSame([$a, 20000], array_map('intval', array_values((array) self::$db->one("SELECT sku_id, unit_cost_e4 FROM sale_line WHERE channel_id = ? AND line_id = '101001'", [$ch]))));
        // the live snapshot names item C on the first Woo line's units: their item and cost follow; the other lines keep theirs
        $live = self::body(self::code($c), self::code($b), ['version' => 105]);
        $s->store($ch, '5001', $live, 'api');
        self::assertSame([$c, 50000], array_map('intval', array_values((array) self::$db->one("SELECT sku_id, unit_cost_e4 FROM sale_line WHERE channel_id = ? AND line_id = '101001'", [$ch]))));
        self::assertSame([$b, 15000], array_map('intval', array_values((array) self::$db->one("SELECT sku_id, unit_cost_e4 FROM sale_line WHERE channel_id = ? AND line_id = '102001'", [$ch]))));
        self::assertSame(3 * 500 + 2 * 150, (int) self::$db->value("SELECT cost FROM sale_order WHERE channel_id = ? AND order_ref = '5001'", [$ch]));
        self::assertRebuilds($ch, '2026-11-09');
    }

    /** Round 2 (A-M10): the switch is never moved after the day its Royal Mail party is linked from, nor emptied while the party is linked. */
    public function testTheSwitchIsNeverMovedPastItsPartysLinkDay(): void
    {
        [$hy] = $this->woo();
        $ch = (int) $hy->channelId;
        $this->setting('profit.money_from_hayativapes', '2026-11-01');
        self::$db->exec("INSERT INTO delivery_party (code, name, channel_id, channel_from) VALUES ('hayativapes', 'Hayati Vapes', ?, '2026-11-01')", [$ch]);
        $s = new Settings(self::$db);
        self::assertSame('bad_value', self::refused(static fn () => $s->checkRule('profit.money_from_hayativapes', '2026-11-02')));
        self::assertSame('bad_value', self::refused(static fn () => $s->checkRule('profit.money_from_hayativapes', '')));
        $s->checkRule('profit.money_from_hayativapes', '2026-11-01');
        $s->checkRule('profit.money_from_hayativapes', '2026-10-30');
        self::$db->exec("UPDATE delivery_party SET channel_id = NULL, channel_from = NULL WHERE code = 'hayativapes'");
        $s->checkRule('profit.money_from_hayativapes', '2026-11-02');
    }

    /**
     * Round 2 (A-L11; the report's a and c): no rate and no figure from the shop is "fee not known", never a 0 fee: on the order's row, the order's
     * page, Real profit and the Dashboard's rows; a money channel's fee line reads "payment fee"; the order page lists a label its reference put on it.
     */
    public function testAFeeNotKnownIsSaidAndAMoneyShopsFeeIsAPaymentFee(): void
    {
        [$ex] = $this->woo('eluxsalt', 'Elux Salt');
        $ch = (int) $ex->channelId;
        $this->setting('profit.money_from_eluxsalt', '2026-12-03');
        $a = $this->item('legacy');
        $b = $this->item('legacy');
        $body = self::body(self::code($a), self::code($b), ['order_no' => '7001', 'gateway' => 'viva', 'placed_at' => '2026-12-05T10:00:00Z', 'paid_at' => '2026-12-05T10:01:00Z']);
        unset($body['payment_fee_pence']);
        $s = new OrderSnapshots(self::$db);
        $s->store($ch, '7001', $body, 'api');
        self::assertSame(['0', '1'], [(string) self::order($ch, '7001')['pay_fee'], (string) self::order($ch, '7001')['pay_fee_unknown']]);
        self::assertSame(['state' => 'unknown', 'fee' => 0, 'base' => 2399, 'rate' => null, 'month' => null], (new ProfitViews(self::$db))->order($ch, '7001')['gp']);
        $this->setting('profit.real_from_eluxsalt', '2026-12-05');
        $row = array_values(array_filter((new ExpenseViews(self::$db))->realProfit('2026-12-01', '2026-12-31', null, false), static fn (array $r): bool => $r['code'] === 'eluxsalt'))[0];
        self::assertSame([true, 1, true, 0], [$row['pay'], $row['fee_unknown'], $row['gp_on'], $row['gp']], 'Real profit: a payment fee line, 1 order with its fee not known');
        self::assertTrue($row['fee_all_unknown'], 'round 3 (A3-L1): every order of the days with its fee not known: no amount, "Fee not known"');
        // with a rate: known (estimated) everywhere
        $this->setting('profit.card_rate_eluxsalt', '1.5');
        MoneyFees::catchUp(self::$db, $s);
        self::assertSame('0', (string) self::order($ch, '7001')['pay_fee_unknown']);
        $row = array_values(array_filter((new ExpenseViews(self::$db))->realProfit('2026-12-01', '2026-12-31', null, false), static fn (array $r): bool => $r['code'] === 'eluxsalt'))[0];
        self::assertSame([0, 36, false], [$row['fee_unknown'], $row['gp'], $row['fee_all_unknown']]);
        // round 3 (A3-L1): a fee the shop reports as 0 is a known 0 on the order's page (a row of 0.00), never "none"
        [$hy] = $this->woo();
        $this->setting('profit.money_from_hayativapes', '2026-11-01');
        $s->store((int) $hy->channelId, '5001', ['payment_fee_pence' => 0] + self::body(self::code($a), self::code($b)), 'api');
        self::assertSame(['state' => 'actual', 'fee' => 0, 'base' => 2399, 'rate' => null, 'month' => null], (new ProfitViews(self::$db))->order((int) $hy->channelId, '5001')['gp']);
        // the words: a money shop's fee is a payment fee, the order's page lists a label by its reference
        foreach (['real_pay', 'pay_table', 'pay_order_unknown', 'real_fee_unknown', 'by_reference_line'] as $w) {
            self::assertArrayHasKey($w, \CW\Ui\Words::PROFIT, $w);
        }
    }

    /**
     * Final review (A5-H1): the API's intake and a change of the money switch never cross. A switch-off is refused while CW holds a snapshot of the
     * shop it has answered `stored` and not worked out yet (its queue row); the intake reads the switch under a shared lock in its own transaction
     * (a change being saved, holding the setting's row: the intake waits, then answers busy, never `stored` past it).
     */
    public function testTheIntakeAndASwitchChangeNeverCross(): void
    {
        [$hy, $key] = $this->woo();
        $ch = (int) $hy->channelId;
        $this->setting('profit.money_from_hayativapes', '2026-11-01');
        $a = $this->item('legacy');
        $b = $this->item('legacy');
        self::assertSame('stored', self::data($this->call('PUT', '/v1/orders/5001/snapshot', $key, self::body(self::code($a), self::code($b))))['result']);
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM sale_order WHERE channel_id = ?', [$ch]), 'answered stored, not worked out yet');
        $s = new Settings(self::$db);
        self::assertSame('bad_value', self::refused(static fn () => $s->checkRule('profit.money_from_hayativapes', '')), 'never off while a stored snapshot waits');
        // a change of the switch being saved (its row held): the intake waits for it and answers busy (the shop sends again), nothing stored
        $b2 = self::body(self::code($a), self::code($b), ['order_no' => '5002']);
        $b2['lines'] = array_map(static fn (array $l): array => ['line_id' => '2' . $l['line_id']] + $l, $b2['lines']);
        $other = \CW\Tests\Support\TestDb::connect();
        $other->pdo()->beginTransaction();
        $other->value("SELECT value_json FROM app_setting WHERE setting_key = 'profit.money_from_hayativapes' FOR UPDATE");
        try {
            $r = $this->call('PUT', '/v1/orders/5002/snapshot', $key, $b2);
            self::envelope($r, 503, 'busy');
        } finally {
            $other->pdo()->rollBack();
        }
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM order_snapshot_queue WHERE channel_id = ? AND order_ref = '5002'", [$ch]));
        self::assertSame('stored', self::data($this->call('PUT', '/v1/orders/5002/snapshot', $key, $b2))['result'], 'once the change is saved: taken');
        // worked out: the switch still cannot go off (the orders are CW's now)
        self::assertSame(2, (new OrderSnapshots(self::$db))->applyQueued()['applied']);
        self::assertSame('bad_value', self::refused(static fn () => $s->checkRule('profit.money_from_hayativapes', '')));
    }
}
