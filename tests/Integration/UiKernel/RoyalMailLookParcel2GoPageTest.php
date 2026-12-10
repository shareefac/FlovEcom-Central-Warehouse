<?php

declare(strict_types=1);

namespace CW\Tests\Integration\UiKernel;

use CW\Caller;
use CW\Profit\OrderSnapshots;
use CW\Profit\P2gApi;
use CW\Profit\Parcel2Go;
use CW\Tests\Support\FakeP2gHttp;
use CW\Tests\Support\FakePdfText;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\P2gFixtures;
use CW\Tests\Support\RmBill;
use CW\Tests\Support\RmFixtures;
use CW\Tests\Support\UiResponse;
use CW\Ui\Words;

/**
 * CW-1246 through the real /ui kernel (the Codex final review L5): a Royal Mail bill's CHECK page and, once stored, its own page say how many
 * Parcel2Go parcels the "needs a look" list leaves off, in one muted line; a page with none left off has no such line.
 */
final class RoyalMailLookParcel2GoPageTest extends KernelUiTestCase
{
    private const DAY = '2026-11-20';
    private const RM = 'Royal Mail Tracked 48 Small Parcel';

    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/cw_rm_p2g_ui_' . bin2hex(random_bytes(5));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
        parent::tearDown();
    }

    /** An order of one goods line with one hand-typed parcel of a Royal Mail-shape number. */
    private static function order(int $ch, string $ref, string $tracking, string $label): void
    {
        (new OrderSnapshots(self::$db))->store($ch, $ref, ['v' => 1, 'version' => 1, 'order_no' => $ref, 'status' => 'completed', 'placed_at' => '2026-11-19T08:00:00Z',
            'paid_at' => '2026-11-19T09:00:00Z', 'gateway' => 'globalpay', 'currency' => 'GBP', 'parent_ref' => null,
            'lines' => [['line_id' => '8' . $ref, 'variant_id' => '40123', 'qty' => 1, 'price_inc' => 1200, 'discount_inc' => 0, 'cancelled' => false, 'refund_inc' => 0,
                'free' => false]], 'delivery' => ['method_id' => '5', 'method' => 'Royal Mail', 'charged_inc' => 399, 'refund_inc' => 0], 'order_refund_inc' => 0,
            'grand_inc' => 1599, 'parcels' => [['parcel_ref' => 'odl:' . $ref, 'tracking_no' => $tracking, 'carrier' => 'manual', 'service_code' => '', 'service' => '',
                'status' => 'generated', 'label_at' => $label, 'shipped_at' => $label, 'manual' => true, 'partial' => false]]], 'api');
    }

    /** Parcel2Go's job, its answers scripted (never a request to Parcel2Go): one Royal Mail label of 319p for this tracking number. */
    private static function parcel2go(string $tracking): void
    {
        $at = static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-11-25 12:00:00', new \DateTimeZone('UTC'));
        $p2g = new Parcel2Go(self::$db, $at);
        $p2g->switchOn(Caller::system('p2g_test'), 'p2g_vapeandgo', '2026-11-01');
        $lines = [P2gFixtures::apiLine(150000401, 96000401, self::DAY . 'T09:00:00Z', 1, 'OrderProcess', self::RM)];
        $pdf = new FakePdfText([P2gFixtures::pdf(96000401) => P2gFixtures::invoiceText(96000401, '20/11/2026', [[150000401, self::RM, 1, 319, 64]])]);
        $http = new FakeP2gHttp(static function (string $m, string $p) use ($lines, $tracking): array {
            return match (true) {
                $p === '/api/me/orders/detail' => [200, ['Orders' => $lines]],
                $p === '/api/tracking/150000401' => [200, ['Results' => [['ParcelNumber' => $tracking, 'Description' => 'Test Person signed']]]],
                $p === '/api/invoices/96000401?referenceType=OrderId' => [200, ['OrderId' => 96000401, 'Base64EncodedInvoice' => base64_encode(P2gFixtures::pdf(96000401))]],
                default => [404, ''],
            };
        });
        $p2g->run(Caller::system('p2g_test'), 'p2g_vapeandgo', new P2gApi(P2gFixtures::key('p2g_vapeandgo'), $http, static function (int $s): void {
        }), $pdf);
    }

    private static function leftOffLine(UiResponse $r): ?string
    {
        $n = (new \DOMXPath($r->dom()))->query('//p[contains(@class, "delivery-rm-look-p2g")]');
        return $n === false || $n->length === 0 ? null : trim((string) preg_replace('/\s+/u', ' ', (string) $n->item(0)?->textContent));
    }

    public function testTheCheckPageAndTheBillPageSayHowManyParcel2GoParcelsAreLeftOff(): void
    {
        $vpg = (int) $this->site('vapeandgo', 'live')->channelId;
        $vb = (int) $this->site('vapebig', 'live')->channelId;
        $ef = (int) $this->site('electrofag', 'live')->channelId;
        self::$db->exec("INSERT INTO reservation (channel_id, order_ref, status, committed_at, created_at) VALUES (?, '9000000', 'committed', "
            . "'2026-10-28 10:28:00', '2026-10-28 10:28:00')", [$vpg]);
        P2gFixtures::accounts(self::$db, $vpg, $vb, $ef);
        $acct = RmFixtures::account(self::$db, $vpg)['account'];
        self::order($vpg, '1570401', 'YD000000401GB', self::DAY . 'T10:00:00Z'); // sent through Parcel2Go
        self::order($vpg, '1570402', 'YD000000402GB', self::DAY . 'T10:05:00Z'); // in no report, not Parcel2Go
        $job = $this->signIn($this->uiUser('delivery_bills'));
        // before Parcel2Go's bill: nothing left off, no line
        $path = $this->dir . '/bill.html';
        file_put_contents($path, RmBill::page([RmBill::line(self::DAY, 'TPL', 2, 508, '943')], ['invoice' => '9070001246', 'date' => 'Nov 23, 2026']));
        $upload = function () use ($job, $acct, $path): UiResponse {
            $page = $job->get('/ui/profit/delivery');
            self::assertSame(200, $page->status, $page->describe());
            return $job->postMultipart('/ui/profit/delivery/upload', ['carrier' => 'royal_mail', 'account' => (string) $acct] + $page->form('/ui/profit/delivery/upload'),
                ['file' => ['path' => $path, 'name' => 'bill.html']]);
        };
        $before = $upload();
        self::assertSame(200, $before->status, $before->describe() . ' ' . implode(' | ', self::$log));
        self::assertNull(self::leftOffLine($before), 'nothing left off: no line');
        self::assertStringContainsString('YD000000401GB', $before->text());
        // Parcel2Go's price on 1570401's parcel: the check page leaves it off and says so
        self::parcel2go('YD000000401GB');
        $check = $upload();
        self::assertSame(200, $check->status, $check->describe() . ' ' . implode(' | ', self::$log));
        self::assertSame(Words::say('DELIVERY', 'rm_look_parcel2go', '1'), self::leftOffLine($check));
        self::assertStringNotContainsString('YD000000401GB', $check->text());
        self::assertStringContainsString('YD000000402GB', $check->text(), 'the other parcel in no report is still listed');
        // stored: the bill's own page says the same
        $stored = $job->post('/ui/profit/delivery/store', $check->form('/ui/profit/delivery/store'));
        self::assertSame(303, $stored->status, $stored->describe() . ' ' . implode(' | ', self::$log));
        $id = (int) self::$db->value("SELECT id FROM carrier_invoice WHERE status = 'live' AND invoice_no = '9070001246'");
        $page = $job->get('/ui/profit/delivery/' . $id);
        self::assertSame(200, $page->status, $page->describe() . ' ' . implode(' | ', self::$log));
        self::assertSame(Words::say('DELIVERY', 'rm_look_parcel2go', '1'), self::leftOffLine($page));
        self::assertStringNotContainsString('YD000000401GB', $page->text());
        self::assertStringContainsString('YD000000402GB', $page->text());
    }
}
