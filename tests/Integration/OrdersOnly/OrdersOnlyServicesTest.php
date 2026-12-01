<?php

declare(strict_types=1);

namespace CW\Tests\Integration\OrdersOnly;

use CW\Admin\Sites;
use CW\Caller;
use CW\ChannelAdmin;
use CW\CwException;
use CW\Invariants;
use CW\Items\ItemOwners;
use CW\Mapping\DecisionService;
use CW\Ops\ChannelHealth;
use CW\Profit\DeliveryBills;
use CW\Profit\ErpSalesImport;
use CW\Profit\GpFees;
use CW\Profit\OrderSnapshots;
use CW\Profit\PaypalFees;
use CW\Profit\ProfitViews;
use CW\Profit\SnapshotImport;
use CW\Reorder\SalesHistoryImport;
use CW\Reports\ReportViews;
use CW\Settings;
use CW\SiteWriter\SiteModes;
use CW\Tests\Support\StockTestCase;
use CW\Ui\Controller\DispatchController;
use CW\Ui\ReservationViews;
use CW\Ui\SalesViews;
use CW\Ui\Words;

/**
 * CW-1145 (0089, docs/decisions.md HY4, HY7, HY8, HY11, HY12; PLAN v3 4.1-4.4, 9 "CW"; the owner's Q3): the kind refused IN THE SERVICES
 * (each a negative test: a delivery bill's shop, the selling-mode switch and its `*`, the card fees' shops and their first shop, a PayPal
 * shop list, the site writer and relay, the settings that name shops, order snapshots, the ERP sales and sales-history imports, the
 * own-items shop, a person's decision on its listing); create_channel's kind and its refusal of a code a PayPal list names (the PayPal
 * signature unchanged by `hayativapes`, changed by `hayati`); the pages that leave it out (Sites, Stock by Store, profit stores, health);
 * the new invariants; and Hayati's paid orders on the EXISTING Dispatch "paid, not sent" list, late after the setting's hours.
 * Literals for everything the release adds, so the file runs on the base and fails there on its assertions.
 */
