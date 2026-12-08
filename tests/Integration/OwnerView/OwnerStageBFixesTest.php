<?php

declare(strict_types=1);

namespace CW\Tests\Integration\OwnerView;

use CW\Caller;
use CW\Db;
use CW\Profit\DeliveryEstimates;
use CW\Profit\OwnerDashboard;
use CW\Tests\Support\KernelBrowser;
use CW\Tests\Support\OwnerViewTestCase;
use CW\Tests\Support\RecordingStatement;
use CW\Tests\Support\TestDb;
use CW\Ui\Kernel;
use CW\Ui\Words;

/**
 * CW-1198, the Codex review of stage B (codex_stageB.txt, 8cb0e941..0d6faecf): the code points, each shown failing first on 0d6faecf.
 *  #3  a failed day check hides the daily Real profit from EVERY presentation (line, tooltips, the day table, both day downloads);
 *  #5  the statement budget of a signed-in owner's Dashboard: one shop at most 40, All shops at most 60, CW-1197's evaluation at most once
 *      and its kept row consulted once per request (DE17);
 *  #10 a follow-up parcel of an order paid before the days counts on its label day (from the daily facts, OV17);
 *  #11 the days before's Real profit is there when the counted shop-days hold only an expense;
 *  #12 a download is the screen's own table (the estimate column of Profit by day; the gift setting of the products);
 *  #13 a shop row of the shops side by side opens that shop for the page only (no pick);
 *  #14 today's and last week's hours are cut at the same UK clock time as the headline, on both clock-change days.
 */
