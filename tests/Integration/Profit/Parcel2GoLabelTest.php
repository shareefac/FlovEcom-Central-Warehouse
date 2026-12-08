<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Profit\P2gApi;
use CW\Profit\Parcel2Go;
use CW\Tests\Support\FakeP2gHttp;
use CW\Tests\Support\FakePdfText;
use CW\Tests\Support\P2gFixtures;
use CW\Tests\Support\P2gTestCase;

/**
 * CW-1234 (docs/decisions.md PGL15), end to end with Parcel2Go's answers scripted (never a request to Parcel2Go): since 27 Nov 2026 the
 * tracking feed names no number for most Royal Mail labels, so their money waited on the shop's "not on an order" line. Now the job reads the
 * number printed on the label (one label call a line, of a Royal Mail or DPD line with its hash, paid 30 minutes ago at least, at most 20 a
 * run, a line whose label gave nothing again 6 hours later) and puts it by the same rule as the feed's (as many new numbers as parcels without
 * one, never over a number); the same run's replan moves the money onto the order. The DPD feed's "<14 digits>*<digits>" is its 14 digits.
 * The label's PDF and text (the customer's name and address) are kept nowhere. After each, the days are what a rebuild works out.
 */
final class Parcel2GoLabelTest extends P2gTestCase
{
    private const RM = 'Royal Mail Tracked 48 Small Parcel';
    private const EVRI = 'Evri Europe Standard Parcelshop';

    /** A line of the recent list of this courier ('Royal Mail' unless said). @return array<string, mixed> */
    private static function rmLine(int $olid, int $tx, string $paid, int $parcels = 1, string $courier = 'Royal Mail', string $service = self::RM): array
    {
        return ['Courier' => $courier] + P2gFixtures::apiLine($olid, $tx, $paid, $parcels, 'OrderProcess', $service);
    }

    /** A label's text as pdftotext gives one: the customer's name and address around the number. */
    private static function labelText(string ...$numbers): string
    {
        $out = ['  ROYAL MAIL                     Tracked 48', '', '  ' . P2gFixtures::PERSON, '  ' . P2gFixtures::ADDRESS, ''];
        foreach ($numbers as $n) {
            $out[] = '  ' . $n . '            Ref: P2G';
        }
        return implode("\n", $out) . "\n\f";
    }

    private static function labelPdf(int $olid, int $i = 1): string
    {
        return '%PDF-1.4 test label ' . $olid . '-' . $i;
    }

    /**
     * One run with Parcel2Go's answers scripted: the list, the invoices (transaction => text), the feed (P2G number => [status, events' numbers])
     * and the labels (P2G number => [status, the label texts] or a status alone).
     *
     * @param list<array<string, mixed>> $lines
     * @param array<int, string> $invoices
     * @param array<int, list<?string>> $feed numbers of the line's events (null: an event with no number), 404 when not named
     * @param array<int, int|list<string>> $labels each label's text, or a status
     * @return array{0: array<string, mixed>, 1: FakeP2gHttp}
     */
    private function pullLabels(array $lines, array $invoices = [], array $feed = [], array $labels = [], string $key = 'p2g_vapebig', ?float $deadline = null,
        ?\Closure $slowFeed = null): array
    {
        $pdf = new FakePdfText();
        foreach ($invoices as $tx => $text) {
            $pdf->texts[P2gFixtures::pdf($tx)] = $text;
        }
        foreach ($labels as $olid => $texts) {
            foreach (is_array($texts) ? $texts : [] as $i => $text) {
                $pdf->texts[self::labelPdf($olid, $i + 1)] = $text;
            }
        }
        $http = new FakeP2gHttp(static function (string $m, string $p) use ($lines, $invoices, $feed, $labels, $slowFeed): array {
            if ($p === '/api/me/orders/detail') {
                return [200, ['Orders' => $lines]];
            }
            if (preg_match('#^/api/tracking/([0-9]+)$#', $p, $x) === 1) {
                if ($slowFeed !== null) {
                    $slowFeed();
                }
                $f = $feed[(int) $x[1]] ?? null;
                return match (true) {
                    $f === null => [404, ''],
                    $f === ['503'] => [503, 'down'],
                    $f === ['403'] => [403, 'refused'],
                    default => [200, ['Results' => array_map(static fn (?string $t): array => ['ParcelNumber' => $t, 'Description' => 'Test Person signed'], $f)]],
                };
            }
            if (preg_match('#^/api/invoices/([0-9]+)\?referenceType=OrderId$#', $p, $x) === 1 && isset($invoices[(int) $x[1]])) {
                return [200, ['OrderId' => (int) $x[1], 'Base64EncodedInvoice' => base64_encode(P2gFixtures::pdf((int) $x[1]))]];
            }
            if (preg_match('#^/api/labels/([0-9]+)\?#', $p, $x) === 1) {
                $l = $labels[(int) $x[1]] ?? 404;
                if (is_int($l)) {
                    return [$l, ''];
                }
                $olid = (int) $x[1];
                return [200, ['SuccessfulLabels' => count($l), 'FailedLabels' => 0, 'Base64EncodedLabels' => array_map(static fn (int $i): string => base64_encode(self::labelPdf($olid,
                    $i + 1)), array_keys($l))]];
            }
            return [404, ''];
        });
        $api = new P2gApi(P2gFixtures::key($key), $http, static function (int $s): void {
        });
        return [$this->p2g()->run(self::sys(), $key, $api, $pdf, $deadline), $http];
    }