final class OrdersOnlyServicesTest extends StockTestCase
{
    /** @var array<string, ?string> setting key => value to put back (null: the test added the row, removed again) */
    private array $restore = [];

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
        self::$db->exec('INSERT INTO app_setting (setting_key, value_type, value_json, provisional, decision, description) VALUES (?, \'string\', JSON_QUOTE(?), 0, \'T\', \'test\') '
            . 'ON DUPLICATE KEY UPDATE value_json = JSON_QUOTE(?)', [$key, $value, $value]);
    }

    private function hayati(string $mode = 'shadow'): Caller
    {
        $c = $this->site('hayativapes', $mode);
        self::$db->exec("UPDATE channel SET kind = 'orders_only', name = 'Hayati Vapes' WHERE id = ?", [$c->channelId]);
        return $c;
    }

    private static function code(int $sku): string
    {
        return (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$sku]);
    }

    private static function person(): Caller
    {
        $id = (int) self::$db->insert("INSERT INTO staff_user (username, display_name, email, password_hash, is_active) VALUES ('hy', 'HY', 'hy@test.example', 'x', 1)");
        return Caller::staff($id);
    }

    /** @return string the error code $fn threw (fails when it threw nothing; another failure: its class and message) */
    private static function refused(callable $fn): string
    {
        try {
            $fn();
        } catch (CwException $e) {
            return $e->errorCode;
        } catch (\Throwable $e) {
            return get_class($e) . ': ' . $e->getMessage();
        }
        self::fail('expected a refusal, nothing was refused');
    }

    // ---- create_channel: the kind and the PayPal codes (HY1, HY11; PLAN 4.1, 4.4) ---------------------------------------------------

    public function testTheChannelIsMadeOrdersOnlyAndACodeAPaypalListNamesIsRefusedWhileThePaypalSignatureStays(): void
    {
        $this->site('vapeandgo');
        $this->site('electrofag');
        $sig = static fn (): string => PaypalFees::formsSig(PaypalFees::accountShops(self::$db, 'vapeandgo'));
        $before = $sig();
        $made = (new ChannelAdmin(self::$db))->create('hayativapes', 'Hayati Vapes', 'MAIN', ['127.0.0.1'], 'off', 2400, [], 'orders_only');
        self::assertSame('orders_only', self::$db->value('SELECT kind FROM channel WHERE id = ?', [$made['id']]));
        self::assertSame('site', self::$db->value("SELECT kind FROM channel WHERE code = 'vapeandgo'"), 'every other channel stays a site');
        self::assertSame($before, $sig(), 'the PayPal signature does not move when hayativapes is made');
        // a channel with the code `hayati` WOULD change it (shown in a transaction that is rolled back) ...
        self::$db->pdo()->beginTransaction();
        self::$db->exec("INSERT INTO channel (code, name, mode) VALUES ('hayati', 'H', 'off')");
        $changed = $sig();
        self::$db->pdo()->rollBack();
        self::assertNotSame($before, $changed);
        // ... so create_channel refuses it
        self::assertSame('paypal_shop_code', self::refused(static fn () => (new ChannelAdmin(self::$db))->create('hayati', 'Hayati', 'MAIN', [], 'off')));
        self::assertNull(self::$db->value("SELECT id FROM channel WHERE code = 'hayati'"));
        // an orders_only channel takes no site writer and no relay
        self::assertSame('orders_only_channel', self::refused(static fn () => (new ChannelAdmin(self::$db))->configure('hayativapes', null, null, 'test', true, true)));
        self::assertSame('orders_only_channel', self::refused(static fn () => (new ChannelAdmin(self::$db))->configure('hayativapes', null, null, 'test', false, null, ['erp_sale'])));
        self::assertSame(0, (int) self::$db->value("SELECT site_writer FROM channel WHERE code = 'hayativapes'"));
        // a PayPal shop list naming it is refused when read
        $this->setting('profit.paypal_shops_vapeandgo', 'vapeandgo,electrofag,hayativapes');
        $this->setting('profit.paypal_form_hayativapes', '^hv-([0-9]{1,6})$');
        self::assertSame('paypal_bad_shops', self::refused(static fn () => PaypalFees::accountShops(self::$db, 'vapeandgo')));
    }

    // ---- the services refuse the kind (HY7) -----------------------------------------------------------------------------------------

    public function testEveryWebsiteServiceRefusesTheKind(): void
    {
        $vpg = $this->site('vapeandgo');
        $hy = $this->hayati();
        $db = self::$db;
        // a delivery bill's shop
        $shop = new \ReflectionMethod(DeliveryBills::class, 'accountShop');
        self::assertSame('orders_only_channel', self::refused(static fn () => $shop->invoke(null, $db, 'dpd', '9990001', [], $hy->channelId)));
        // the selling-mode switch: "every website" leaves it out; by name it is refused
        $sku = $this->item('legacy');
        $who = self::person();
        $r = (new SiteModes($db))->set($who, $sku, 'From-Warehouse', ['*'], '', 'every website for the test');
        self::assertSame(['vapeandgo'], $r['changed']);
        self::assertSame(0, (int) $db->value('SELECT COUNT(*) FROM item_channel_mode WHERE channel_id = ?', [$hy->channelId]));
        self::assertSame('orders_only_channel', self::refused(static fn () => (new SiteModes($db))->set($who, $sku, 'In-Stock', ['hayativapes'], '', 'by name for the test')));
        // the card fees: never a shop of an account, never its first shop
        $this->setting('profit.gp_shops_vpg_online', 'hayativapes,vapeandgo');
        $cfg = GpFees::readConfig($db)['vpg_online'];
        self::assertSame($vpg->channelId, $cfg['main']);
        self::assertNotContains($hy->channelId, $cfg['shops']);
        // the settings that name shops
        $settings = new Settings($db);
        foreach (['site_writer.receipt_mode_sites' => 'vapeandgo,hayativapes', 'profit.paypal_shops_vapeandgo' => 'vapeandgo,hayativapes',
            'profit.gp_shops_ef_online' => 'hayativapes', 'stock.own_items_shop' => 'hayativapes'] as $key => $value) {
            self::assertSame('orders_only_channel', self::refused(static fn () => $settings->checkRule($key, $value)), $key);
        }
        // order snapshots (the API path and the day files), the ERP sales import, the sales history
        self::assertSame('orders_only_channel', self::refused(static fn () => (new OrderSnapshots($db))->accept($hy->channelId, 'W1', ['version' => 1], 'api', true)));
        self::assertSame('orders_only_channel', self::refused(static fn () => (new SnapshotImport($db))->file('hayativapes', '/nonexistent/x.jsonl', true, static function (): void {
        })));
        self::assertSame('orders_only_channel', self::refused(static fn () => (new ErpSalesImport($db))->run('/nonexistent', 'hayativapes', null, null, false, static function (): void {
        })));
        self::assertSame('orders_only_channel', self::refused(static fn () => (new SalesHistoryImport($db))->import(Caller::system('test'), 'hayativapes', '/nonexistent/m.json', true)));
        // the own-items shop: a setting naming it names no shop
        $this->setting('stock.own_items_shop', 'hayativapes');
        self::assertNull(ItemOwners::shop($db));
        // a person's (or the system's) decision on its listing: CW links those itself
        $l = $this->listing($hy, self::code($sku), $sku);
        self::assertSame('orders_only_listing', self::refused(static fn () => (new DecisionService($db))->decide(Caller::system('matching'),
            ['action' => 'suggest', 'listing_id' => $l, 'expected_map_version' => 0, 'sku_id' => $sku])));
    }

    /** R1 (Codex #7): the listing intake refuses an orders_only channel in the service itself: the push, the import (CLI too), the state-only load. */
    public function testTheListingIntakeRefusesTheKindInTheServiceAndTheCli(): void
    {
        $hy = $this->hayati();
        $db = self::$db;
        $one = [['variant_id' => 'CW-000001', 'product_title' => 'X', 'variant_title' => 'Y', 'barcodes' => [], 'price' => '1.00']];
        $svc = new \CW\Mapping\ListingIngestService($db);
        self::assertSame('orders_only_channel', self::refused(static fn () => $svc->push($hy, $one)));
        self::assertSame('orders_only_channel', self::refused(static fn () => $svc->ingest(Caller::system('import_listings'), $hy->channelId, $one)));
        self::assertSame('orders_only_channel', self::refused(static fn () => $svc->stateOnly(Caller::system('import_listings'), $hy->channelId, $one,
            new \DateTimeImmutable('2026-09-26 10:00:00', new \DateTimeZone('UTC')), false)));
        self::assertSame('orders_only_channel', self::refused(static fn () => \CW\Mapping\ListingIngestService::recordFirstLoad($db, $hy->channelId)));
        self::assertSame('orders_only_channel', self::refused(static fn () => (new \CW\Mapping\StoreChoices($db))->receive($hy, [['variant_id' => 'CW-000001']])));
        // the command line: bin/import_listings.php for the channel refuses, nothing is made
        $dir = sys_get_temp_dir() . '/cw-hylist-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        $file = "{$dir}/hayati_listings_20260926T100000Z.jsonl.gz";
        file_put_contents($file, gzencode(json_encode(['site' => 'hayativapes', 'variant_id' => 9001, 'product_id' => 9001, 'product_title' => 'Product 9001',
            'variant_title' => 'Variant 9001', 'brand' => 'Acme', 'barcodes' => [], 'attributes' => [], 'price' => 4.99, 'units_30d' => 1, 'units_365d' => 2], JSON_THROW_ON_ERROR) . "\n"));
        $root = dirname(__DIR__, 3);
        $p = proc_open([PHP_BINARY, '-d', 'memory_limit=256M', "{$root}/bin/import_listings.php", '--db=' . \CW\Tests\Support\TestDb::name(), '--admin', '--channel=hayativapes',
            "--file={$file}"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        self::assertIsResource($p);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($p);
        @unlink($file);
        @rmdir($dir);
        self::assertNotSame(0, $code, $out . $err);
        self::assertStringContainsString('orders_only', $err);
        self::assertSame(0, (int) $db->value('SELECT COUNT(*) FROM channel_listing WHERE channel_id = ?', [$hy->channelId]), 'nothing made');
    }

    // ---- the pages leave it out (HY8) -----------------------------------------------------------------------------------------------

    public function testThePagesThatListWebsitesLeaveItOutAndHealthSaysWhatItNeeds(): void
    {
        $vpg = $this->site('vapeandgo', 'live');
        $hy = $this->hayati('live');
        $sites = [];
        foreach ((new Sites(self::$db))->all() as $s) {
            self::assertArrayHasKey('kind', $s);
            $sites[$s['code']] = $s['kind'];
        }
        self::assertSame(['hayativapes' => 'orders_only', 'vapeandgo' => 'site'], $sites);
        self::assertArrayHasKey('feed_not_used', Words::SITES, 'the Websites page says its feed is not used');
        self::assertSame(['vapeandgo'], array_column((new ReportViews(self::$db))->stores(), 'code'), 'Stock by Store');
        self::assertSame(['vapeandgo'], array_column((new ProfitViews(self::$db))->stores(), 'code'), 'the profit pages\' shops');
        // health: both behind the feed at their heartbeat; only the website is feed_lag (an orders_only shop reads no feed)
        self::$db->exec("INSERT INTO stock_change (sku_id, reason, created_at) VALUES (NULL, 'test', NOW(6) - INTERVAL 1 HOUR)");
        foreach ([$vpg, $hy] as $c) {
            self::$db->exec("INSERT INTO channel_health (channel_id, received_at, site_mode, dead_letters, last_seq) VALUES (?, NOW(6), 'live', 0, 0)", [$c->channelId]);
        }
        $problems = static fn (): array => array_map(static fn (array $p): string => $p['problem'] . ':' . $p['channel'],
            (new ChannelHealth(self::$db))->problems(null, 180, ['feed_lag' => 60]));
        self::assertSame(['feed_lag:vapeandgo'], $problems());
        // an item code it could not link: `hayati_item`, with the codes, units and age
        self::$db->exec("INSERT INTO orders_only_exception (channel_id, order_key, order_ref, item_code, reason, units, first_seen_at, last_seen_at) "
            . "VALUES (?, 'W1', 'W1.1', 'CW-999999', 'unknown_item', 2, NOW(6) - INTERVAL 2 HOUR, NOW(6))", [$hy->channelId]);
        self::assertSame(['hayati_item:hayativapes', 'feed_lag:vapeandgo'], $problems());
        $p = (new ChannelHealth(self::$db))->problems(null, 180, [])[0];
        self::assertSame(['hayati_item', 1, 2, 'CW-999999'], [$p['problem'], $p['data']['open'], $p['data']['units'], $p['data']['codes']]);
        self::assertEqualsWithDelta(120, $p['data']['oldest_min'], 1, 'its age in minutes');
    }

    /** PLAN 6.6: units the connector flagged for a person, in its heartbeat, older than 60 minutes: an alert each run of the health check. */
    public function testUnitsTheConnectorFlaggedForAnHourAreAnAlert(): void
    {
        $hy = $this->hayati('shadow');
        $beat = static fn (int $units, int $age) => self::$db->exec("INSERT INTO channel_health (channel_id, received_at, site_mode, dead_letters, payload) "
            . "VALUES (?, NOW(6), 'shadow', 0, JSON_OBJECT('flagged_units', ?, 'flagged_oldest_age_sec', ?))", [$hy->channelId, $units, $age]);
        $problems = static fn (): array => array_column((new ChannelHealth(self::$db))->problems(null, 180, []), 'problem');
        $beat(3, 3500);
        self::assertSame([], $problems(), 'under an hour: nothing yet');
        $beat(3, 3700);
        self::assertSame(['hayati_flagged'], $problems());
        $p = (new ChannelHealth(self::$db))->problems(null, 180, [])[0];
        self::assertSame(['units' => 3, 'age' => 3700], $p['data']);
        $beat(0, 0);
        self::assertSame([], $problems(), 'cleared by the next heartbeat');
    }

    // ---- the invariants (HY12) ------------------------------------------------------------------------------------------------------

    public function testTheInvariantsFindAWebsitesRowOnAnOrdersOnlyChannel(): void
    {
        $hy = $this->hayati();
        $sku = $this->item('strict', 5);
        self::assertSame([], Invariants::check(self::$db));
        $l = $this->listing($hy, 'CW-LOOSE', null);
        self::$db->exec('UPDATE channel SET site_writer = 1 WHERE id = ?', [$hy->channelId]);
        self::$db->exec("INSERT INTO delivery_party (code, name, channel_id) VALUES ('hyparty', 'Hayati party', ?)", [$hy->channelId]);
        $res = self::$db->insert("INSERT INTO reservation (channel_id, order_ref, status, attempt, origin, committed_at) VALUES (?, 'W9.1', 'committed', 1, 'unreserved', NOW(6))",
            [$hy->channelId]);
        self::$db->exec("INSERT INTO reservation_unit (channel_id, unit_id, reservation_id, listing_id, sku_id, units_per_item, warehouse_id, state) VALUES (?, 'W9.1.1', ?, ?, NULL, 1, ?, 'allocated')",
            [$hy->channelId, $res, $l, self::warehouseId('MAIN')]);
        $v = implode("\n", Invariants::check(self::$db));
        self::assertStringContainsString('OO3: orders_only channel hayativapes has the site writer on', $v);
        self::assertStringContainsString('OO6: orders_only channel hayativapes is the shop of delivery party hyparty', $v);
        self::assertStringContainsString('OO7: orders_only channel hayativapes: listing CW-LOOSE is unmapped', $v);
        self::assertStringContainsString('OO8: orders_only channel hayativapes: unit W9.1.1 is allocated with no item', $v);
        // put right (the next test starts clean; the invariants run after this one)
        self::$db->exec('DELETE FROM reservation_unit WHERE reservation_id = ?', [$res]);
        self::$db->exec('DELETE FROM reservation WHERE id = ?', [$res]);
        self::$db->exec("DELETE FROM delivery_party WHERE code = 'hyparty'");
        self::$db->exec('UPDATE channel SET site_writer = 0 WHERE id = ?', [$hy->channelId]);
        self::$db->exec('UPDATE channel_listing SET sku_id = ?, status = \'mapped\' WHERE id = ?', [$sku, $l]);
    }

    /** A2 (the lead): OO1, OO2, OO4, OO5 each found on a planted website row, none on clean data. */
    public function testTheInvariantsFindASaleSnapshotDeliveryBillCardFeeAndPaypalRowOnAnOrdersOnlyChannel(): void
    {
        $hy = $this->hayati();
        $ch = $hy->channelId;
        $oo = static fn (string $no): array => array_values(array_filter(Invariants::check(self::$db), static fn (string $v): bool => str_starts_with($v, $no . ':')));
        foreach (['OO1', 'OO2', 'OO4', 'OO5'] as $no) {
            self::assertSame([], $oo($no), "{$no}: clean data");
        }
        $hash = str_repeat('a', 64);
        // OO1 a sale order
        self::$db->exec("INSERT INTO sale_order (channel_id, order_ref, order_no, paid_at, day, vat_bp, snapshot_version, first_at, updated_at) "
            . "VALUES (?, 'W1', '1', UTC_TIMESTAMP(6), CURDATE(), 2000, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))", [$ch]);
        self::assertSame(['OO1: orders_only channel hayativapes has a sale order W1'], $oo('OO1'));
        // OO2 an order snapshot, stored and queued
        self::$db->exec("INSERT INTO order_snapshot (channel_id, order_ref, version, body_hash, body, source, first_at, stored_at) "
            . "VALUES (?, 'W2', 1, ?, JSON_OBJECT(), 'api', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))", [$ch, $hash]);
        self::$db->exec("INSERT INTO order_snapshot_queue (channel_id, order_ref, version, body_hash, body, source, first_at, queued_at) "
            . "VALUES (?, 'W3', 1, ?, JSON_OBJECT(), 'api', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))", [$ch, $hash]);
        self::assertSame(['OO2: orders_only channel hayativapes has an order snapshot W2', 'OO2: orders_only channel hayativapes has a queued order snapshot W3'], $oo('OO2'));
        // OO4 a delivery bill
        $bill = (int) self::$db->insert("INSERT INTO carrier_invoice (carrier, account, invoice_no, period_from, period_to, channel_id, net_pence, vat_pence, gross_pence, "
            . "line_count, file_sha256, status, uploaded_actor, uploaded_at) VALUES ('dpd', 'HY1', 'INV1', CURDATE(), CURDATE(), ?, 0, 0, 0, 0, ?, 'live', 'test', UTC_TIMESTAMP(6))",
            [$ch, $hash]);
        self::assertSame(["OO4: orders_only channel hayativapes is billed by delivery bill {$bill}"], $oo('OO4'));
        // OO5 a card fee of an order and a PayPal row
        self::$db->exec("INSERT INTO gp_fee_order (channel_id, order_ref, account, day, base_pence, state, fee_pence, updated_at) "
            . "VALUES (?, 'W1', 'vpg_online', CURDATE(), 100, 'off', 0, UTC_TIMESTAMP(6))", [$ch]);
        $run = (int) self::$db->insert("INSERT INTO paypal_run (account, channel_id, kind, from_day, to_day, actor, started_at) VALUES ('vapeandgo', ?, 'nightly', CURDATE(), CURDATE(), "
            . "'test', UTC_TIMESTAMP(6))", [$ch]);
        $txn = (int) self::$db->insert("INSERT INTO paypal_txn (account, channel_id, txn_id, event_code, status, initiated_at, day, currency, amount_pence, invoice_state, "
            . "custom_state, kind, count_state, first_run, last_run, read_at, changed_at) VALUES ('vapeandgo', ?, 'TXHY1', 'T0006', 'S', UTC_TIMESTAMP(6), CURDATE(), 'GBP', 100, "
            . "'none', 'none', 'ignore', 'not_counted', ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))", [$ch, $run, $run]);
        self::assertSame(['OO5: orders_only channel hayativapes has a card fee of order W1', "OO5: orders_only channel hayativapes has PayPal row {$txn}"], $oo('OO5'));
        // put right (the invariants run after the test)
        foreach (['DELETE FROM paypal_txn', 'DELETE FROM paypal_run', 'DELETE FROM gp_fee_order', 'DELETE FROM carrier_invoice', 'DELETE FROM order_snapshot_queue',
            'DELETE FROM order_snapshot', 'DELETE FROM sale_order'] as $sql) {
            self::$db->exec($sql . ' WHERE channel_id = ?', [$ch]);
        }
        foreach (['OO1', 'OO2', 'OO4', 'OO5'] as $no) {
            self::assertSame([], $oo($no), "{$no}: clean again");
        }
    }

    // ---- the owner's Q3: Hayati's paid orders on the EXISTING Dispatch list ----------------------------------------------------------

    public function testHayatisPaidOrdersShowOnTheDispatchListAndAreLateAfterTheSettingsHours(): void
    {
        $vpg = $this->site('vapeandgo');
        $hy = $this->hayati();
        $a = $this->item('strict', 10);
        // paid at the stock tests' clock (26 Sep 2026): far longer ago than sales.late_hours
        $this->ok($this->commit($hy, 'W800.1', [self::line(self::code($a), 'W800.1.1', 'W800.1.2')], 'unreserved'));
        $this->assertBal(10, 2, 0, $a);
        $stores = array_column((new ReservationViews(self::$db))->stores(), 'code');
        self::assertContains('hayativapes', $stores, 'Dispatch lists every channel\'s paid orders');
        $views = new SalesViews(self::$db);
        $page = $views->waiting([$vpg->channelId, $hy->channelId], null, 50);
        self::assertCount(1, $page['ids']);
        self::assertSame(['orders' => 1, 'units' => 2], $views->waitingCounts([$hy->channelId])[$hy->channelId]);
        $row = $views->rows($page['ids'])[0];
        self::assertSame(['W800.1', 0, 2], [(string) $row['ref'], (int) $row['unlinked'], (int) $row['by_state']['allocated']], 'linked units, waiting to ship');
        self::assertTrue(DispatchController::isLate((string) $row['committed_at'], (int) SalesViews::settings(self::$db)['late_hours']));
        $late = $views->late([$hy->channelId => ['orders' => 1, 'units' => 2]], \CW\Clock::db(\CW\Clock::now()->modify('-24 hours')), 100);
        self::assertSame(1, $late[$hy->channelId]['late']);
    }
}