final class OwnerStageBFixesTest extends OwnerViewTestCase
{
    /** @var array<string, string> */
    private array $savedReal = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['vapeandgo', 'electrofag', 'vapebig'] as $c) {
            $this->savedReal[$c] = (string) self::$db->value('SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = ?', ['profit.real_from_' . $c]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->savedReal as $c => $json) {
            self::$db->exec('UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = ?', [$json, 'profit.real_from_' . $c]);
        }
        if (class_exists(OwnerDashboard::class)) {
            OwnerDashboard::$tamper = null;
        }
        self::$db->exec("UPDATE app_setting SET value_json = CAST('\"off\"' AS JSON) WHERE setting_key = 'delivery.est_mode'");
        self::$db->exec("DELETE FROM profit_job WHERE job = 'owner_day_fact'");
        parent::tearDown();
    }

    /** Three shops started on 1 Nov, a few sales days each. @return array<string, int> */
    private static function shopsWithDays(): array
    {
        $shops = self::threeShops();
        foreach (array_keys($shops) as $c) {
            self::$db->exec('UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = ?', ['"2026-11-01"', 'profit.real_from_' . $c]);
        }
        foreach ($shops as $id) {
            foreach (['2026-11-03', '2026-11-04', '2026-11-10'] as $d) {
                self::$db->exec('INSERT INTO profit_day (channel_id, day, orders, units, sale_ex, cost, delivery_ex, delivery_cost, fee_cost) VALUES (?, ?, 3, 7, 9000, 6000, 600, 500, 40)',
                    [$id, $d]);
            }
        }
        return $shops;
    }

    /** The daily facts of these days worked out (as the snapshots and the rebuild keep them) and marked whole (the go-live's backfill, OV17). */
    private static function facts(int $shop, array $days): void
    {
        foreach ($days as $d) {
            \CW\Profit\ProfitDays::rebuild(self::$db, $shop, $d);
        }
        \CW\Profit\OwnerDayFacts::markReady(self::$db, '2026-01-01', '2026-11-30', '2026-11-30 12:00:00');
    }

    private static function q(int $shop, string $from = '2026-11-01', string $to = '2026-11-30'): array
    {
        return ['store' => (string) $shop, 'period' => 'choose', 'from' => $from, 'to' => $to];
    }

    public function testF3AFailedDayCheckHidesTheDailyRealProfitEverywhere(): void
    {
        $shops = self::shopsWithDays();
        $web = $this->signIn($this->ownerUser());
        OwnerDashboard::$tamper = static fn (string $what, array $data): array => $what === 'days' ? (static function (array $d): array {
            foreach ($d as $sid => $days) {
                $first = array_key_first($days);
                if ($first !== null) {
                    $d[$sid][$first]['real'] += 1;
                }
            }
            return $d;
        })($data) : $data;
        $page = $web->get('/ui/profit/dashboard', self::q($shops['vapeandgo']));
        self::assertSame(200, $page->status, $page->describe() . ' ' . implode(' | ', self::$log));
        self::assertStringContainsString(Words::DASH['days_checking'], $page->text());
        self::assertStringNotContainsString(Words::DASH['real'] . ' £', html_entity_decode($page->body), 'no daily Real profit in any tooltip');
        foreach (['csv', 'xlsx'] as $fmt) {
            $file = $web->get('/ui/profit/dashboard.' . $fmt, self::q($shops['vapeandgo']) + ['table' => 'days']);
            self::assertSame(200, $file->status, $file->describe());
            if ($fmt === 'csv') {
                self::assertStringNotContainsString('real_profit', $file->body, 'the day download leaves the Real profit column out');
            }
        }
        self::assertStringContainsString('class="wf-chart"', $page->body, 'the waterfall stays');
    }

    public function testF5TheStatementBudgetOfASignedInOwnersDashboard(): void
    {
        $shops = self::shopsWithDays();
        // the daily facts whole (the page reads them, as after the go-live's backfill)
        \CW\Profit\OwnerDayFacts::markReady(self::$db, '2026-01-01', '2026-11-30', '2026-11-30 12:00:00');
        // card fees ON for Vape and Go's account (Vape and Go + Vape Big), as on production: their "still being spread" read is counted too
        $gpFrom = (string) self::$db->value("SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = 'profit.gp_from_vpg_online'");
        self::$db->exec("UPDATE app_setting SET value_json = CAST('\"2026-11-01\"' AS JSON) WHERE setting_key = 'profit.gp_from_vpg_online'");
        try {
            $this->budget($shops);
        } finally {
            self::$db->exec("UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = 'profit.gp_from_vpg_online'", [$gpFrom]);
        }
    }

    /** The data statements MySQL counted on this connection so far (the SHOW itself is none of them). */
    private static function dataStatements(Db $db): int
    {
        $n = 0;
        foreach ($db->pdo()->query("SHOW SESSION STATUS WHERE Variable_name IN ('Com_select', 'Com_insert', 'Com_update', 'Com_delete', 'Com_replace')", \PDO::FETCH_NUM) ?: [] as $r) {
            $n += (int) $r[1];
        }
        return $n;
    }

    /** @param array<string, int> $shops */
    private function budget(array $shops): void
    {
        $owner = $this->ownerUser();
        $signedIn = $this->signIn($owner);
        $db = Db::connect(TestDb::config()->dbApp()->withDatabase(TestDb::name()));
        $db->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class, []]);
        $key = self::$uiKey;
        $web = new KernelBrowser(new Kernel(static fn (): Db => $db, static fn (): string => $key, static function (string $m): void {
        }, fn (Db $d): array => $this->handlers($d)));
        $web->cookies = $signedIn->cookies;
        // the lead's matrix (30 Nov): the estimate off / preview / on x this month, the last 7 days, a 60-day From / To; the page and each download
        $periods = ['this month' => ['period' => 'this_month'], 'last 7 days' => ['period' => 'last_7'],
            '60 days' => ['period' => 'choose', 'from' => '2026-10-02', 'to' => '2026-11-30']];
        $most = [];
        foreach (['off', 'preview', 'on'] as $mode) {
            self::$db->exec('UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = ?', ['"' . $mode . '"', 'delivery.est_mode']);
            foreach (['one shop' => [(string) $shops['vapeandgo'], 40], 'All shops' => ['all', 60]] as $what => [$store, $max]) {
                foreach ($periods as $pName => $pq) {
                    foreach (['' => 'page', '.csv?days' => 'days', '.csv?shops' => 'shops', '.csv?products' => 'products'] as $suffix => $kind) {
                        RecordingStatement::$sql = [];
                        $c0 = self::dataStatements($db);
                        $n = DeliveryEstimates::$evaluations;
                        $hits = \CW\Profit\DeliveryEstimateCache::$counts['hit'];
                        $computed = \CW\Profit\DeliveryEstimateCache::$counts['computed'];
                        $path = '/ui/profit/dashboard' . ($suffix === '' ? '' : '.csv');
                        $r = $web->get($path, ['store' => $store] + $pq + ($suffix === '' ? [] : ['table' => $kind, 'by' => 'product']));
                        $label = "{$mode} / {$what} / {$pName} / {$kind}";
                        self::assertSame(200, $r->status, $label . ' ' . $r->describe());
                        // CW-1197's evaluation (DE17/DE18: counted only when worked out; a warm page works out none; a page that finds none of its
                        // stamp has it worked out once, under the lock, then reads it): at most one worked out per request, and the kept row SERVED
                        // exactly once while the estimate is on (THE evaluation of the snapshot: the Dashboard, its waterfall, its day series and the
                        // downloads read the same row as Real profit), never otherwise (the products' download reads no Real profit)
                        $want = $mode === 'on' && $kind !== 'products' ? 1 : 0;
                        self::assertLessThanOrEqual($want, DeliveryEstimates::$evaluations - $n, "{$label}: CW-1197's evaluations worked out");
                        self::assertLessThanOrEqual($want, \CW\Profit\DeliveryEstimateCache::$counts['computed'] - $computed, "{$label}: worked out at most once");
                        self::assertSame($want, \CW\Profit\DeliveryEstimateCache::$counts['hit'] - $hits, "{$label}: the kept estimate served once (one row for every part of the request)");
                        // every data statement the request made on its connection, as MySQL counts them (Com_select / insert / update / delete /
                        // replace): the prepared ones listed below AND the direct ones (CW-1197's must-match stamp, its revision read, is a
                        // PDO::query: one statement per snapshot that the list does not show)
                        $true = self::dataStatements($db) - $c0;
                        $cold = DeliveryEstimates::$evaluations - $n > 0;
                        $list = array_map(static fn (string $s): string => substr((string) preg_replace('/\s+/', ' ', $s), 0, 110), RecordingStatement::$sql);
                        // The lead's decision (30 Nov 2026): a WARM request (the estimate's row kept: the normal case, DE18's refresh every minute)
                        // at most 40 statements for one shop (60 for All shops); a COLD one at most 50 (All shops 70): the stamp moved, so the row
                        // is worked out under the lock and the page read again whole (CW-1197 DE18). That happens only while CW-1197's row is
                        // being rebuilt, 0.51% of minutes on production (after a bill change or at UK midnight); its time is covered by
                        // CW-1197's own gate (a cold page at most 3.5 s added; production measured about 2 s).
                        self::assertLessThanOrEqual($cold ? $max + 10 : $max, $true, "{$label}" . ($cold ? ' (cold)' : '') . ": {$true} statements ("
                            . count($list) . " prepared):\n" . implode("\n", $list));
                        self::assertLessThan(256 * 1048576, memory_get_peak_usage(), "{$label}: memory");
                        $most[$what][$kind . ($cold ? ' cold' : '')] = max($most[$what][$kind . ($cold ? ' cold' : '')] ?? 0, $true);
                        if ($mode === 'on' && $kind === 'page') {
                            fwrite(STDERR, "F5 {$label}: {$true} statements, " . count($list) . ' prepared' . ($cold ? ' (cold: the estimate worked out)' : ' (warm)') . "\n");
                        }
                    }
                }
            }
        }
        // the numbers for the report (stderr: not the test's output)
        foreach ($most as $what => $kinds) {
            fwrite(STDERR, "F5 most statements, {$what}: " . implode(', ', array_map(static fn (string $k, int $v): string => "{$k} {$v}", array_keys($kinds), $kinds)) . "\n");
        }
    }

    public function testF10AFollowUpOfAnOrderPaidBeforeTheDaysCounts(): void
    {
        $shops = self::threeShops();
        $vg = $shops['vapeandgo'];
        self::$db->exec("INSERT INTO sale_order (channel_id, order_ref, order_no, paid_at, day, vat_bp, units, snapshot_version, first_at, updated_at) "
            . "VALUES (?, 'F10', 'F10', '2026-11-01 09:00:00', '2026-11-01', 2000, 2, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))", [$vg]);
        foreach ([['odl:1', '2026-11-02 10:00:00'], ['odl:2', '2026-11-10 10:00:00']] as [$ref, $at]) {
            self::$db->exec("INSERT INTO sale_parcel (channel_id, order_ref, parcel_ref, carrier, label_at, first_at, updated_at) VALUES (?, 'F10', ?, 'royal_mail', ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))",
                [$vg, $ref, $at]);
        }
        self::facts($vg, ['2026-11-01', '2026-11-02', '2026-11-10']);
        $d = (new OwnerDashboard(self::$db, Caller::system('t'), false))->build($vg, '2026-11-10', '2026-11-10', false, '2026-11-30', '2026-11-30 12:00:00', static function (string $m): void {
        });
        self::assertSame(1, $d['partial']['days']['2026-11-10']['follow'] ?? 0, 'the 10 Nov parcel is a follow-up of the order paid 1 Nov');
        // over the whole span: the order is one of two parcels on its paid day, its first labelled parcel is never a follow-up; an order of one
        // part parcel is sent in part on its paid day
        self::$db->exec("INSERT INTO sale_order (channel_id, order_ref, order_no, paid_at, day, vat_bp, units, snapshot_version, first_at, updated_at) "
            . "VALUES (?, 'F10P', 'F10P', '2026-11-03 09:00:00', '2026-11-03', 2000, 1, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))", [$vg]);
        self::$db->exec("INSERT INTO sale_parcel (channel_id, order_ref, parcel_ref, carrier, label_at, is_partial, first_at, updated_at) VALUES (?, 'F10P', 'odl:9', 'royal_mail', "
            . "'2026-11-03 12:00:00', 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))", [$vg]);
        self::facts($vg, ['2026-11-03']);
        $all = (new OwnerDashboard(self::$db, Caller::system('t'), false))->build($vg, '2026-11-01', '2026-11-10', false, '2026-11-30', '2026-11-30 12:00:00', static function (string $m): void {
        });
        self::assertSame(['part' => 0, 'multi' => 1], array_intersect_key($all['partial']['days']['2026-11-01'] ?? [], ['part' => 0, 'multi' => 0]), 'two parcels: one order on its paid day');
        self::assertSame(0, $all['partial']['days']['2026-11-02']['follow'] ?? 0, 'the first labelled parcel is no follow-up');
        self::assertSame(['part' => 1, 'multi' => 0], array_intersect_key($all['partial']['days']['2026-11-03'] ?? [], ['part' => 0, 'multi' => 0]), 'one part parcel: sent in part');
        // (OV18, 0097: the order sent in part has nothing cancelled: its rest is to follow)
        self::assertSame(['part' => 1, 'refunded' => 0, 'to_follow' => 1, 'multi' => 1, 'follow' => 1, 'resent' => 0], $all['partial']['total']);
    }

    public function testF11TheDaysBeforeRealProfitFromCountedShopDays(): void
    {
        $shops = self::threeShops();
        $vg = $shops['vapeandgo'];
        self::$db->exec('UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = ?', ['"2026-11-01"', 'profit.real_from_vapeandgo']);
        $type = (int) self::$db->value("SELECT id FROM expense_type WHERE kind = 'expense' AND name = 'Stationery and packaging'");
        (new \CW\Expenses\Expenses(self::$db))->add(Caller::system('t'), ['shop' => $vg, 'supplier' => 'First Day Ltd', 'new_supplier' => true, 'type' => $type,
            'invoice_date' => '2026-11-01', 'invoice_no' => 'F11', 'net' => '50.00', 'vat' => '0', 'note' => '']);
        self::$db->exec('INSERT INTO profit_day (channel_id, day, orders, units, sale_ex, cost) VALUES (?, ?, 1, 1, 1000, 600)', [$vg, '2026-11-02']);
        $d = (new OwnerDashboard(self::$db, Caller::system('t'), true))->build($vg, '2026-11-02', '2026-11-02', true, '2026-11-30', '2026-11-30 12:00:00', static function (string $m): void {
        });
        self::assertNotNull($d['realPrev'], 'the day before holds a counted shop-day (an expense): Real profit compares');
        self::assertSame(-5000, $d['realPrev']['real']);
        self::assertFalse($d['hasBefore'], 'the trading comparison has no earlier figures (its own availability)');
    }

    public function testF12ADownloadIsTheScreensOwnTable(): void
    {
        $shops = self::shopsWithDays();
        self::$db->exec("UPDATE app_setting SET value_json = CAST('\"on\"' AS JSON) WHERE setting_key = 'delivery.est_mode'");
        $web = $this->signIn($this->ownerUser());
        $csv = $web->get('/ui/profit/periods.csv', ['period' => 'choose', 'from' => '2026-11-01', 'to' => '2026-11-30', 'store' => (string) $shops['vapeandgo']]);
        self::assertSame(200, $csv->status);
        self::assertStringContainsString('delivery_not_billed_estimated', $csv->body, 'with the estimate on, its column is in the download as on the page');
        // the products: a gift loss (under 5p a unit) hidden by default on the page is left out of the default download too
        $sku = self::makeSku('Gift product');
        self::$db->exec('INSERT INTO profit_item_day (channel_id, day, sku_id, units, sale_ex, cost) VALUES (?, ?, ?, 100, 100, 900)', [$shops['vapeandgo'], '2026-11-03', $sku]);
        $q = ['period' => 'choose', 'from' => '2026-11-01', 'to' => '2026-11-30', 'store' => (string) $shops['vapeandgo'], 'table' => 'products', 'by' => 'product'];
        self::assertStringNotContainsString('Gift product', $web->get('/ui/profit/dashboard.csv', $q)->body, 'gifts left out, as the table');
        self::assertStringContainsString('Gift product', $web->get('/ui/profit/dashboard.csv', $q + ['gifts' => '1'])->body, 'gifts shown, as the table');
    }

    public function testF13AShopRowOpensThatShopForThePageOnly(): void
    {
        $shops = self::shopsWithDays();
        $owner = $this->ownerUser();
        (new \CW\Staff\StaffAdmin(self::$db))->setDefaultShop(Caller::staff($this->uiUser('people_manager')['id']), $owner['id'], $shops['vapeandgo'], '');
        $web = $this->signIn($owner);
        $page = $web->get('/ui/profit/dashboard');
        $xp = new \DOMXPath($page->dom());
        $links = [];
        foreach ($xp->query("//table[contains(@class, 'dash-shops-table')]//th//a") ?: [] as $a) {
            \assert($a instanceof \DOMElement);
            $links[] = html_entity_decode($a->getAttribute('href'));
        }
        self::assertCount(3, $links);
        foreach ($links as $l) {
            self::assertStringNotContainsString('pick=', $l, 'a row link keeps nothing');
        }
    }

    /** The lead's decision (30 Nov): a one-shop page shows the Real profit of ALL THREE shops side by side (read together), a shop not started "starts <day>". */
    public function testAOneShopPageShowsTheRealProfitOfAllThreeShops(): void
    {
        $shops = self::shopsWithDays();
        self::$db->exec('UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = ?', ['"2026-12-01"', 'profit.real_from_vapebig']);
        $web = $this->signIn($this->ownerUser());
        $page = $web->get('/ui/profit/dashboard', self::q($shops['vapeandgo']));
        self::assertSame(200, $page->status, $page->describe());
        $xp = new \DOMXPath($page->dom());
        $cells = [];
        foreach ($xp->query("//table[contains(@class, 'dash-shops-table')]/tbody/tr") ?: [] as $tr) {
            $cells[trim((string) $xp->evaluate('string(th)', $tr))] = trim((string) $xp->evaluate('string(td[last()])', $tr));
        }
        self::assertCount(3, $cells, 'the three shops side by side');
        self::assertStringStartsWith('£', $cells['Vape and Go'], 'the page\'s shop: its Real profit');
        self::assertStringStartsWith('£', $cells['Electrofag'], 'another shop on a one-shop page: its Real profit too');
        self::assertSame(\CW\Ui\Words::say('DASH', 'not_started', '1 Dec 2026'), $cells['Vape Big'], 'a shop not started: when it starts');
        self::assertSame('starts 1 Dec 2026', $cells['Vape Big']);
    }

    /** The lead after the trial of faf3c21 (G3): the Profit section's own link opens Profit summary for Finance, as before; the Dashboard only for the owner's job. */
    public function testTheProfitLinkOpensWhatItOpenedBeforeAndTheDashboardOnlyForTheOwner(): void
    {
        self::threeShops();
        $link = static function (\CW\Tests\Support\UiResponse $r): string {
            return (string) (new \DOMXPath($r->dom()))->evaluate("string(//a[contains(@class, 'nav-item') and contains(@class, 'sec-profit')]/@href)");
        };
        $fin = $this->signIn($this->uiUser('finance'));
        $page = $fin->get('/ui/profit/periods');
        self::assertSame(200, $page->status);
        self::assertSame('/ui/profit', $link($page), 'Finance: the Profit link opens Profit summary, as before');
        self::assertStringContainsString('href="/ui/profit/dashboard"', $page->body, 'the Dashboard is an added entry of the section');
        $owner = $this->signIn($this->ownerUser());
        self::assertSame('/ui/profit/dashboard', $link($owner->get('/ui/profit/real')), 'the owner\'s job: the Profit link opens the Dashboard');
    }

    /**
     * The lead (1 Dec 2026, OV17): the order cards come from the daily facts: before the go-live's backfill marks them whole each says "being
     * prepared" (no order read); after it they show, for a whole year too (one row per shop and day: no 93-day limit).
     */
    public function testTheOrderCardsWaitForTheBackfillThenShowAnyRange(): void
    {
        $shops = self::shopsWithDays();
        $vg = $shops['vapeandgo'];
        self::$db->exec("DELETE FROM profit_job WHERE job = 'owner_day_fact'");
        $web = $this->signIn($this->ownerUser());
        $q = ['store' => (string) $vg, 'period' => 'choose', 'from' => '2025-12-01', 'to' => '2026-11-30'];
        $page = $web->get('/ui/profit/dashboard', $q);
        self::assertSame(200, $page->status, $page->describe());
        self::assertGreaterThanOrEqual(3, substr_count($page->text(), \CW\Ui\Words::DASH['facts_preparing']), 'before the backfill: being prepared');
        $none = (new OwnerDashboard(self::$db, Caller::system('t'), true))->build($vg, '2025-12-01', '2026-11-30', false, '2026-11-30', '2026-11-30 12:00:00',
            static function (string $m): void {
            });
        self::assertNull($none['orders']);
        self::assertNull($none['partial']);
        self::$db->exec("INSERT INTO sale_order (channel_id, order_ref, order_no, paid_at, day, gateway, vat_bp, units, discount_inc, snapshot_version, first_at, updated_at) "
            . "VALUES (?, 'YR1', 'YR1', '2026-01-15 10:00:00', '2026-01-15', 'paypal', 2000, 1, 150, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))", [$vg]);
        self::facts($vg, ['2026-01-15']);
        $year = (new OwnerDashboard(self::$db, Caller::system('t'), true))->build($vg, '2025-12-01', '2026-11-30', false, '2026-11-30', '2026-11-30 12:00:00',
            static function (string $m): void {
            });
        self::assertSame(['paypal' => 1], $year['orders']['ways'], 'a whole year: the cards from the facts');
        self::assertSame(['inc' => 150, 'orders' => 1], $year['orders']['discounts']['2026-01-15']);
        self::assertStringNotContainsString(\CW\Ui\Words::DASH['facts_preparing'], $web->get('/ui/profit/dashboard', $q)->text(), 'after the backfill: the cards');
        self::$db->exec("DELETE FROM profit_job WHERE job = 'owner_day_fact'");
    }

    public function testF14HoursAndTheHeadlineShareOneUkCutOnBothClockChangeDays(): void
    {
        $shops = self::threeShops();
        $vg = $shops['vapeandgo'];
        // 29 Mar 2026: the clocks go forward (GMT -> BST); 25 Oct 2026: back (BST -> GMT). Last week was the other time on both days.
        foreach ([['2026-03-29', '2026-03-29 09:15:00', '2026-03-22 10:45:00', '2026-03-22 10:05:00'], ['2026-10-25', '2026-10-25 10:15:00', '2026-10-18 09:45:00', '2026-10-18 09:05:00']]
            as $i => [$today, $nowUtc, $lateUtc, $earlyUtc]) {
            // now = 10:15 UK on both days; last week: one order at 10:45 UK (after the cut) and one at 10:05 UK (before it)
            foreach ([['L' . $i, $lateUtc], ['E' . $i, $earlyUtc]] as [$ref, $at]) {
                $day = substr($at, 0, 10);
                self::$db->exec("INSERT INTO sale_order (channel_id, order_ref, order_no, paid_at, day, vat_bp, units, sale_ex, snapshot_version, first_at, updated_at) "
                    . 'VALUES (?, ?, ?, ?, ?, 2000, 1, 1000, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))', [$vg, $ref, $ref, $at, $day]);
            }
            $d = (new OwnerDashboard(self::$db, Caller::system('t'), false))->build($vg, $today, $today, false, $today, $nowUtc, static function (string $m): void {
            });
            self::assertSame('10:15', $d['today']['cut'], "{$today}: now is 10:15 UK");
            self::assertSame(1, $d['today']['last']['orders'], "{$today}: the headline counts the 10:05 order only");
            self::assertSame(1, $d['today']['last']['hours'][10], "{$today}: the 10:00 point counts the same order only");
        }
    }
}
