<?php

declare(strict_types=1);

namespace CW\Tests\Integration\UiKernel;

use CW\Caller;
use CW\Profit\DeliveryBills;
use CW\Profit\DeliveryEstimates;
use CW\Tests\Support\DpdCsv;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\RmFixtures;
use CW\Tests\Support\UiResponse;
use CW\Ui\Words;

/**
 * The delivery estimate on the screens (CW-1197, docs/decisions.md DE2, DE10, DE12), through the real /ui kernel as cw_app: off and preview
 * draw the pages of before (no line, no column; Delivery not billed yet is no page for Finance); on draws Real profit's line with its chip and
 * its link for the same days and shop, the column on Summary, by day and by shop, the order page's words, and the drill-down whose total is
 * Real profit's line. SYNTHETIC data only.
 */
final class DeliveryEstimatesScreensTest extends KernelUiTestCase
{
    private int $vpg;

    protected function setUp(): void
    {
        parent::setUp();
        $this->vpg = (int) $this->site('vapeandgo', 'live')->channelId;
        self::$db->exec("INSERT INTO reservation (channel_id, order_ref, status, committed_at, created_at) VALUES (?, '9000000', 'committed', '2026-10-28 10:28:00', '2026-10-28 10:28:00')",
            [$this->vpg]);
        $fix = RmFixtures::account(self::$db, $this->vpg);
        $dpd = self::$db->insert("INSERT INTO carrier_account (carrier, account_no, name, bill_format, label_source, key_name, main_party_id, state) "
            . "VALUES ('dpd', '3012002', 'DPD (Vape and Go)', 'dpd_csv', 'connector', NULL, ?, 'active')", [$fix['vpg_party']]);
        self::$db->exec("INSERT INTO carrier_account_party (account_id, party_id, from_day) VALUES (?, ?, '2020-01-01')", [$dpd, $fix['vpg_party']]);
        DeliveryEstimates::$testClock = static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-11-30 12:00:00', new \DateTimeZone('UTC'));
        self::$db->exec("UPDATE app_setting SET value_json = CAST('1' AS JSON) WHERE setting_key = 'delivery.est_rate_min_parcels'");
        // two DPD orders of 24 Nov: one billed at 3.76 (the price), one waiting
        foreach (['1' => '6700000001', '2' => '6700000002'] as $ref => $t) {
            self::$db->exec('INSERT INTO sale_order (channel_id, order_ref, order_no, paid_at, day, vat_bp, delivery_ex, snapshot_version, first_at, updated_at) '
                . "VALUES (?, ?, ?, '2026-11-24 09:00:00', '2026-11-24', 2000, 416, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))", [$this->vpg, (string) $ref, '370000' . $ref]);
            self::$db->exec("INSERT INTO sale_parcel (channel_id, order_ref, parcel_ref, tracking_no, carrier, service_code, service, label_at, first_at, updated_at) "
                . "VALUES (?, ?, ?, ?, 'dpd', '12', 'DPD', '2026-11-24 10:00:00', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))", [$this->vpg, (string) $ref, 'odl:' . $ref, $t]);
        }
        (new DeliveryBills(self::$db))->upload(Caller::system('est_test'), 'dpd', DpdCsv::file([DpdCsv::line('24/11/2026', '6700000001/0', 376, ['money' => ['Revenue' => 376]])],
            ['invoice' => '62500001']));
    }

    protected function tearDown(): void
    {
        DeliveryEstimates::$testClock = null;
        parent::tearDown();
    }

    private static function mode(string $m): void
    {
        self::$db->exec("UPDATE app_setting SET value_json = JSON_QUOTE(?) WHERE setting_key = 'delivery.est_mode'", [$m]);
    }

    /** @return list<list<string>> */
    private static function rows(UiResponse $r, string $class): array
    {
        $xp = new \DOMXPath($r->dom());
        $out = [];
        foreach ($xp->query("//table[contains(@class, \"{$class}\")]/tbody/tr") ?: [] as $tr) {
            $row = [];
            foreach ($xp->query('th|td', $tr) ?: [] as $c) {
                $row[] = trim((string) preg_replace('/\s+/u', ' ', (string) $c->textContent));
            }
            $out[] = $row;
        }
        return $out;
    }

