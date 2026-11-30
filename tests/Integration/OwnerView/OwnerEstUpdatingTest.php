<?php

declare(strict_types=1);

namespace CW\Tests\Integration\OwnerView;

use CW\Caller;
use CW\Expenses\ExpenseViews;
use CW\Profit\DeliveryBills;
use CW\Profit\DeliveryEstimates;
use CW\Profit\ProfitDays;
use CW\Profit\ProfitViews;
use CW\Tests\Support\DpdCsv;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\RmFixtures;
use CW\Tests\Support\UiResponse;
use CW\Ui\Words;

/**
 * CW-1198 on CW-1197 round 8 (DE18, the lead 30 Nov): when the delivery estimate is "updating" (its cache or revision cannot be read), the
 * Dashboard, its waterfall, its day series and its downloads drop the estimate exactly as Real profit does: they still reconcile with Real profit
 * to the penny, no Dashboard figure keeps an estimate Real profit dropped, and the page says "updating". The fixture is CW-1197's own
 * (DeliveryEstimatesScreensTest): two DPD orders of 24 Nov, one billed, one waiting (its estimate).
 */
final class OwnerEstUpdatingTest extends KernelUiTestCase
{
    private int $vpg;
    private string $savedFrom = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->vpg = (int) $this->site('vapeandgo', 'live')->channelId;
        $fix = RmFixtures::account(self::$db, $this->vpg);
        $dpd = self::$db->insert("INSERT INTO carrier_account (carrier, account_no, name, bill_format, label_source, key_name, main_party_id, state) "
            . "VALUES ('dpd', '3012002', 'DPD (Vape and Go)', 'dpd_csv', 'connector', NULL, ?, 'active')", [$fix['vpg_party']]);
        self::$db->exec("INSERT INTO carrier_account_party (account_id, party_id, from_day) VALUES (?, ?, '2020-01-01')", [$dpd, $fix['vpg_party']]);
        DeliveryEstimates::$testClock = static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-11-30 12:00:00', new \DateTimeZone('UTC'));
        self::$db->exec("UPDATE app_setting SET value_json = CAST('1' AS JSON) WHERE setting_key = 'delivery.est_rate_min_parcels'");
        foreach (['1' => '6700000001', '2' => '6700000002'] as $ref => $t) {
            self::$db->exec('INSERT INTO sale_order (channel_id, order_ref, order_no, paid_at, day, vat_bp, delivery_ex, snapshot_version, first_at, updated_at) '
                . "VALUES (?, ?, ?, '2026-11-24 09:00:00', '2026-11-24', 2000, 416, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))", [$this->vpg, (string) $ref, '370000' . $ref]);
            self::$db->exec("INSERT INTO sale_parcel (channel_id, order_ref, parcel_ref, tracking_no, carrier, service_code, service, label_at, first_at, updated_at) "
                . "VALUES (?, ?, ?, ?, 'dpd', '12', 'DPD', '2026-11-24 10:00:00', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))", [$this->vpg, (string) $ref, 'odl:' . $ref, $t]);
        }
        (new DeliveryBills(self::$db))->upload(Caller::system('est_test'), 'dpd', DpdCsv::file([DpdCsv::line('24/11/2026', '6700000001/0', 376, ['money' => ['Revenue' => 376]])],
            ['invoice' => '62500001']));
        // the bill's upload rebuilt 24 Nov's profit day: its goods added (a real profit with goods, cost and delivery)
        self::$db->exec('INSERT INTO profit_day (channel_id, day, orders, units, sale_ex, cost, delivery_ex) VALUES (?, ?, 2, 2, 5000, 3000, 832) '
            . 'ON DUPLICATE KEY UPDATE sale_ex = sale_ex + 5000, cost = cost + 3000', [$this->vpg, '2026-11-24']);
        $this->savedFrom = (string) self::$db->value("SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = 'profit.real_from_vapeandgo'");
        self::$db->exec("UPDATE app_setting SET value_json = CAST('\"2026-11-01\"' AS JSON) WHERE setting_key = 'profit.real_from_vapeandgo'");
        self::$db->exec("UPDATE app_setting SET value_json = JSON_QUOTE('on') WHERE setting_key = 'delivery.est_mode'");
    }

    protected function tearDown(): void
    {
        self::$db->exec("UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = 'profit.real_from_vapeandgo'", [$this->savedFrom]);
        self::$db->exec("UPDATE app_setting SET value_json = JSON_QUOTE('off') WHERE setting_key = 'delivery.est_mode'");
        DeliveryEstimates::$testClock = null;
        DeliveryEstimates::markUpdating(false);
        parent::tearDown();
    }

    /** Real profit's own row and days of Vape and Go in November, as the app login reads them now. @return array{0: array<string, mixed>, 1: array<string, array<string, ?int>>, 2: bool} */
    private function realProfit(): array
    {
        DeliveryEstimates::markUpdating(false);
        $x = new ExpenseViews(self::$appDb);
        [$rows, $days] = ProfitDays::snapshot(self::$appDb, static fn (): array => [$x->realProfit('2026-11-01', '2026-11-30', null), $x->realProfitDays('2026-11-01', '2026-11-30', null)]);
        $updating = DeliveryEstimates::updating();
        DeliveryEstimates::markUpdating(false);
        $row = array_values(array_filter($rows, fn (array $r): bool => (int) $r['shop_id'] === $this->vpg))[0];
        return [$row, $days[$this->vpg] ?? [], $updating];
    }

    /** @return array<string, string> the CSV's rows by their first cell, the column $col */
    private static function csv(UiResponse $r, string $col): array
    {
        $lines = array_values(array_filter(explode("\n", str_replace("\r", '', $r->body)), static fn (string $l): bool => $l !== ''));
        $head = str_getcsv(ltrim((string) array_shift($lines), "\u{FEFF}"));
        $at = array_search($col, $head, true);
        self::assertNotFalse($at, "the column {$col}: " . implode(',', $head));
        $out = [];
        foreach ($lines as $l) {
            $c = str_getcsv($l);
            $out[(string) $c[0]] = (string) ($c[$at] ?? '');
        }
        return $out;
    }

    /** What the Dashboard shows of Real profit: its waterfall steps, the shops table's Real profit and the day series' (downloads). @return array{0: list<string>, 1: string, 2: array<string, string>} */
    private function dashboard(\CW\Tests\Support\KernelBrowser $web): array
    {
        $q = ['store' => (string) $this->vpg, 'period' => 'choose', 'from' => '2026-11-01', 'to' => '2026-11-30'];
        $page = $web->get('/ui/profit/dashboard', $q);
        self::assertSame(200, $page->status, $page->describe());
        $steps = [];
        foreach ((new \DOMXPath($page->dom()))->query("//*[contains(@class, 'wf-chart')]//title") ?: [] as $t) {
            $steps[] = trim((string) $t->textContent);
        }
        // the one shop of the fixture (its name as the fixture made it): the file's first row (a note row, when there is one, comes last)
        $shop = array_values(self::csv($web->get('/ui/profit/dashboard.csv', $q + ['table' => 'shops']), 'real_profit'))[0] ?? '';
        $days = self::csv($web->get('/ui/profit/dashboard.csv', $q + ['table' => 'days']), 'real_profit');
        return [$steps, $shop, $days, $page];
    }

    /**
     * The estimate "updating" on this read: Real profit dropped it; the Dashboard (its top, the day card, the waterfall card, the shops card,
     * the delivery card) and its Real profit downloads say so, nothing fails, and every figure = Real profit's to the penny with no estimate left.
     */
    private function assertDroppedAsRealProfit(\CW\Tests\Support\KernelBrowser $web, ?int $withEst, string $why): void
    {
        [$row, $days, $updating] = $this->realProfit();
        self::assertTrue($updating, "{$why}: Real profit reads it as updating");
        self::assertSame(0, (int) $row['delivery_est'], "{$why}: Real profit dropped the estimate");
        [$steps, $shop, $series, $page] = $this->dashboard($web);
        self::assertSame(5, substr_count($page->body, 'class="note est-updating"'), "{$why}: the note on the page and on each Real profit card");
        self::assertStringNotContainsString(Words::DASH['days_checking'], $page->text(), "{$why}: the day set still agrees with the rows");
        self::assertSame([], array_values(array_filter($steps, static fn (string $s): bool => str_contains($s, Words::DASH['wf_delivery_est']))),
            "{$why}: no \"not billed yet\" step: no Dashboard figure keeps the estimate Real profit dropped");
        self::assertNotSame([], $steps, "{$why}: the waterfall is still drawn");
        self::assertSame(ProfitViews::gbp((int) $row['real']), $shop, "{$why}: the shops table = Real profit to the penny");
        self::assertSame(ProfitViews::gbp((int) $days['2026-11-24']['real']), $series['2026-11-24'], "{$why}: the day series = Real profit's day to the penny");
        self::assertSame(0, (int) $days['2026-11-24']['delivery_est']);
        if ($withEst !== null) {
            self::assertNotSame(ProfitViews::gbp($withEst), $shop, "{$why}: the estimate really left the figure");
        }
        $q = ['store' => (string) $this->vpg, 'period' => 'choose', 'from' => '2026-11-01', 'to' => '2026-11-30'];
        foreach (['days', 'shops', 'products'] as $table) {
            foreach (['csv', 'xlsx'] as $fmt) {
                $file = $web->get('/ui/profit/dashboard.' . $fmt, $q + ['table' => $table]);
                self::assertSame(200, $file->status, "{$why}: {$table}.{$fmt} " . $file->describe());
                if ($fmt === 'csv') {
                    self::assertSame($table !== 'products', str_contains($file->body, Words::PROFIT['est_updating']), "{$why}: {$table}.csv says updating (Real profit in it)");
                }
            }
        }
        $periods = $web->get('/ui/profit/periods.csv', $q + ['by' => 'day']);
        self::assertSame(200, $periods->status);
        self::assertStringContainsString(Words::PROFIT['est_updating'], $periods->body, "{$why}: Profit by day's file says updating");
        self::assertStringNotContainsString('delivery_not_billed_estimated', $periods->body, "{$why}: its estimate column left out, as on the page");
    }

    public function testWhileTheEstimateIsUpdatingTheDashboardDropsItExactlyAsRealProfit(): void
    {
        $web = $this->signIn($this->uiUser('finance'));
        // 1. another worker holds the estimate's lock past the wait, no kept estimate (DE18): "updating"
        self::$db->exec('DELETE FROM delivery_est_cache');
        $holder = \CW\Tests\Support\TestDb::connect();
        self::assertSame(1, (int) $holder->value('SELECT GET_LOCK(?, 0)', [\CW\Profit\DeliveryEstimateCache::lockName(self::$db)]));
        \CW\Profit\DeliveryEstimateCache::$lockWait = 1;
        try {
            [$busy] = $this->realProfit();
            $this->assertDroppedAsRealProfit($web, null, 'the lock busy');
        } finally {
            $holder->value('SELECT RELEASE_LOCK(?)', [\CW\Profit\DeliveryEstimateCache::lockName(self::$db)]);
            \CW\Profit\DeliveryEstimateCache::$lockWait = 15;
        }

        // 2. with the estimate: the waterfall has its step, every figure = Real profit's (the estimate in both), no note
        [$row, $days, $updating] = $this->realProfit();
        self::assertFalse($updating);
        self::assertGreaterThan(0, (int) $row['delivery_est'], 'the fixture has an estimate');
        [$steps, $shop, $series, $page] = $this->dashboard($web);
        self::assertNotSame([], array_filter($steps, static fn (string $s): bool => str_contains($s, Words::DASH['wf_delivery_est'])), 'the waterfall shows the estimate');
        self::assertSame(ProfitViews::gbp((int) $row['real']), $shop);
        self::assertSame(ProfitViews::gbp((int) $days['2026-11-24']['real']), $series['2026-11-24']);
        self::assertStringNotContainsString('est-updating', $page->body);
        $withEst = (int) $row['real'];
        self::assertSame((int) $busy['real'] - (int) $row['delivery_est'], $withEst, 'with it = without it less the estimate, to the penny');

        // 3. the revision's table refused to the app login (CW-1197's own way to make the estimate unreadable): "updating"
        $user = (string) \CW\Tests\Support\TestDb::config()->appDbUser();
        self::$db->pdo()->exec('REVOKE SELECT ON ' . \CW\Db::ident(\CW\Tests\Support\TestDb::name()) . '.delivery_est_revision FROM ' . \CW\Schema\Grants::account($user));
        try {
            $this->assertDroppedAsRealProfit($web, $withEst, 'the revision refused');
        } finally {
            \CW\Schema\Grants::apply(self::$db, \CW\Tests\Support\TestDb::name(), $user);
        }
        // the grant back: the estimate again, the next page decides for itself
        [$steps, $shop] = $this->dashboard($web);
        self::assertSame(ProfitViews::gbp($withEst), $shop);
        self::assertNotSame([], array_filter($steps, static fn (string $s): bool => str_contains($s, Words::DASH['wf_delivery_est'])));
    }
}
