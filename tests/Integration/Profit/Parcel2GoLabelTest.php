<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\CwException;
use CW\Profit\P2gApi;
use CW\Profit\Parcel2Go;
use CW\Tests\Support\FakeP2gHttp;
use CW\Tests\Support\FakePdfText;
use CW\Tests\Support\P2gFixtures;
use CW\Tests\Support\P2gTestCase;
use CW\Tests\Support\TestDb;

/**
 * CW-1234 (docs/decisions.md PGL15), end to end with Parcel2Go's answers scripted (never a request to Parcel2Go): since 27 Nov 2026 the
 * tracking feed names no number for most Royal Mail labels, so their money waited on the shop's "not on an order" line. Now the job reads the
 * number printed on the label (a Royal Mail line whose feed named NO number, with its hash, paid 30 minutes ago at least; at most 20 label GETs
 * a run, every try counted, within the labels' time; its next try 6 hours away written before the label is asked for) and puts it only when the
 * label names one number for each of the line's parcels and every number it holds (never over a number); such a number goes only on a Royal
 * Mail CW parcel; the same run's replan moves the money onto the order. A DPD line's feed "<14 digits>*<digits>" is its 14 digits (no other
 * line's). The label's PDF and text (the customer's name and address) are kept nowhere. After each, the days are what a rebuild works out.
 * PGL16 (the focused re-check of 8 Dec 2026): a label's number is its ONE Royal Mail number printed at least twice; a label naming another line,
 * an answer reporting failed labels or not one label a parcel: nothing, counted failed; an answer with no label: empty, never read; the job's
 * line "labels: N read, M numbers, E empty, U unavailable (404/408), F failed"; the way back (--label-undo) clears the numbers labels put that
 * placed nothing on an order, under the Parcel2Go lock, before a rollback release (no label guard) could pin one.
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

    /** A label's text as pdftotext gives one: the customer's name and address around the number, printed twice (the barcode's caption, the tracking field). */
    private static function labelText(string ...$numbers): string
    {
        $out = ['  ROYAL MAIL                     Tracked 48', '', '  ' . P2gFixtures::PERSON, '  ' . P2gFixtures::ADDRESS, ''];
        foreach ($numbers as $n) {
            $out[] = '  ' . $n . '            Ref: P2G';
            $out[] = '  Tracking number: ' . $n;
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
     * @param array<int, int|list<string>|array{texts: list<string>, extra: array<string, mixed>}> $labels each label's text, or a status, or the texts
     *   with fields of the answer replaced (extra: 'FailedLabels', 'Base64EncodedLabels' ...)
     * @return array{0: array<string, mixed>, 1: FakeP2gHttp}
     */
    private function pullLabels(array $lines, array $invoices = [], array $feed = [], array $labels = [], string $key = 'p2g_vapebig', ?float $deadline = null,
        ?\Closure $slowFeed = null, ?\Closure $slowLabel = null, ?Parcel2Go $p2g = null): array
    {
        $pdf = new FakePdfText();
        foreach ($invoices as $tx => $text) {
            $pdf->texts[P2gFixtures::pdf($tx)] = $text;
        }
        foreach ($labels as $olid => $texts) {
            foreach (is_array($texts) ? (array_is_list($texts) ? $texts : $texts['texts']) : [] as $i => $text) {
                $pdf->texts[self::labelPdf($olid, $i + 1)] = $text;
            }
        }
        $http = new FakeP2gHttp(static function (string $m, string $p) use ($lines, $invoices, $feed, $labels, $slowFeed, $slowLabel): array {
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
                if ($slowLabel !== null) {
                    $slowLabel();
                }
                $l = $labels[(int) $x[1]] ?? 404;
                if (is_int($l)) {
                    return [$l, ''];
                }
                $olid = (int) $x[1];
                $texts = array_is_list($l) ? $l : $l['texts'];
                $answer = ['SuccessfulLabels' => count($texts), 'FailedLabels' => 0, 'Base64EncodedLabels' => array_map(static fn (int $i): string => base64_encode(
                    self::labelPdf($olid, $i + 1)), array_keys($texts))];
                return [200, array_is_list($l) ? $answer : array_replace($answer, $l['extra'])];
            }
            return [404, ''];
        });
        $api = new P2gApi(P2gFixtures::key($key), $http, static function (int $s): void {
        });
        return [($p2g ?? $this->p2g())->run(self::sys(), $key, $api, $pdf, $deadline), $http];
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
        self::assertSame(['ok', 1, 1, 1, 1, 1, 0, 0], [$r['result'], $r['label_gets'], $r['labels_read'], $r['label_found'], $r['tracking_found'], $r['priced'],
            $r['labels_unavailable'], $r['labels_failed']]);
        self::assertSame([150000401], self::labelCalls($http), 'one label call; the feed was asked first');
        self::assertSame('/api/labels/150000401?referenceType=OrderLineId&detailLevel=Labels&labelMedia=A4&labelFormat=PDF&hash=' . P2gFixtures::labelHash(150000401),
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
        self::assertSame([1, 0, 0, 1, 0], [$r['label_gets'], $r['labels_read'], $r['label_found'], $r['labels_unavailable'], $r['labels_failed']]);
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
        // asked: Royal Mail with no number from the feed (404, or events with none, or the feed refusing). Never: Evri; DPD (its label prints no
        // number CW reads: the lead's probe); a Royal Mail line the feed gave its number; one paid less than 30 minutes ago; one with no hash; one
        // the feed could not be reached for; one older than the 60 days the tracking step reads
        $this->on('p2g_vapebig', '2026-09-01');
        $evri = self::rmLine(150000411, 96000411, '2026-11-24T10:00:00Z', 1, 'Evri', self::EVRI);
        $fed = self::rmLine(150000412, 96000412, '2026-11-24T10:00:00Z');
        $fresh = self::rmLine(150000413, 96000413, '2026-11-25T11:40:00Z');
        $noHash = self::rmLine(150000414, 96000414, '2026-11-24T10:00:00Z');
        unset($noHash['Hash']);
        $noHash['Links'] = array_slice(P2gFixtures::links(150000414, 96000414), 0, 3); // PGL18: nor a label link (the basket's pages only)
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
        self::assertSame([150000417, 150000418], self::labelCalls($http));
        self::assertSame([[null], ['YD000000412GB'], [null], [null], [null], [null], ['YD000000417GB'], ['YD000000418GB'], [null]],
            array_map(self::numbers(...), range(150000411, 150000419)));
        self::assertSame(0, count(array_filter($http->requests, static fn (array $q): bool => $q['path'] === '/api/tracking/150000416')), 'older than 60 days: not read');
        self::assertSame([2, 2, 2], [$r['label_gets'], $r['labels_read'], $r['label_found']]);
    }

    public function testAFeedNamingNumbersIsNeverSecondGuessedByTheLabel(): void
    {
        // the final review: the feed names two numbers for a line of one parcel (nothing put: never a guess); its label is NOT asked (a third
        // number from it could otherwise win)
        $this->on('p2g_vapebig');
        [$r, $http] = $this->pullLabels([self::rmLine(150000421, 96000421, '2026-11-24T10:00:00Z')], [], [150000421 => ['YD000000421GB', 'YD000000422GB']],
            [150000421 => [self::labelText('YD000000423GB')]]);
        self::assertSame([], self::labelCalls($http));
        self::assertSame([[null], 0, 0], [self::numbers(150000421), $r['label_gets'], $r['tracking_found']]);
        self::assertSame('2026-11-25 13:00:00', substr((string) self::p2gLine(150000421)['track_next_at'], 0, 19), 'the feed again in an hour');
    }

    public function testEveryLabelGetCounts(): void
    {
        // the final review: 429s tried again count (6 lines x 4 tries were 24 GETs: now 20); the next test: a label read cut by the labels' time
        // leaves its line 6 hours away (written BEFORE the label was asked for) and nothing put
        $this->on('p2g_vapebig');
        $lines = [];
        $labels = [];
        for ($i = 0; $i < 6; $i++) {
            $lines[] = self::rmLine(150000501 + $i, 96000501 + $i, '2026-11-24T10:0' . $i . ':00Z');
            $labels[150000501 + $i] = 429;
        }
        [$r, $http] = $this->pullLabels($lines, [], [], $labels);
        self::assertSame(Parcel2Go::LABELS_PER_RUN, count(self::labelCalls($http)), 'every GET counted, a 429 tried again too');
        self::assertSame([20, 0, 0, 5], [$r['label_gets'], $r['labels_read'], $r['labels_unavailable'], $r['labels_failed']]);
        self::assertSame('2026-11-25 13:00:00', substr((string) self::p2gLine(150000506)['track_next_at'], 0, 19), 'not asked: the feed again in an hour');
        self::assertSame('2026-11-25 18:00:00', substr((string) self::p2gLine(150000505)['track_next_at'], 0, 19));
    }

    public function testALabelCutByTheLabelsTimeLeavesItsLineSixHoursAway(): void
    {
        $this->on('p2g_vapebig');
        $this->clockAt = '2026-11-26 12:00:00';
        $deadline = microtime(true) + Parcel2Go::LABEL_RESERVE_SEC + 2.0;
        [$r, $http] = $this->pullLabels([self::rmLine(150000511, 96000511, '2026-11-24T10:00:00Z')], [], [], [150000511 => [self::labelText('YD000000511GB')]],
            'p2g_vapebig', $deadline, null, static function (): void {
                usleep(2_500_000);
            });
        self::assertSame([150000511], self::labelCalls($http));
        self::assertSame([1, 0, 1], [$r['label_gets'], $r['label_found'], $r['labels_failed']], 'the answer came after the labels\' time: not read');
        self::assertSame([null], self::numbers(150000511));
        self::assertSame('2026-11-26 18:00:00', substr((string) self::p2gLine(150000511)['track_next_at'], 0, 19), 'its 6 hours written before the label was asked for');
    }

    public function testALabelsNumberGoesOnlyOnARoyalMailParcel(): void
    {
        // the final review: a Royal Mail number typed on a UPS parcel is not where a label's number goes (the main shop's "not on an order",
        // other_carrier); a Royal Mail parcel or one made by hand takes it; the feed's numbers as before (whatever the carrier word)
        $this->on('p2g_vapebig');
        self::order($this->vpg, '1570491', '2026-11-23T09:00:00Z', ['YD000000491GB' => '2026-11-24T09:30:00Z'], 'ups');
        self::order($this->vpg, '1570492', '2026-11-23T09:00:00Z', ['YD000000492GB' => '2026-11-24T09:30:00Z'], 'royal_mail');
        self::order($this->vpg, '1570493', '2026-11-23T09:00:00Z', ['YD000000493GB' => '2026-11-24T09:30:00Z'], 'ups');
        self::order($this->vpg, '1570494', '2026-11-23T09:00:00Z', ['YD000000494GB' => '2026-11-24T09:30:00Z']);
        $lines = [];
        $inv = [];
        foreach ([491, 492, 493, 494] as $k) {
            $lines[] = self::rmLine(150000000 + $k, 96000000 + $k, '2026-11-24T10:00:00Z');
            $inv[96000000 + $k] = P2gFixtures::invoiceText(96000000 + $k, '24/11/2026', [[150000000 + $k, self::RM, 1, $k, 0]]);
        }
        [$r, $http] = $this->pullLabels($lines, $inv, [150000493 => ['YD000000493GB']], [150000491 => [self::labelText('YD000000491GB')],
            150000492 => [self::labelText('YD000000492GB')], 150000494 => [self::labelText('YD000000494GB')]]);
        self::assertSame([150000491, 150000492, 150000494], self::labelCalls($http));
        self::assertSame(['order|vpg|label' => 492 + 493 + 494, 'shop|vb|other_carrier' => 491], $this->where());
        self::assertNull(self::$db->value('SELECT cw_parcel_ref FROM p2g_parcel WHERE order_line_id = 150000491'), 'never pinned to the UPS parcel');
        $this->assertClean();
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
        self::assertSame([Parcel2Go::LABELS_PER_RUN, 20, 20], [$r['label_gets'], $r['labels_read'], $r['label_found']]);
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
        [$r, $http] = $this->pullLabels([self::rmLine(150000471, 95000471, '2026-11-24T10:00:00Z', 1, 'DPD', 'DPD Next Day'),
            self::rmLine(150000472, 95000472, '2026-11-24T10:00:00Z', 1, 'Evri', 'Evri Europe Standard Parcelshop')], [95000471 => P2gFixtures::invoiceText(95000471,
            '24/11/2026', [[150000471, 'DPD Next Day', 1, 600, 120]])], [150000471 => ['15501234567871*12345'], 150000472 => ['15501234567872*12345']], [], 'p2g_vapeandgo');
        self::assertSame([], self::labelCalls($http), 'the feed gave it: no label read');
        self::assertSame([1, 0], [$r['tracking_found'], $r['label_gets']]);
        self::assertSame([['15501234567871'], [null]], [self::numbers(150000471), self::numbers(150000472)], 'only a DPD line\'s feed value is read so');
        self::assertSame(['order|vpg|label' => 600], $this->where());
        $this->assertClean();
    }

    public function testTheRunsDeadlineStopsTheLabels(): void
    {
        // the feed took the labels' time (they keep LABEL_RESERVE_SEC of the run for the invoices and the replan): no label is asked, the line's
        // feed again in an hour (the next run goes on)
        $this->on('p2g_vapebig');
        $deadline = microtime(true) + Parcel2Go::LABEL_RESERVE_SEC + 3.0;
        [$r, $http] = $this->pullLabels([self::rmLine(150000481, 96000481, '2026-11-24T10:00:00Z')], [], [150000481 => [null]], [150000481 => [self::labelText('YD000000481GB')]],
            'p2g_vapebig', $deadline, static function (): void {
                usleep(3_500_000);
            });
        self::assertSame(1, count(array_filter($http->requests, static fn (array $q): bool => $q['path'] === '/api/tracking/150000481')), 'the feed was asked');
        self::assertSame([], self::labelCalls($http));
        self::assertSame([0, 'ok'], [$r['label_gets'], $r['result']]);
        self::assertSame('2026-11-25 13:00:00', substr((string) self::p2gLine(150000481)['track_next_at'], 0, 19));
    }

    public function testEmptyAndInconsistentAnswersAreCountedApartAndPutNothing(): void
    {
        // PGL16 (the re-check, previous #4 and #13): an answer with no label is empty (not read); one saying labels failed, one label for a line of
        // two parcels, a label naming another line: nothing put, counted failed (each number has a CW Royal Mail parcel it would have gone to); a
        // label printing its number once: read, 0 numbers; labels_read counts the PDFs read
        $this->on('p2g_vapebig');
        foreach ([522, 523, 524, 525] as $k) {
            self::order($this->vpg, (string) (1570000 + $k), '2026-11-23T09:00:00Z', [sprintf('YD%09dGB', $k) => '2026-11-24T09:30:00Z'], 'royal_mail');
        }
        $lines = [];
        foreach ([521, 522, 524, 525, 526] as $k) {
            $lines[] = self::rmLine(150000000 + $k, 96000000 + $k, '2026-11-24T10:00:00Z');
        }
        $lines[] = self::rmLine(150000523, 96000523, '2026-11-24T10:00:00Z', 2);
        [$r, $http] = $this->pullLabels($lines, [], [], [
            150000521 => ['texts' => [], 'extra' => ['Base64EncodedLabels' => null]],
            150000522 => ['texts' => [self::labelText('YD000000522GB')], 'extra' => ['SuccessfulLabels' => 1, 'FailedLabels' => 1]],
            150000523 => [self::labelText('YD000000523GB')],
            150000524 => [self::labelText('YD000000524GB') . "  Ref: P2G150000599\n"],
            150000525 => ["  ROYAL MAIL\n  " . P2gFixtures::PERSON . "\n  YD000000525GB\n"],
            150000526 => [self::labelText('YD000000526GB')]]);
        self::assertSame(range(150000521, 150000526), self::labelCalls($http), 'each asked once (paid at the same time: by number)');
        self::assertSame(['label_gets' => 6, 'labels_read' => 3, 'label_found' => 1, 'labels_empty' => 1, 'labels_unavailable' => 0, 'labels_failed' => 3],
            array_intersect_key($r, array_flip(['label_gets', 'labels_read', 'label_found', 'labels_empty', 'labels_unavailable', 'labels_failed'])));
        self::assertSame([[null], [null], [null, null], [null], [null], ['YD000000526GB']], array_map(self::numbers(...), [150000521, 150000522, 150000523, 150000524,
            150000525, 150000526]));
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'p2g.label_tracking'"));
        $this->assertNothingOfTheLabelKept();
    }

    public function testTheJobLineSaysEachCountAsTheKitReadsIt(): void
    {
        // PGL16: EXACTLY this (the go-live kit parses it)
        self::assertSame('p2g_vapebig: ok; 25 listed, 3 new, 4 tracking numbers, 2 invoices stored, 0 refused, 1 placed, 30 calls; labels: 6 read, 2 numbers, 1 empty, '
            . '3 unavailable (404/408), 5 failed', Parcel2Go::jobLine('p2g_vapebig', ['result' => 'ok', 'listed' => 25, 'lines_new' => 3, 'tracking_found' => 4,
            'priced' => 2, 'refused' => 0, 'placed' => 1, 'calls' => 30, 'labels_read' => 6, 'label_found' => 2, 'labels_empty' => 1, 'labels_unavailable' => 3,
            'labels_failed' => 5, 'gap_seen' => 0]));
        self::assertSame('p2g_vapeandgo: ok; 0 listed, 0 new, 0 tracking numbers, 0 invoices stored, 0 refused, 0 placed, 0 calls; labels: 0 read, 0 numbers, 0 empty, '
            . '0 unavailable (404/408), 0 failed; LINES MAY BE MISSING: import the export', Parcel2Go::jobLine('p2g_vapeandgo', ['result' => 'ok', 'gap_seen' => 1]));
        self::assertStringContainsString('Parcel2Go::jobLine(', (string) file_get_contents(dirname(__DIR__, 3) . '/bin/p2g_pull.php'), 'the job says it so');
    }

    public function testTheLabelUndoClearsTheLabelsNumbersThatPlacedNothingOnAnOrder(): void
    {
        // PGL16 (the re-check, new High): a number the tip read from a label and left UNPINNED (its CW parcel a UPS one: other_carrier; or no CW
        // parcel yet) would survive an undo, and the rollback release (no label guard) could pin it. --label-undo (this release's code, before the
        // switch) clears such numbers under the Parcel2Go lock; a number pinned to a Royal Mail CW parcel stays; the feed's numbers are never
        // touched; one audit row a run; a second run clears nothing
        $this->on('p2g_vapebig');
        self::order($this->vpg, '1570491', '2026-11-23T09:00:00Z', ['YD000000491GB' => '2026-11-24T09:30:00Z'], 'ups');
        self::order($this->vpg, '1570492', '2026-11-23T09:00:00Z', ['YD000000492GB' => '2026-11-24T09:30:00Z'], 'royal_mail');
        self::order($this->vpg, '1570493', '2026-11-23T09:00:00Z', ['YD000000493GB' => '2026-11-24T09:30:00Z'], 'ups');
        $lines = [];
        $inv = [];
        foreach ([491, 492, 493, 495, 496] as $k) {
            $lines[] = self::rmLine(150000000 + $k, 96000000 + $k, '2026-11-24T10:00:00Z');
            $inv[96000000 + $k] = P2gFixtures::invoiceText(96000000 + $k, '24/11/2026', [[150000000 + $k, self::RM, 1, $k, 0]]);
        }
        [, $http] = $this->pullLabels($lines, $inv, [150000493 => ['YD000000493GB'], 150000495 => ['YD000000495GB']], [150000491 => [self::labelText('YD000000491GB')],
            150000492 => [self::labelText('YD000000492GB')], 150000496 => [self::labelText('YD000000496GB')]]);
        self::assertSame([150000491, 150000492, 150000496], self::labelCalls($http));
        self::assertSame(['order|vpg|label' => 492 + 493, 'shop|vb|no_parcel' => 495 + 496, 'shop|vb|other_carrier' => 491], $this->where());
        $pins = static fn (): array => self::$db->column('SELECT CONCAT(order_line_id, \':\', COALESCE(tracking_no, \'-\'), \':\', COALESCE(cw_order_ref, \'-\')) FROM p2g_parcel '
            . 'WHERE order_line_id BETWEEN 150000491 AND 150000496 ORDER BY order_line_id');
        self::assertSame(['150000491:YD000000491GB:-', '150000492:YD000000492GB:1570492', '150000493:YD000000493GB:1570493', '150000495:YD000000495GB:-',
            '150000496:YD000000496GB:-'], $pins());
        $rev = static fn (): int => (int) self::$db->value('SELECT rev FROM delivery_est_revision WHERE id = 1');
        $rev0 = $rev();
        $before = $pins();
        // the dry run: what it would do, nothing done
        $dry = self::cli('--label-undo');
        self::assertSame(0, $dry['code'], $dry['err']);
        $out = explode("\n", trim($dry['out']));
        self::assertSame('LABEL UNDO DRY: 2 numbers on 2 lines would be cleared', end($out));
        self::assertStringContainsString('P2G150000491 parcel 1: YD000000491GB', $dry['out']);
        self::assertStringContainsString('P2G150000496 parcel 1: YD000000496GB', $dry['out']);
        // PGL17 (the second re-check, ten findings #2): each pinned label number it keeps is NAMED, with the CW order and parcel it is pinned to,
        // for a person to check (never cleared: its money is on that order); the feed's numbers are not the label's (not named)
        $kept = 'kept p2g_vapebig P2G150000492 parcel 1: YD000000492GB pinned to CW 1570492 / odl:15704920 (vapeandgo)';
        self::assertSame([$kept, 'kept: 1 label numbers pinned to their order (a Royal Mail CW parcel)'], array_slice($out, -3, 2));
        self::assertSame(1, substr_count($dry['out'], 'YD000000492GB'), 'a pinned one is only named as kept');
        self::assertStringNotContainsString('YD000000495GB', $dry['out']);
        self::assertStringNotContainsString('YD000000493GB', $dry['out'], 'the feed\'s number (pinned) is not the label\'s');
        self::assertSame([$before, 0, $rev0], [$pins(), (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'p2g.label_undo'"), $rev()], 'nothing done');
        // busy: another run holds the Parcel2Go lock: nothing done
        $other = TestDb::connect();
        self::assertSame(1, (int) $other->value('SELECT GET_LOCK(?, 0)', [Parcel2Go::LOCK . TestDb::name()]));
        try {
            $this->p2g()->labelUndo(self::sys(), true, null, 1);
            self::fail('busy');
        } catch (CwException $e) {
            self::assertSame('busy', $e->errorCode);
        } finally {
            $other->value('SELECT RELEASE_LOCK(?)', [Parcel2Go::LOCK . TestDb::name()]);
        }
        self::assertSame([$before, 0], [$pins(), (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'p2g.label_undo'")], 'nothing done while busy');
        // done: the two unpinned label numbers cleared; the pinned one, the feed's two (one pinned, one not) as they were
        $done = self::cli('--label-undo', '--apply');
        self::assertSame(0, $done['code'], $done['err']);
        $out = explode("\n", trim($done['out']));
        self::assertSame('LABEL UNDO DONE: 2 numbers cleared on 2 lines', end($out));
        self::assertSame(['150000491:-:-', '150000492:YD000000492GB:1570492', '150000493:YD000000493GB:1570493', '150000495:YD000000495GB:-', '150000496:-:-'], $pins());
        $audit = self::$db->all("SELECT entity_type, entity_id, detail FROM audit_log WHERE action = 'p2g.label_undo'");
        self::assertCount(1, $audit);
        $d = json_decode((string) $audit[0]['detail'], true);
        self::assertSame([2, 2, ['150000491:1:YD000000491GB', '150000496:1:YD000000496GB']], [$d['lines'], $d['numbers'], array_map(static fn (array $p): string =>
            $p['line'] . ':' . $p['parcel'] . ':' . $p['tracking'], $d['parcels'])]);
        self::assertSame(1, $d['kept']);
        $want = ['account_id' => (int) Parcel2Go::account(self::$db, 'p2g_vapebig')['id'], 'account' => 'p2g_vapebig', 'line' => 150000492, 'parcel' => 1,
            'tracking' => 'YD000000492GB', 'channel_id' => $this->vpg, 'channel' => 'vapeandgo', 'order_ref' => '1570492', 'parcel_ref' => 'odl:15704920'];
        ksort($want);
        self::assertSame([$want], array_map(static function (array $p): array {
            ksort($p);
            return $p;
        }, $d['kept_pins']), 'the audit row names each pin it kept (PGL17)');
        self::assertContains($kept, $out, 'the apply names it too');
        self::assertGreaterThan($rev0, $rev(), 'the estimate\'s revision moved on (a parcel\'s number is its input)');
        // again: nothing (one audit row a run)
        self::assertSame(['lines' => 0, 'numbers' => 0, 'kept' => 1], array_intersect_key($this->p2g()->labelUndo(self::sys(), true), array_flip(['lines', 'numbers', 'kept'])));
        self::assertSame(2, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'p2g.label_undo'"));
        // a number the feed puts later on a parcel the undo cleared is the feed's, not the label's: never touched
        self::$db->exec("UPDATE p2g_parcel SET tracking_no = 'YD000000491GB', tracking_source = 'tracking_api' WHERE order_line_id = 150000491");
        self::assertSame(0, $this->p2g()->labelUndo(self::sys(), true)['numbers']);
        self::assertSame('150000491:YD000000491GB:-', $pins()[0]);
        $this->assertClean();
    }

    public function testARunThatFailsAfterItsLabelsStillSaysTheirCounts(): void
    {
        // PGL17 (the second re-check): a line of two parcels whose first label has no usable number and whose second names another Parcel2Go
        // line is FAILED (new Medium: every label checked before the line is classed; it was "read", 0 failed); the same run's replan then
        // fails (made to here): the run throws, recorded failed, and what it counted stays readable (Parcel2Go::failedRun, previous #13) so
        // the job prints its line, "failed", before its error: the morning gate sees the label failure
        $this->on('p2g_vapebig');
        $p2g = $this->p2g();
        self::$db->exec("CREATE TRIGGER p2g_pgl17_fail BEFORE UPDATE ON p2g_run FOR EACH ROW BEGIN IF NOT (NEW.replan_after <=> OLD.replan_after) THEN "
            . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'a made-up failure of the replan'; END IF; END");
        try {
            try {
                $this->pullLabels([self::rmLine(150000531, 96000531, '2026-11-24T10:00:00Z', 2)], [], [], [150000531 => ["  ROYAL MAIL\n  " . P2gFixtures::PERSON . "\n",
                    self::labelText('YD000000532GB') . "  Ref: P2G150000599\n"]], 'p2g_vapebig', null, null, null, $p2g);
                self::fail('the replan failed: the run fails');
            } catch (CwException $e) {
                self::fail('not a CwException: ' . $e->getMessage());
            } catch (\Throwable) {
                self::addToAssertionCount(1);
            }
        } finally {
            self::$db->exec('DROP TRIGGER IF EXISTS p2g_pgl17_fail');
        }
        self::assertSame('failed', (string) self::$db->value("SELECT state FROM p2g_run WHERE kind = 'pull' ORDER BY id DESC LIMIT 1"));
        self::assertSame([null, null], self::numbers(150000531), 'nothing put');
        $f = $p2g->failedRun();
        self::assertNotNull($f);
        self::assertSame(['failed', 1, 2, 0, 0, 0, 1], [$f['result'], $f['label_gets'], $f['labels_read'], $f['label_found'], $f['labels_empty'], $f['labels_unavailable'],
            $f['labels_failed']], 'one GET, both label PDFs read, the line failed');
        $line = Parcel2Go::jobLine('p2g_vapebig', $f);
        self::assertStringStartsWith('p2g_vapebig: failed; 1 listed, 1 new, 0 tracking numbers, 0 invoices stored, 0 refused, 0 placed, ', $line);
        self::assertStringEndsWith('; labels: 2 read, 0 numbers, 0 empty, 0 unavailable (404/408), 1 failed', $line);
        // a run that ends well: nothing failed to say
        $this->clockAt = '2026-11-25 18:05:00';
        [$r] = $this->pullLabels([], [], [], [], 'p2g_vapebig', null, null, null, $p2g);
        self::assertSame('ok', $r['result']);
        self::assertNull($p2g->failedRun());
        // the job prints it before its error line (bin/p2g_pull.php; its pull needs a key and Parcel2Go: read here)
        $bin = (string) file_get_contents(dirname(__DIR__, 3) . '/bin/p2g_pull.php');
        $at = static fn (string $s): int => (int) strpos($bin, $s);
        self::assertGreaterThan(0, $at('$failed = $p2g->failedRun();'));
        self::assertTrue($at('$failed = $p2g->failedRun();') < $at('$say(Parcel2Go::jobLine($account, $failed));') && $at('$say(Parcel2Go::jobLine($account, $failed));')
            < $at('throw $e; // then its error line, as before'), 'its counts, then its error');
    }

    public function testARunWhoseCodeIsNoLongerTheLiveReleaseDoesNothing(): void
    {
        // PGL17 (the second re-check, previous #5): a pull started from the tip while a rollback switched the live link away (the drain saw no
        // pull; the cron had dispatched it, or a person ran it) asks UNDER the Parcel2Go lock, before it reads or writes anything, whether its
        // code is still the live release (bin/p2g_pull.php: LiveRelease::gone of its own folder): not = nothing done, no call to Parcel2Go
        $this->on('p2g_vapebig');
        $runs = static fn (): int => (int) self::$db->value('SELECT COUNT(*) FROM p2g_run');
        $n = $runs();
        $asked = [];
        $live = static function () use (&$asked): ?string {
            $asked[] = (int) self::$db->value('SELECT IS_USED_LOCK(?) = CONNECTION_ID()', [Parcel2Go::LOCK . TestDb::name()]);
            return 'this code is release aaaaaaaaaaaa, the live one bbbbbbbbbbbb';
        };
        $http = new FakeP2gHttp(static fn (string $m, string $p): array => $p === '/api/me/orders/detail' ? [200, ['Orders' => [self::rmLine(150000541, 96000541,
            '2026-11-24T10:00:00Z')]]] : [404, '']);
        $api = new P2gApi(P2gFixtures::key('p2g_vapebig'), $http, static function (int $s): void {
        });
        self::assertSame(['result' => 'not_live', 'why' => 'this code is release aaaaaaaaaaaa, the live one bbbbbbbbbbbb'],
            $this->p2g()->run(self::sys(), 'p2g_vapebig', $api, new FakePdfText(), null, $live));
        self::assertSame([1], $asked, 'asked once, holding the Parcel2Go lock');
        self::assertSame([], $http->requests, 'nothing asked of Parcel2Go (not even a token)');
        self::assertSame([$n, 0], [$runs(), (int) self::$db->value('SELECT COUNT(*) FROM p2g_line WHERE order_line_id = 150000541')], 'nothing written');
        // still the live release: the run as before
        $r = $this->p2g()->run(self::sys(), 'p2g_vapebig', $api, new FakePdfText(), null, static fn (): ?string => null);
        self::assertSame('ok', $r['result']);
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM p2g_line WHERE order_line_id = 150000541'));
        $bin = (string) file_get_contents(dirname(__DIR__, 3) . '/bin/p2g_pull.php');
        self::assertStringContainsString('static fn (): ?string => LiveRelease::gone(dirname(__DIR__))', $bin, 'the job asks about its own folder');
        self::assertStringContainsString('not the live release any more: nothing done', $bin);
    }

    /** @return array{code: int, out: string, err: string} bin/p2g_pull.php on the test schema */
    private static function cli(string ...$args): array
    {
        $root = dirname(__DIR__, 3);
        $p = proc_open([PHP_BINARY, '-d', 'memory_limit=256M', "{$root}/bin/p2g_pull.php", '--db=' . TestDb::name(), '--admin', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes, $root);
        self::assertIsResource($p);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return ['code' => proc_close($p), 'out' => $out, 'err' => $err];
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