    /** @return list<string> */
    private static function heads(UiResponse $r, string $class): array
    {
        return array_map(static fn (\DOMNode $n): string => trim((string) $n->textContent),
            iterator_to_array((new \DOMXPath($r->dom()))->query("//table[contains(@class, \"{$class}\")]/thead//th") ?: []));
    }

    public function testOffAndPreviewAreThePagesOfBeforeOnDrawsTheLineTheColumnsAndTheDrillDown(): void
    {
        $fin = $this->signIn($this->uiUser('finance'));
        $q = ['period' => 'choose', 'from' => '2026-11-01', 'to' => '2026-11-30'];
        self::mode('off');
        $off = array_map(static fn (UiResponse $r): string => $r->text(), [$fin->get('/ui/profit/real', $q), $fin->get('/ui/profit/periods', $q), $fin->get('/ui/profit/by', $q + ['by' => 'shop']),
            $fin->get('/ui/profit/orders/view', ['store' => $this->vpg, 'ref' => '2'])]);
        self::assertSame(404, $fin->get('/ui/profit/not-billed', $q)->status, 'off: no such page');
        self::mode('preview');
        $preview = array_map(static fn (UiResponse $r): string => $r->text(), [$fin->get('/ui/profit/real', $q), $fin->get('/ui/profit/periods', $q), $fin->get('/ui/profit/by', $q + ['by' => 'shop']),
            $fin->get('/ui/profit/orders/view', ['store' => $this->vpg, 'ref' => '2'])]);
        self::assertSame($off, $preview, 'preview: every page as the page of off');
        self::assertStringNotContainsString(Words::PROFIT['est_column'], $off[1]);
        self::assertSame(404, $fin->get('/ui/profit/not-billed', $q)->status, 'preview: not for Finance');
        // preview: settings.manage looks, Finance or not (an admin or a reviewer: the Codex review of d10a2030, M4)
        $rev = $this->signIn($this->uiUser('reviewer'));
        $pv = $rev->get('/ui/profit/not-billed', $q);
        self::assertSame(200, $pv->status, $pv->describe());
        self::assertStringContainsString(Words::PROFIT['est_preview'], $pv->text());
        self::assertNotContains(Words::PROFIT['real_delivery_est'], array_column(self::rows($fin->get('/ui/profit/real', $q), 'real-profit'), 0));

        self::mode('on');
        $real = $fin->get('/ui/profit/real', $q);
        self::assertSame(200, $real->status, $real->describe());
        $lines = array_column(self::rows($real, 'real-profit'), null, 0);
        self::assertArrayHasKey(Words::PROFIT['real_delivery_est'], $lines);
        self::assertStringContainsString('£3.76', $lines[Words::PROFIT['real_delivery_est']][1]);
        self::assertStringContainsString(Words::PROFIT['est_chip'], $lines[Words::PROFIT['real_delivery_est']][1]);
        self::assertStringContainsString('£3.76', $lines[Words::PROFIT['real_delivery']][1], 'the carriers\' bills line stays what the bills say');
        $href = '/ui/profit/not-billed?period=choose&from=2026-11-01&to=2026-11-30&store=' . $this->vpg;
        self::assertContains($href, $real->hrefs(), 'the line opens the drill-down for the same days and shop');
        self::assertStringContainsString(Words::say('PROFIT', 'est_as_of', '12:00'), $real->text(), 'when it was worked out (DE17 5)');
        $drill = $fin->get('/ui/profit/not-billed', $q + ['store' => $this->vpg]);
        self::assertSame(200, $drill->status, $drill->describe());
        self::assertStringContainsString(Words::say('PROFIT', 'est_total', '£3.76', '1', '£3.76', '£0.00'), $drill->text());
        self::assertStringContainsString(Words::say('PROFIT', 'est_real_line', '£3.76'), $drill->text(), 'H2: the drill-down total = Real profit\'s line');
        self::assertStringContainsString(Words::say('PROFIT', 'est_as_of', '12:00'), $drill->text());
        self::assertContains(Words::PROFIT['est_column'], self::heads($fin->get('/ui/profit/periods', $q), 'rp-table'));
        self::assertContains(Words::PROFIT['est_column'], self::heads($fin->get('/ui/profit/by', $q + ['by' => 'shop']), 'profit-breakdown'));
        self::assertContains(Words::PROFIT['est_column'], self::heads($fin->get('/ui/profit'), 'profit-delivery-summary'));
        $order = $fin->get('/ui/profit/orders/view', ['store' => $this->vpg, 'ref' => '2']);
        self::assertStringContainsString(Words::say('PROFIT', 'est_order', '£3.76'), $order->text());
        self::assertStringNotContainsString('style=', $drill->body);
        self::assertSame(404, $rev->get('/ui/profit/not-billed', $q)->status, 'on: profit.view only (the reviewer without Finance does not)');
    }

