<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use CW\CwException;
use CW\Profit\P2gApi;
use CW\Profit\P2gPdfText;
use CW\Tests\Support\FakeP2gHttp;
use CW\Tests\Support\FakePdfText;
use CW\Tests\Support\P2gFixtures;
use PHPUnit\Framework\TestCase;

/**
 * CW-1234 (docs/decisions.md PGL15): a Royal Mail line's number read from its LABEL when Parcel2Go's tracking feed names none (since 27 Nov
 * 2026), and a DPD line's feed value "<14 digits>*<digits>". Only the exact label call leaves CW; one request a line (404 / 408: not ready,
 * null), its GETs (every try) and its time capped by the caller; the answer's form checked strictly; each label PDF must print exactly ONE Royal
 * Mail number as a WHOLE token (printed twice is once), else nothing of the line; the PDF and its text (the customer's name and address) are
 * never in a result or a refusal. Parcel2Go is never called: its answers are scripted (FakeP2gHttp), the PDFs' text given (FakePdfText).
 */
final class P2gApiLabelTest extends TestCase
{
    private const HASH = 'ab+c/d=12_-XYZ';
    private const PATH = '/api/labels/150000401?referenceType=OrderLineId&detailLevel=Labels&labelMedia=A4&labelFormat=PDF&hash=ab%2Bc%2Fd%3D12_-XYZ';

    private static function api(FakeP2gHttp $http): P2gApi
    {
        return new P2gApi(P2gFixtures::key('p2g_vapebig'), $http, static function (int $s): void {
        });
    }

    /** A label's text as pdftotext -layout gives one: the customer's name and address around the printed number. */
    private static function labelText(string ...$numbers): string
    {
        $out = ['  ROYAL MAIL                                   Tracked 48', '  Postage Paid GB', '', '  ' . P2gFixtures::PERSON, '  ' . P2gFixtures::ADDRESS, ''];
        foreach ($numbers as $n) {
            // as the real ones: the number printed twice (by the barcode and in the address block), a 9-digit number of Parcel2Go's beside it
            $out[] = '  Tracking No:   ' . $n . '                 Ref: P2G150000401   Order 123456789';
            $out[] = '  ' . $n;
        }
        return implode("\n", array_merge($out, ['', '  Return to: Unit 1 Test Park TT2 2TT', "\f"]));
    }

    /** Parcel2Go answering every call so (the token aside). @param array<mixed>|string $answer */
    private static function served(array|string $answer, int $status = 200): FakeP2gHttp
    {
        return new FakeP2gHttp(static fn (string $m, string $p): array => [$status, $answer]);
    }

    /** A label answer of these PDFs. @return array<string, mixed> */
    private static function labels(string ...$pdfs): array
    {
        return ['SuccessfulLabels' => count($pdfs), 'FailedLabels' => 0, 'Base64EncodedLabels' => array_map('base64_encode', $pdfs)];
    }