    /** @return list<int> the P2G numbers whose label was asked for */
    private static function labelCalls(FakeP2gHttp $http): array
    {
        $out = [];
        foreach ($http->requests as $q) {
            P2gApi::allowed($q['method'], $q['path']);
            if (preg_match('#^/api/labels/([0-9]+)\?#', $q['path'], $x) === 1) {
                $out[] = (int) $x[1];
            }
        }
        return $out;
    }

    /** @return list<?string> a line's parcels' numbers, in parcel order */
    private static function numbers(int $olid): array
    {
        return array_map(static fn (?string $t): ?string => $t, self::$db->column('SELECT tracking_no FROM p2g_parcel WHERE order_line_id = ? ORDER BY parcel_no', [$olid]));
    }

    public function testARoyalMailLabelsNumberPutsItsMoneyOnItsOrder(): void
    {
        $this->on('p2g_vapebig');
        self::order($this->vpg, '1570401', '2026-11-23T09:00:00Z', ['YD000000401GB' => '2026-11-24T09:30:00Z']);
        [$r, $http] = $this->pullLabels([self::rmLine(150000401, 96000401, '2026-11-24T10:00:00Z')], [96000401 => P2gFixtures::invoiceText(96000401, '24/11/2026',
            [[150000401, self::RM, 1, 319, 64]])], [150000401 => [null, null]], [150000401 => [self::labelText('YD 0000 0040 1GB')]]);
        self::assertSame(['ok', 1, 1, 1, 1], [$r['result'], $r['labels_asked'], $r['label_found'], $r['tracking_found'], $r['priced']]);
        self::assertSame([150000401], self::labelCalls($http), 'one label call; the feed was asked first');
        self::assertSame('/api/labels/150000401?referenceType=OrderLineId&detailLevel=Labels&labelMedia=A4&labelFormat=PDF&hash=hashOf150000401abc%3D',
            array_values(array_filter(array_column($http->requests, 'path'), static fn (string $p): bool => str_starts_with($p, '/api/labels/')))[0]);
        self::assertSame(['YD000000401GB'], self::numbers(150000401));
        self::assertSame('tracking_api', (string) self::$db->value('SELECT tracking_source FROM p2g_parcel WHERE order_line_id = 150000401'), 'Parcel2Go\'s API (its label)');
        self::assertSame(['order|vpg|label' => 319], $this->where(), 'the Vape Big account\'s label on its Vape and Go order');
        self::assertSame(['2026-11-23|delivery_cost' => 319], self::days($this->vpg));
        $audit = self::$db->one("SELECT entity_type, entity_id, detail FROM audit_log WHERE action = 'p2g.label_tracking'");
        self::assertSame('p2g_line', $audit['entity_type']);
        $detail = json_decode((string) $audit['detail'], true);
        ksort($detail);
        self::assertSame(['account' => 'p2g_vapebig', 'line' => 150000401, 'parcels' => [['parcel' => 1, 'tracking' => 'YD000000401GB']]], $detail,
            'the parcels the label filled, by number: what a data undo names');
        $this->assertNothingOfTheLabelKept();
        $this->assertClean();
    }