    /**
     * The final review of 7bbd8bd1 (astra Mediums): the notes' table missing, the drill-down shows its figures with the comparison unavailable (it
     * failed); the app login refused the kept rows' write, a cold page works the evaluation out ONCE and says "updating" (it was twice).
     */
    public function testTheDrillDownWithoutItsNotesAndARefusedWriteWorksOneEvaluationOut(): void
    {
        $fin = $this->signIn($this->uiUser('finance'));
        $q = ['period' => 'choose', 'from' => '2026-11-01', 'to' => '2026-11-30'];
        self::mode('on');
        self::$db->exec('RENAME TABLE delivery_est_snapshot TO delivery_est_snapshot_gone');
        try {
            $drill = $fin->get('/ui/profit/not-billed', $q + ['store' => $this->vpg]);
            self::assertSame(200, $drill->status, $drill->describe());
            self::assertStringContainsString(Words::say('PROFIT', 'est_real_line', '£3.76'), $drill->text(), 'its figures as ever');
            self::assertStringContainsString(Words::PROFIT['est_close_unavailable'] ?? 'est_close_unavailable', $drill->text(), 'the comparison unavailable');
        } finally {
            self::$db->exec('RENAME TABLE delivery_est_snapshot_gone TO delivery_est_snapshot');
        }
        $user = (string) \CW\Tests\Support\TestDb::config()->appDbUser();
        self::$db->exec("UPDATE delivery_est_cache SET stamp = REPEAT('0', 64)"); // cold
        self::$db->pdo()->exec('REVOKE INSERT, UPDATE ON ' . \CW\Db::ident(\CW\Tests\Support\TestDb::name()) . '.delivery_est_cache FROM ' . \CW\Schema\Grants::account($user));
        try {
            $n = DeliveryEstimates::$evaluations;
            $real = $fin->get('/ui/profit/real', $q);
            self::assertSame(200, $real->status, $real->describe());
            self::assertStringContainsString(Words::PROFIT['est_updating'], $real->text());
            self::assertSame(1, DeliveryEstimates::$evaluations - $n, 'the write refused: worked out once, never twice');
        } finally {
            \CW\Schema\Grants::apply(self::$db, \CW\Tests\Support\TestDb::name(), $user);
        }
    }

    /**
     * The lead, after the production timing of d5c5c848 (1142 on delivery_est_revision): the app login refused the revision's table (its SELECT grant
     * taken away): every profit page that shows the estimate is drawn without it, says "updating" and logs the error; none fails.
     */
    public function testAGrantRefusedOnTheRevisionNeverFailsAPage(): void
    {
        $logged = [];
        if (property_exists(DeliveryEstimates::class, 'log')) {
            DeliveryEstimates::$log = static function (string $m) use (&$logged): void {
                $logged[] = $m;
            };
        }
        $fin = $this->signIn($this->uiUser('finance'));
        $q = ['period' => 'choose', 'from' => '2026-11-01', 'to' => '2026-11-30'];
        self::mode('on');
        $user = (string) \CW\Tests\Support\TestDb::config()->appDbUser();
        self::$db->pdo()->exec('REVOKE SELECT ON ' . \CW\Db::ident(\CW\Tests\Support\TestDb::name()) . '.delivery_est_revision FROM ' . \CW\Schema\Grants::account($user));
        try {
            $real = $fin->get('/ui/profit/real', $q);
            self::assertSame(200, $real->status, $real->describe());
            self::assertStringContainsString(Words::PROFIT['est_updating'], $real->text());
            self::assertNotContains(Words::PROFIT['real_delivery_est'], array_column(self::rows($real, 'real-profit'), 0), 'Real profit without the estimate line');
            foreach (['/ui/profit/not-billed' => $q + ['store' => $this->vpg], '/ui/profit' => [], '/ui/profit/periods' => $q + ['by' => 'day'],
                '/ui/profit/by' => $q + ['by' => 'shop'], '/ui/profit/orders/view' => ['store' => $this->vpg, 'ref' => '2']] as $path => $query) {
                $page = $fin->get($path, $query);
                self::assertSame(200, $page->status, $path . ': ' . $page->describe());
                self::assertStringContainsString(Words::PROFIT['est_updating'], $page->text(), $path);
            }
            self::assertTrue(property_exists(DeliveryEstimates::class, 'log'), 'the estimate logs what it could not read');
            self::assertNotSame([], $logged, 'the error logged');
            self::assertContains('est_cache_missing', array_column(DeliveryEstimates::health(self::$appDb, new \DateTimeImmutable('2026-11-30 12:00:00', new \DateTimeZone('UTC'))), 'kind'));
            self::assertSame('failed', DeliveryEstimates::refresh(self::$appDb)['done']);
        } finally {
            \CW\Schema\Grants::apply(self::$db, \CW\Tests\Support\TestDb::name(), $user);
            if (property_exists(DeliveryEstimates::class, 'log')) {
                DeliveryEstimates::$log = null;
            }
        }
        self::assertStringNotContainsString(Words::PROFIT['est_updating'], $fin->get('/ui/profit/real', $q)->text(), 'the grant back: the estimate again');
    }