    public function testOnlyTheExactLabelCallIsAllowed(): void
    {
        P2gApi::allowed('GET', self::PATH);
        P2gApi::allowed('GET', '/api/labels/1?referenceType=OrderLineId&detailLevel=Labels&labelMedia=A4&labelFormat=PDF&hash=' . rawurlencode(str_repeat('+/=', 42) . 'ab'));
        $base = '/api/labels/150000401?referenceType=OrderLineId&detailLevel=Labels&labelMedia=A4&labelFormat=PDF&hash=';
        foreach ([['POST', self::PATH], ['GET', '/api/labels/150000401'], ['GET', '/api/labels/150000401?referenceType=OrderLineId'],
            ['GET', '/api/labels/150000401?referenceType=OrderId&detailLevel=Labels&labelMedia=A4&labelFormat=PDF&hash=abcdefgh12'],
            ['GET', '/api/labels/150000401?referenceType=OrderLineId&detailLevel=All&labelMedia=A4&labelFormat=PDF&hash=abcdefgh12'],
            ['GET', '/api/labels/150000401?referenceType=OrderLineId&detailLevel=Labels&labelMedia=Label4X6&labelFormat=PDF&hash=abcdefgh12'],
            ['GET', '/api/labels/150000401?referenceType=OrderLineId&detailLevel=Labels&labelMedia=A4&labelFormat=PNG&hash=abcdefgh12'],
            ['GET', '/api/labels/150000401?detailLevel=Labels&referenceType=OrderLineId&labelMedia=A4&labelFormat=PDF&hash=abcdefgh12'],
            ['GET', $base . 'abcdefgh12&other=1'], ['GET', $base . 'abc+def=12'], ['GET', $base . 'abc/def%3D12'], ['GET', $base . 'abc%20def12'],
            ['GET', $base . 'abc'], ['GET', $base], ['GET', $base . str_repeat('a', 385)], ['GET', '/api/labels/1234567890123?referenceType=OrderLineId&detailLevel=Labels'
                . '&labelMedia=A4&labelFormat=PDF&hash=abcdefgh12'], ['GET', '/api/labels/P2G150000401?referenceType=OrderLineId&detailLevel=Labels&labelMedia=A4'
                . '&labelFormat=PDF&hash=abcdefgh12'], ['GET', $base . "abcdefgh12\n"]] as [$m, $p]) {
            try {
                P2gApi::allowed($m, $p);
                self::fail("{$m} {$p} is refused");
            } catch (\LogicException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testOneRoyalMailNumberPerLabelInCwsForm(): void
    {
        $pdf = '%PDF-1.4 test label 150000401';
        $http = self::served(self::labels($pdf));
        $text = new FakePdfText([$pdf => self::labelText('YD 0000 0040 1GB')]);
        $api = self::api($http);
        self::assertSame(['YD000000401GB'], $api->labelTracking(150000401, self::HASH, $text));
        self::assertSame(['POST', '/auth/connect/token'], [$http->requests[0]['method'], $http->requests[0]['path']]);
        self::assertSame(['GET', self::PATH, true], [$http->requests[1]['method'], $http->requests[1]['path'], $http->requests[1]['auth']], 'the exact call, the hash URL-encoded');
        self::assertCount(2, $http->requests, 'one call');
        // the same number printed twice (a copy on the page) is one number; a line of two labels gives both
        $two = ['%PDF-1.4 a', '%PDF-1.4 b'];
        $text = new FakePdfText([$two[0] => self::labelText('YD000000401GB', 'YD-0000-0040-1GB'), $two[1] => self::labelText('YD000000402GB')]);
        self::assertSame(['YD000000401GB', 'YD000000402GB'], self::api(self::served(self::labels(...$two)))->labelTracking(150000401, self::HASH, $text));
    }

    public function testNotReadyOrNotOneNumberGivesNothing(): void
    {
        foreach ([404, 408] as $status) {
            $http = self::served(['Message' => 'not ready for ' . P2gFixtures::PERSON], $status);
            self::assertNull(self::api($http)->labelTracking(150000401, self::HASH, new FakePdfText()), "{$status}: not ready yet");
            self::assertCount(2, $http->requests, "{$status}: asked once (the next try is a later run's)");
        }
        $p = ['%PDF-1.4 a', '%PDF-1.4 b'];
        foreach (['no number' => [[$p[0]], [$p[0] => self::labelText()]], 'two numbers' => [[$p[0]], [$p[0] => self::labelText('YD000000401GB', 'YD000000499GB')]],
            'a second label with none' => [$p, [$p[0] => self::labelText('YD000000401GB'), $p[1] => self::labelText()]],
            'a second label with two' => [$p, [$p[0] => self::labelText('YD000000401GB'), $p[1] => self::labelText('YD000000402GB', 'YD000000403GB')]],
            'no labels' => [[], []], 'a DPD shape on a Royal Mail label' => [[$p[0]], [$p[0] => self::labelText('15501234567890')]],
            'only inside a longer reference' => [[$p[0]], [$p[0] => "Ref REFYD000000401GB\nYD000000401GBX2\n9YD000000401GB\n"]],
            'a whole token and a different one inside a reference' => [[$p[0]], [$p[0] => self::labelText('YD000000401GB') . "ZYD000000499GB\nYD000000499GB\n"]]]
            as $why => [$pdfs, $texts]) {
            self::assertSame([], self::api(self::served(self::labels(...$pdfs)))->labelTracking(150000401, self::HASH, new FakePdfText($texts)), $why);
        }
        self::assertSame([], self::api(self::served(['SuccessfulLabels' => 0, 'FailedLabels' => 1, 'Base64EncodedLabels' => null]))->labelTracking(150000401, self::HASH,
            new FakePdfText()), 'Parcel2Go gave no label');
    }

    public function testTheAnswersFormIsCheckedStrictlyAndNeverQuoted(): void
    {
        $pdf = '%PDF-1.4 test label';
        $tooMany = array_fill(0, P2gApi::MAX_LABELS + 1, base64_encode($pdf));
        foreach (['no labels field' => ['SuccessfulLabels' => 1], 'labels not a list' => ['Base64EncodedLabels' => ['a' => base64_encode($pdf)]],
            'labels a string' => ['Base64EncodedLabels' => base64_encode($pdf)], 'not base64' => ['Base64EncodedLabels' => ['%%' . P2gFixtures::PERSON . '%%']],
            'not a PDF' => ['Base64EncodedLabels' => [base64_encode('<html>' . P2gFixtures::PERSON . '</html>')]], 'an empty label' => ['Base64EncodedLabels' => ['']],
            'a number' => ['Base64EncodedLabels' => [12]], 'too many' => ['Base64EncodedLabels' => $tooMany], 'a list' => [P2gFixtures::PERSON]] as $why => $answer) {
            try {
                self::api(self::served($answer))->labelTracking(150000401, self::HASH, new FakePdfText([$pdf => self::labelText('YD000000401GB')]));
                self::fail("{$why}: refused");
            } catch (CwException $e) {
                self::assertSame('p2g_shape', $e->errorCode, $why);
                self::assertStringNotContainsString(P2gFixtures::PERSON, $e->getMessage(), $why);
            }
        }
        try {
            self::api(self::served('not json ' . P2gFixtures::PERSON))->labelTracking(150000401, self::HASH, new FakePdfText());
            self::fail('not JSON: refused');
        } catch (CwException $e) {
            self::assertSame('p2g_shape', $e->errorCode);
        }
        // a refusal names the call, never the hash, the token or Parcel2Go's text
        try {
            self::api(self::served(['Message' => 'Forbidden ' . P2gFixtures::PERSON], 403))->labelTracking(150000401, self::HASH, new FakePdfText());
            self::fail('403');
        } catch (CwException $e) {
            self::assertSame(['p2g_refused', 403], [$e->errorCode, $e->detail['status']]);
            self::assertSame('Parcel2Go refused GET /api/labels/{n} (HTTP 403)', $e->getMessage());
        }
        // a PDF the reader cannot read: its words, never the PDF's
        $failing = new class implements P2gPdfText {
            public function text(string $pdf): string
            {
                throw new CwException('p2g_pdf_text', 'the invoice\'s text could not be read: it could not read the PDF (exit 1)', 422);
            }
        };
        try {
            self::api(self::served(self::labels($pdf)))->labelTracking(150000401, self::HASH, $failing);
            self::fail('unreadable');
        } catch (CwException $e) {
            self::assertSame('p2g_pdf_text', $e->errorCode);
        }
        // a hash CW did not keep: refused before any request
        foreach (['bad hash!', 'short'] as $hash) {
            $http = self::served(self::labels($pdf));
            try {
                self::api($http)->labelTracking(150000401, $hash, new FakePdfText());
                self::fail('refused');
            } catch (\InvalidArgumentException) {
                self::assertSame([], $http->requests, 'nothing sent');
            }
        }
    }

    public function testNoLabelIsReadPastTheRunsDeadline(): void
    {
        // the answer came just after the run's deadline: its PDFs are not read (each read may take up to 10 s), the next run goes on
        $pdf = '%PDF-1.4 late label';
        $http = new FakeP2gHttp(static function (string $m, string $p) use ($pdf): array {
            usleep(400_000);
            return [200, self::labels($pdf, $pdf)];
        });
        $text = new class implements P2gPdfText {
            public int $reads = 0;

            public function text(string $pdf): string
            {
                $this->reads++;
                return 'YD000000401GB';
            }
        };
        $api = new P2gApi(P2gFixtures::key('p2g_vapebig'), $http, static function (int $s): void {
        }, microtime(true) + 0.3);
        try {
            $api->labelTracking(150000401, self::HASH, $text);
            self::fail('past the deadline');
        } catch (CwException $e) {
            self::assertSame('p2g_label_budget', $e->errorCode);
        }
        self::assertSame(0, $text->reads);
    }

    public function testTheLabelsGetsAndTimeAreTheCallersEveryTryCounted(): void
    {
        // the final review: twenty 429s with Retry-After 0 were 80 label GETs; now each try counts against the caller's number, and none is
        // sent, tried again or waited for after the caller's time
        $label = static fn (array $r): bool => str_starts_with($r['path'], '/api/labels/');
        $http = self::served(['Message' => 'slow down'], 429);
        $api = self::api($http);
        try {
            $api->labelTracking(150000401, self::HASH, new FakePdfText(), 2);
            self::fail('two GETs only');
        } catch (CwException $e) {
            self::assertSame('p2g_label_budget', $e->errorCode);
        }
        self::assertSame([2, 2], [count(array_filter($http->requests, $label)), $api->labelCalls()]);
        try {
            $api->labelTracking(150000401, self::HASH, new FakePdfText());
            self::fail('429 four times');
        } catch (CwException $e) {
            self::assertSame('p2g_unreachable', $e->errorCode);
        }
        self::assertSame([6, 6], [count(array_filter($http->requests, $label)), $api->labelCalls()], 'at most TRIES a call');
        foreach ([[0, null], [4, microtime(true) - 1.0]] as [$gets, $until]) {
            $http = self::served(self::labels('%PDF-1.4 x'));
            try {
                self::api($http)->labelTracking(150000401, self::HASH, new FakePdfText(), $gets, $until);
                self::fail('nothing left');
            } catch (CwException $e) {
                self::assertSame('p2g_label_budget', $e->errorCode);
            }
            self::assertSame([], array_values(array_filter($http->requests, $label)), 'no GET sent');
        }
        // a wait that would end after the caller's time is not waited for
        $slept = [];
        $http = new FakeP2gHttp(static fn (string $m, string $p): array => [503, 'down']);
        $api = new P2gApi(P2gFixtures::key('p2g_vapebig'), $http, static function (int $s) use (&$slept): void {
            $slept[] = $s;
        });
        try {
            $api->labelTracking(150000401, self::HASH, new FakePdfText(), 4, microtime(true) + 1.5);
            self::fail('no time to wait');
        } catch (CwException $e) {
            self::assertSame('p2g_label_budget', $e->errorCode);
        }
        self::assertSame([[], 1], [$slept, $api->labelCalls()]);
    }

    public function testOnlyWholeRoyalMailTokens(): void
    {
        $t = static fn (string ...$lines): array => P2gApi::labelNumbers(implode("\n", $lines));
        self::assertSame(['YD000000401GB'], $t('Tracking No: YD 0000 0040 1GB   Ref P2G150000401', 'YD000000401GB', P2gFixtures::ADDRESS));
        self::assertSame(['YD000000401GB'], $t('(YD-0000-0040-1GB)', 'No.YD000000401GB.'), 'punctuation is not a letter or digit');
        self::assertSame([], $t('REFYD000000401GB', 'YD000000401GBX', '1YD000000401GB', 'YD0000000401GB', 'YD00000401GB'), 'never a piece of a longer run');
        self::assertSame([], $t('YD 0000 0040', '1GB'), 'never joined across lines');
        self::assertSame([], $t('YD  0000 0040 1GB', 'yd000000401gb'), 'two spaces split it; small letters are not printed numbers');
        self::assertSame(['YD000000401GB', 'YD000000402GB'], $t('YD000000401GB', 'YD000000402GB'), 'two numbers: both said (labelTracking then gives none)');
        self::assertSame([], $t('15501234567890', 'Parcel No. 1550 1234 5678 90'), 'a DPD label prints no Royal Mail number');
    }

    public function testTheDpdFeedsStarFormIsItsParcelNumber(): void
    {
        self::assertSame('15501234567890', P2gApi::trackingNo('15501234567890*12345', true));
        self::assertSame('15501234567890', P2gApi::trackingNo(' 1550 1234 5678 90*12345 ', true));
        self::assertNull(P2gApi::trackingNo('15501234567890*12345'), 'a line not known as DPD\'s (Evri, UPS, the export): refused as before');
        foreach (['1550123456789*12345', '155012345678901*12345', '15501234567890*', '15501234567890*1234A', 'AB*12', '15501234567890**12', '*15501234567890'] as $bad) {
            self::assertNull(P2gApi::trackingNo($bad, true), $bad);
        }
        self::assertSame('YD000000401GB', P2gApi::trackingNo('yd 0000 0040 1gb'), 'the other shapes as they were');
        $http = new FakeP2gHttp(static fn (string $m, string $p): array => [200, ['Results' => [['ParcelNumber' => '15501234567890*12345'], ['ParcelNumber' => null]]]]);
        self::assertSame(['15501234567890'], self::api($http)->tracking(150000401, true));
        self::assertSame([], self::api($http)->tracking(150000401), 'not a DPD line: nothing');
    }
}