    public function testALineAlreadyOnTheShopsLineMovesToItsOrderWhenItsLabelIsRead(): void
    {
        // point 3 of the brief: a label paid on 20 Nov, its money on Vape Big's "not on an order" (no tracking number after the wait) since; its
        // label not ready at first (404): asked again only 6 hours later (not at the next runs); then read: the replan of that run moves the money
        $this->on('p2g_vapebig');
        self::order($this->vpg, '1570402', '2026-11-19T09:00:00Z', ['YD000000402GB' => '2026-11-20T09:30:00Z']);
        $line = [self::rmLine(150000402, 96000402, '2026-11-20T10:00:00Z')];
        $inv = [96000402 => P2gFixtures::invoiceText(96000402, '20/11/2026', [[150000402, self::RM, 1, 324, 65]])];
        [$r, $http] = $this->pullLabels($line, $inv, [150000402 => [null]], [150000402 => 404]);
        self::assertSame([150000402], self::labelCalls($http));
        self::assertSame([1, 0], [$r['labels_asked'], $r['label_found']]);
        self::assertSame(['shop|vb|no_tracking' => 324], $this->where(), 'no number after the wait: the main shop\'s line');
        self::assertSame(['2026-11-20|delivery_other' => 324], self::days($this->vb));
        self::assertSame('2026-11-25 18:00:00', substr((string) self::p2gLine(150000402)['track_next_at'], 0, 19), 'nothing from its label: asked again 6 hours later');
        $this->clockAt = '2026-11-25 14:00:00';
        [, $http] = $this->pullLabels($line, $inv, [150000402 => [null]], [150000402 => [self::labelText('YD000000402GB')]]);
        self::assertSame([], self::labelCalls($http), 'not before its time');
        self::assertSame(0, count(array_filter($http->requests, static fn (array $q): bool => str_starts_with($q['path'], '/api/tracking/'))));
        $this->clockAt = '2026-11-25 18:05:00';
        [$r, $http] = $this->pullLabels($line, $inv, [150000402 => [null]], [150000402 => [self::labelText('YD000000402GB')]]);
        self::assertSame([150000402], self::labelCalls($http));
        self::assertSame([1, 1, 1], [$r['label_found'], $r['tracking_found'], $r['placed']]);
        self::assertSame(['order|vpg|label' => 324], $this->where(), 'the same run\'s replan moved it onto its order');
        self::assertSame([], self::days($this->vb), 'Vape Big\'s line back to 0');
        self::assertSame(['2026-11-19|delivery_cost' => 324], self::days($this->vpg));
        $this->assertNothingOfTheLabelKept();
        $this->assertClean();
    }