    /**
     * DE18 (the Codex review of 7ef6aadd, M lock timeout): another worker holds the estimate's lock past the page's wait: Real profit without its
     * line and with the note "updating", the drill-down with the note only; the next page has the line again (each page decides for itself). A
     * page's own evaluation shows the drill-down's ended list as coming with the next refresh; after the refresh, the list.
     */
    public function testPastTheLocksWaitThePagesSayUpdatingAndTheEndedListComesWithTheRefresh(): void
    {
        self::assertArrayHasKey('est_updating', Words::PROFIT, 'the words (DE18)');
        $fin = $this->signIn($this->uiUser('finance'));
        $q = ['period' => 'choose', 'from' => '2026-11-01', 'to' => '2026-11-30'];
        self::mode('on');
        $holder = \CW\Tests\Support\TestDb::connect();
        self::assertSame(1, (int) $holder->value('SELECT GET_LOCK(?, 0)', [\CW\Profit\DeliveryEstimateCache::lockName(self::$db)]));
        \CW\Profit\DeliveryEstimateCache::$lockWait = 1;
        try {
            $real = $fin->get('/ui/profit/real', $q);
            self::assertSame(200, $real->status, $real->describe());
            self::assertStringContainsString(Words::PROFIT['est_updating'], $real->text());
            self::assertNotContains(Words::PROFIT['real_delivery_est'], array_column(self::rows($real, 'real-profit'), 0), 'Real profit without the estimate line');
            $drill = $fin->get('/ui/profit/not-billed', $q + ['store' => $this->vpg]);
            self::assertSame(200, $drill->status, $drill->describe());
            self::assertStringContainsString(Words::PROFIT['est_updating'], $drill->text());
            self::assertStringNotContainsString(Words::say('PROFIT', 'est_real_line', '£3.76'), $drill->text());
        } finally {
            $holder->value('SELECT RELEASE_LOCK(?)', [\CW\Profit\DeliveryEstimateCache::lockName(self::$db)]);
            \CW\Profit\DeliveryEstimateCache::$lockWait = 15;
        }
        $real = $fin->get('/ui/profit/real', $q);
        self::assertStringNotContainsString(Words::PROFIT['est_updating'], $real->text(), 'the next page decides for itself');
        self::assertContains(Words::PROFIT['real_delivery_est'], array_column(self::rows($real, 'real-profit'), 0));
        $drill = $fin->get('/ui/profit/not-billed', $q + ['store' => $this->vpg]);
        self::assertStringContainsString(Words::PROFIT['est_ended_pending'], $drill->text(), 'a page\'s own evaluation: the ended list comes with the refresh');
        \CW\Profit\DeliveryEstimates::refresh(self::$db);
        $drill = $fin->get('/ui/profit/not-billed', $q + ['store' => $this->vpg]);
        self::assertStringNotContainsString(Words::PROFIT['est_ended_pending'], $drill->text(), 'after the refresh: the list of its generation');
        self::assertStringContainsString(Words::say('PROFIT', 'est_real_line', '£3.76'), $drill->text());
    }
}