    public function testOnlyTheLinesTheFeedLeftEmptyOfTheReadCouriersAreAsked(): void
    {
        // asked: Royal Mail with no number from the feed (404, or events with none, or the feed refusing); DPD alike. Never: Evri; a Royal Mail
        // line the feed gave its number; one paid less than 30 minutes ago; one with no hash; one the feed could not be reached for; one older
        // than the 60 days the tracking step reads
        $this->on('p2g_vapebig', '2026-09-01');
        $evri = self::rmLine(150000411, 96000411, '2026-11-24T10:00:00Z', 1, 'Evri', self::EVRI);
        $fed = self::rmLine(150000412, 96000412, '2026-11-24T10:00:00Z');
        $fresh = self::rmLine(150000413, 96000413, '2026-11-25T11:40:00Z');
        $noHash = self::rmLine(150000414, 96000414, '2026-11-24T10:00:00Z');
        unset($noHash['Hash']);
        $down = self::rmLine(150000415, 96000415, '2026-11-24T10:00:00Z');
        $old = self::rmLine(150000416, 96000416, '2026-09-20T10:00:00Z');
        $notFound = self::rmLine(150000417, 96000417, '2026-11-24T10:00:00Z');
        $refused = self::rmLine(150000418, 96000418, '2026-11-24T10:00:00Z');
        $dpd = self::rmLine(150000419, 96000419, '2026-11-24T10:00:00Z', 1, 'DPD', 'DPD Next Day');
        $labels = [];
        foreach ([150000411, 150000412, 150000413, 150000414, 150000415, 150000416, 150000417, 150000418] as $olid) {
            $labels[$olid] = [self::labelText('YD00000' . substr((string) $olid, -4) . 'GB')];
        }
        $labels[150000419] = ["DPD\nParcel No. 1550 1234 5678 19\n" . P2gFixtures::PERSON . "\n"];
        [$r, $http] = $this->pullLabels([$evri, $fed, $fresh, $noHash, $down, $old, $notFound, $refused, $dpd], [], [150000411 => [null], 150000412 => ['YD 0000 0041 2GB'],
            150000413 => [null], 150000414 => [null], 150000415 => ['503'], 150000416 => [null], 150000418 => ['403'], 150000419 => [null]], $labels);
        self::assertSame([150000417, 150000418, 150000419], self::labelCalls($http));
        self::assertSame([[null], ['YD000000412GB'], [null], [null], [null], [null], ['YD000000417GB'], ['YD000000418GB'], ['15501234567819']],
            array_map(self::numbers(...), range(150000411, 150000419)));
        self::assertSame(0, count(array_filter($http->requests, static fn (array $q): bool => $q['path'] === '/api/tracking/150000416')), 'older than 60 days: not read');
        self::assertSame([3, 3], [$r['labels_asked'], $r['label_found']]);
    }

    public function testAtMostTwentyLabelsARunTheOldestFirst(): void
    {
        $this->on('p2g_vapebig');
        $lines = [];
        $labels = [];
        for ($i = 0; $i < 25; $i++) {
            $olid = 150000430 + $i;
            $lines[] = self::rmLine($olid, 96000430 + $i, (new \DateTimeImmutable('2026-11-23 00:00:00'))->modify('+' . $i . ' hours')->format('Y-m-d\TH:i:s\Z'));
            $labels[$olid] = [self::labelText(sprintf('YD%09dGB', 430 + $i))];
        }
        [$r, $http] = $this->pullLabels($lines, [], [], $labels);
        self::assertSame(range(150000430, 150000449), self::labelCalls($http), 'the 20 paid first, once each');
        self::assertSame([Parcel2Go::LABELS_PER_RUN, 20], [$r['labels_asked'], $r['label_found']]);
        self::assertSame([null], self::numbers(150000450), 'the 21st waits for a later run');
        self::assertSame(['YD000000449GB'], self::numbers(150000449));
    }

    public function testNoNumberIsGuessedAndNoneIsOverwritten(): void
    {
        // a line of two parcels: one label printing one number is not two numbers (nothing put); a label printing two numbers: nothing; the export
        // gave parcel 1's number: its two labels give parcel 2's (parcel 1's stays as it was)
        $this->on('p2g_vapebig');
        $two = self::rmLine(150000461, 96000461, '2026-11-24T10:00:00Z', 2);
        $ambiguous = self::rmLine(150000462, 96000462, '2026-11-24T10:00:00Z');
        [$r, $http] = $this->pullLabels([$two, $ambiguous], [], [], [150000461 => [self::labelText('YD000000461GB')], 150000462 => [self::labelText('YD000000462GB',
            'YD000000463GB')]]);
        self::assertSame([150000461, 150000462], self::labelCalls($http));
        self::assertSame([[null, null], [null]], [self::numbers(150000461), self::numbers(150000462)]);
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'p2g.label_tracking'"));
        self::assertSame(0, $r['label_found']);
        self::$db->exec("UPDATE p2g_parcel SET tracking_no = 'YD000000461GB', tracking_source = 'report' WHERE order_line_id = 150000461 AND parcel_no = 1");
        $this->clockAt = '2026-11-25 18:00:00';
        [$r, $http] = $this->pullLabels([$two, $ambiguous], [], [], [150000461 => [self::labelText('YD000000999GB'), self::labelText('YD000000465GB')]]);
        self::assertSame([150000461, 150000462], self::labelCalls($http), 'asked again 6 hours later');
        self::assertSame([['YD000000461GB', null], 0], [self::numbers(150000461), $r['label_found']],
            'two new numbers for one parcel without a number: nothing (never over parcel 1\'s)');
        $this->clockAt = '2026-11-26 01:00:00';
        [$r] = $this->pullLabels([$two, $ambiguous], [], [], [150000461 => [self::labelText('YD000000461GB'), self::labelText('YD000000465GB')]]);
        self::assertSame(['YD000000461GB', 'YD000000465GB'], self::numbers(150000461), 'parcel 2 takes the one new number');
        self::assertSame('report', (string) self::$db->value('SELECT tracking_source FROM p2g_parcel WHERE order_line_id = 150000461 AND parcel_no = 1'));
        self::assertSame(1, $r['label_found']);
        self::assertSame([['parcel' => 2, 'tracking' => 'YD000000465GB']], json_decode((string) self::$db->value("SELECT detail FROM audit_log WHERE action = "
            . "'p2g.label_tracking' AND entity_id LIKE '%:150000461'"), true)['parcels'], 'only parcel 2 is the label\'s');
    }

    public function testTheDpdFeedsStarNumberPutsItsMoneyOnItsOrder(): void
    {
        $this->on();
        self::order($this->vpg, '1570471', '2026-11-23T09:00:00Z', ['15501234567871' => '2026-11-24T09:30:00Z'], 'dpd');
        [$r, $http] = $this->pullLabels([self::rmLine(150000471, 95000471, '2026-11-24T10:00:00Z', 1, 'DPD', 'DPD Next Day')], [95000471 => P2gFixtures::invoiceText(95000471,
            '24/11/2026', [[150000471, 'DPD Next Day', 1, 600, 120]])], [150000471 => ['15501234567871*12345']], [], 'p2g_vapeandgo');
        self::assertSame([], self::labelCalls($http), 'the feed gave it: no label read');
        self::assertSame([1, 0], [$r['tracking_found'], $r['labels_asked']]);
        self::assertSame(['15501234567871'], self::numbers(150000471));
        self::assertSame(['order|vpg|label' => 600], $this->where());
        $this->assertClean();
    }

    public function testTheRunsDeadlineStopsTheLabels(): void
    {
        // the feed took the run to within 20 s of its deadline: no label is asked (the next run goes on)
        $this->on('p2g_vapebig');
        $deadline = microtime(true) + 23.0;
        [$r, $http] = $this->pullLabels([self::rmLine(150000481, 96000481, '2026-11-24T10:00:00Z')], [], [150000481 => [null]], [150000481 => [self::labelText('YD000000481GB')]],
            'p2g_vapebig', $deadline, static function (): void {
                usleep(3_500_000);
            });
        self::assertSame(1, count(array_filter($http->requests, static fn (array $q): bool => $q['path'] === '/api/tracking/150000481')), 'the feed was asked');
        self::assertSame([], self::labelCalls($http));
        self::assertSame([0, 'ok'], [$r['labels_asked'], $r['result']]);
    }

    /** Nothing of a label's PDF or text (the customer's name and address) is kept: the Parcel2Go tables, the runs, the audit. */
    private function assertNothingOfTheLabelKept(): void
    {
        $kept = (string) json_encode([self::$db->all('SELECT * FROM p2g_line'), self::$db->all('SELECT * FROM p2g_parcel'), self::$db->all('SELECT * FROM p2g_run'),
            self::$db->all("SELECT * FROM audit_log WHERE action LIKE 'p2g.%'")]);
        foreach ([P2gFixtures::PERSON, 'Test Street', 'TT1 1TT', 'ROYAL MAIL', 'PDF-1.4', 'Ref: P2G'] as $never) {
            self::assertStringNotContainsString($never, $kept, "{$never} is never kept");
        }
    }
}
