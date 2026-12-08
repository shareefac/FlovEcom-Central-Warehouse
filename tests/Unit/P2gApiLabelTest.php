<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use CW\CwException;
use CW\Profit\P2gApi;
use CW\Profit\P2gHttp;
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
 * PGL16 (the focused re-check of 8 Dec 2026): a label's number counts only when it is the ONE Royal Mail number of its text and printed at least
 * TWICE (the real labels: the barcode's caption and the tracking field); a label naming another Parcel2Go line, an answer reporting failed labels,
 * or one whose labels are not one for each of the line's parcels gives nothing and is refused (p2g_label_mismatch: counted failed); an answer
 * with no label is "empty", never "read"; the labels' time reaches the HTTP timeout, a 401's token renewal and the PDF reader.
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
        self::assertSame(['state' => 'read', 'numbers' => ['YD000000401GB']], $api->labelTracking(150000401, self::HASH, $text, 1));
        self::assertSame(1, $api->labelPdfs(), 'one PDF read');
        self::assertSame(['POST', '/auth/connect/token'], [$http->requests[0]['method'], $http->requests[0]['path']]);
        self::assertSame(['GET', self::PATH, true], [$http->requests[1]['method'], $http->requests[1]['path'], $http->requests[1]['auth']], 'the exact call, the hash URL-encoded');
        self::assertCount(2, $http->requests, 'one call');
        // the same number printed twice (a copy on the page) is one number; a line of two labels gives both
        $two = ['%PDF-1.4 a', '%PDF-1.4 b'];
        $text = new FakePdfText([$two[0] => self::labelText('YD000000401GB', 'YD-0000-0040-1GB'), $two[1] => self::labelText('YD000000402GB')]);
        $api = self::api(self::served(self::labels(...$two)));
        self::assertSame(['state' => 'read', 'numbers' => ['YD000000401GB', 'YD000000402GB']], $api->labelTracking(150000401, self::HASH, $text, 2));
        self::assertSame(2, $api->labelPdfs());
    }

    public function testNotReadyOrNotOneNumberGivesNothing(): void
    {
        foreach ([404, 408] as $status) {
            $http = self::served(['Message' => 'not ready for ' . P2gFixtures::PERSON], $status);
            self::assertSame(['state' => 'later', 'numbers' => []], self::api($http)->labelTracking(150000401, self::HASH, new FakePdfText(), 1), "{$status}: not ready yet");
            self::assertCount(2, $http->requests, "{$status}: asked once (the next try is a later run's)");
        }
        $p = ['%PDF-1.4 a', '%PDF-1.4 b'];
        foreach (['no number' => [[$p[0]], [$p[0] => self::labelText()]], 'two numbers' => [[$p[0]], [$p[0] => self::labelText('YD000000401GB', 'YD000000499GB')]],
            'a second label with none' => [$p, [$p[0] => self::labelText('YD000000401GB'), $p[1] => self::labelText()]],
            'a second label with two' => [$p, [$p[0] => self::labelText('YD000000401GB'), $p[1] => self::labelText('YD000000402GB', 'YD000000403GB')]],
            'a DPD shape on a Royal Mail label' => [[$p[0]], [$p[0] => self::labelText('15501234567890')]],
            'only inside a longer reference' => [[$p[0]], [$p[0] => "Ref REFYD000000401GB\nYD000000401GBX2\n9YD000000401GB\n"]],
            'a whole token and a different one inside a reference' => [[$p[0]], [$p[0] => self::labelText('YD000000401GB') . "ZYD000000499GB\nYD000000499GB\n"]]]
            as $why => [$pdfs, $texts]) {
            self::assertSame(['state' => 'read', 'numbers' => []], self::api(self::served(self::labels(...$pdfs)))->labelTracking(150000401, self::HASH,
                new FakePdfText($texts), count($pdfs)), $why);
        }
    }

    public function testTheAnswersFormIsCheckedStrictlyAndNeverQuoted(): void
    {
        $pdf = '%PDF-1.4 test label';
        $tooMany = array_fill(0, P2gApi::MAX_LABELS + 1, base64_encode($pdf));
        foreach (['no labels field' => ['SuccessfulLabels' => 1], 'labels not a list' => ['Base64EncodedLabels' => ['a' => base64_encode($pdf)]],
            'labels a string' => ['Base64EncodedLabels' => base64_encode($pdf)], 'not base64' => ['Base64EncodedLabels' => ['%%' . P2gFixtures::PERSON . '%%']],
            'not a PDF' => ['Base64EncodedLabels' => [base64_encode('<html>' . P2gFixtures::PERSON . '</html>')]], 'an empty label' => ['Base64EncodedLabels' => ['']],
            'a number' => ['Base64EncodedLabels' => [12]], 'too many' => ['Base64EncodedLabels' => $tooMany], 'a list' => [P2gFixtures::PERSON],
            'failed labels not a number' => ['FailedLabels' => '1', 'Base64EncodedLabels' => [base64_encode($pdf)]],
            'a count below 0' => ['SuccessfulLabels' => -1, 'Base64EncodedLabels' => [base64_encode($pdf)]]] as $why => $answer) {
            try {
                self::api(self::served($answer))->labelTracking(150000401, self::HASH, new FakePdfText([$pdf => self::labelText('YD000000401GB')]), 1);
                self::fail("{$why}: refused");
            } catch (CwException $e) {
                self::assertSame('p2g_shape', $e->errorCode, $why);
                self::assertStringNotContainsString(P2gFixtures::PERSON, $e->getMessage(), $why);
            }
        }
        try {
            self::api(self::served('not json ' . P2gFixtures::PERSON))->labelTracking(150000401, self::HASH, new FakePdfText(), 1);
            self::fail('not JSON: refused');
        } catch (CwException $e) {
            self::assertSame('p2g_shape', $e->errorCode);
        }
        // a refusal names the call, never the hash, the token or Parcel2Go's text
        try {
            self::api(self::served(['Message' => 'Forbidden ' . P2gFixtures::PERSON], 403))->labelTracking(150000401, self::HASH, new FakePdfText(), 1);
            self::fail('403');
        } catch (CwException $e) {
            self::assertSame(['p2g_refused', 403], [$e->errorCode, $e->detail['status']]);
            self::assertSame('Parcel2Go refused GET /api/labels/{n} (HTTP 403)', $e->getMessage());
        }
        // a PDF the reader cannot read: its words, never the PDF's
        $failing = new class implements P2gPdfText {
            public function text(string $pdf, ?float $maxSec = null): string
            {
                throw new CwException('p2g_pdf_text', 'the invoice\'s text could not be read: it could not read the PDF (exit 1)', 422);
            }
        };
        try {
            self::api(self::served(self::labels($pdf)))->labelTracking(150000401, self::HASH, $failing, 1);
            self::fail('unreadable');
        } catch (CwException $e) {
            self::assertSame('p2g_pdf_text', $e->errorCode);
        }
        // a hash CW did not keep: refused before any request
        foreach (['bad hash!', 'short'] as $hash) {
            $http = self::served(self::labels($pdf));
            try {
                self::api($http)->labelTracking(150000401, $hash, new FakePdfText(), 1);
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

            public function text(string $pdf, ?float $maxSec = null): string
            {
                $this->reads++;
                return 'YD000000401GB';
            }
        };
        $api = new P2gApi(P2gFixtures::key('p2g_vapebig'), $http, static function (int $s): void {
        }, microtime(true) + 0.3);
        try {
            $api->labelTracking(150000401, self::HASH, $text, 2);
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
            $api->labelTracking(150000401, self::HASH, new FakePdfText(), 1, 2);
            self::fail('two GETs only');
        } catch (CwException $e) {
            self::assertSame('p2g_label_budget', $e->errorCode);
        }
        self::assertSame([2, 2], [count(array_filter($http->requests, $label)), $api->labelCalls()]);
        try {
            $api->labelTracking(150000401, self::HASH, new FakePdfText(), 1);
            self::fail('429 four times');
        } catch (CwException $e) {
            self::assertSame('p2g_unreachable', $e->errorCode);
        }
        self::assertSame([6, 6], [count(array_filter($http->requests, $label)), $api->labelCalls()], 'at most TRIES a call');
        foreach ([[0, null], [4, microtime(true) - 1.0]] as [$gets, $until]) {
            $http = self::served(self::labels('%PDF-1.4 x'));
            try {
                self::api($http)->labelTracking(150000401, self::HASH, new FakePdfText(), 1, $gets, $until);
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
            $api->labelTracking(150000401, self::HASH, new FakePdfText(), 1, 4, microtime(true) + 1.5);
            self::fail('no time to wait');
        } catch (CwException $e) {
            self::assertSame('p2g_label_budget', $e->errorCode);
        }
        self::assertSame([[], 1], [$slept, $api->labelCalls()]);
    }

    public function testANumberPrintedOnceIsNotTheLabels(): void
    {
        // PGL16 (the re-check, previous #3): with an image-only barcode, another parcel's whole number printed ONCE (the customer's reference)
        // must not win: a label's number is the ONE Royal Mail number of its text, printed at least twice (the real labels: barcode caption and
        // tracking field); else the line gives no number (read, 0 numbers)
        $pdf = '%PDF-1.4 a';
        $own = self::labelText('YD000000401GB');
        foreach (['another parcel\'s number printed once' => ["  ROYAL MAIL   Tracked 48\n  " . P2gFixtures::PERSON . "\n  Your ref: YD000000499GB\n", []],
            'its own twice, another once' => [$own . "  Your ref: YD000000499GB\n", []],
            'its own printed once' => ["  ROYAL MAIL\n  Tracking No: YD000000401GB\n  " . P2gFixtures::ADDRESS . "\n", []],
            'its own twice' => [$own, ['YD000000401GB']], 'its own once in each form' => ["YD 0000 0040 1GB\nTracking: YD000000401GB\n", ['YD000000401GB']]]
            as $why => [$text, $want]) {
            $api = self::api(self::served(self::labels($pdf)));
            self::assertSame(['state' => 'read', 'numbers' => $want], $api->labelTracking(150000401, self::HASH, new FakePdfText([$pdf => $text]), 1), $why);
            self::assertSame(1, $api->labelPdfs(), "{$why}: its PDF was read");
        }
        self::assertSame(['YD000000401GB' => 2, 'YD000000499GB' => 1], P2gApi::labelTokens($own . "  Your ref: YD-0000-0049-9GB\n"), 'each whole number and how often');
        self::assertSame(['YD000000401GB', 'YD000000499GB'], P2gApi::labelNumbers($own . "  Your ref: YD000000499GB\n"));
    }

    public function testAnotherLinesLabelOrAnAnswerThatDoesNotAddUpIsRefused(): void
    {
        // PGL16 (the re-check, previous #4): a one-parcel answer for line A naming another Parcel2Go line ("P2G" + its number); an answer saying
        // labels failed; a count of labels that is not the labels it holds or not one for each of the line's parcels; two labels with one number:
        // nothing of the line, refused in CW's words (p2g_label_mismatch, counted failed), never the label's text
        $p = ['%PDF-1.4 a', '%PDF-1.4 b'];
        $own = self::labelText('YD000000401GB');
        $other = str_replace('P2G150000401', 'P2G150000402', $own);
        foreach (['another line\'s reference' => [self::labels($p[0]), [$p[0] => $other], 1],
            'another line\'s reference, spaced, beside its own' => [self::labels($p[0]), [$p[0] => $own . "  Ref p2g 150000402\n"], 1],
            'another line\'s reference on its second label' => [self::labels(...$p), [$p[0] => $own, $p[1] => str_replace('401', '402', $other)], 2],
            'failed labels' => [['SuccessfulLabels' => 1, 'FailedLabels' => 1, 'Base64EncodedLabels' => [base64_encode($p[0])]], [$p[0] => $own], 1],
            'failed labels and none given' => [['SuccessfulLabels' => 0, 'FailedLabels' => 1, 'Base64EncodedLabels' => null], [], 1],
            'a count that is not the labels it holds' => [['SuccessfulLabels' => 2, 'FailedLabels' => 0, 'Base64EncodedLabels' => [base64_encode($p[0])]], [$p[0] => $own], 1],
            'a count of labels and none given' => [['SuccessfulLabels' => 1, 'FailedLabels' => 0, 'Base64EncodedLabels' => []], [], 1],
            'one label for two parcels' => [self::labels($p[0]), [$p[0] => $own], 2],
            'two labels for one parcel' => [self::labels(...$p), [$p[0] => $own, $p[1] => self::labelText('YD000000402GB')], 1],
            'two labels with one number' => [self::labels(...$p), [$p[0] => $own, $p[1] => $own], 2]] as $why => [$answer, $texts, $parcels]) {
            try {
                self::api(self::served($answer))->labelTracking(150000401, self::HASH, new FakePdfText($texts), $parcels);
                self::fail("{$why}: refused");
            } catch (CwException $e) {
                self::assertSame('p2g_label_mismatch', $e->errorCode, $why);
                self::assertStringNotContainsString('150000402', $e->getMessage(), $why);
                self::assertStringNotContainsString(P2gFixtures::PERSON, $e->getMessage(), $why);
            }
        }
        // its own reference (also as printed with a hyphen and a leading 0): read
        self::assertSame(['state' => 'read', 'numbers' => ['YD000000401GB']], self::api(self::served(self::labels($p[0])))->labelTracking(150000401, self::HASH,
            new FakePdfText([$p[0] => $own . "  P2G-0150000401\n"]), 1));
        self::assertSame(['150000401', '150000402', '99150000401'], P2gApi::labelRefs("Ref: P2G150000401\nref p2g 150000402 and P2G-150000402\nXP2G99150000401\nP2G 2026 P2G1234\n"),
            'every Parcel2Go reference (6 digits or more), each once');
    }

    public function testEveryLabelIsCheckedBeforeTheLineIsClassed(): void
    {
        // PGL17 (the second re-check, new Medium): a first label with no usable number ended the read at once ("read", 0 numbers), so a later
        // label naming another Parcel2Go line, or two later labels printing one number, were never looked at (a read, no failure). Every label
        // PDF is now read and checked (its references, its number) before the line is classed: any of them naming another line, or printing a
        // number another label of the line prints, refuses the whole line (p2g_label_mismatch, counted failed); only then does a label with no
        // usable number make the line "read" with 0 numbers
        $p = ['%PDF-1.4 a', '%PDF-1.4 b', '%PDF-1.4 c'];
        $other = str_replace('P2G150000401', 'P2G150000402', self::labelText('YD000000402GB'));
        foreach (['no number on the first, another line on the second' => [[$p[0], $p[1]], [$p[0] => self::labelText(), $p[1] => $other]],
            'a number printed once on the first, another line on the second' => [[$p[0], $p[1]], [$p[0] => "  ROYAL MAIL\n  Tracking No: YD000000401GB\n", $p[1] => $other]],
            'two numbers on the first, another line on the second' => [[$p[0], $p[1]], [$p[0] => self::labelText('YD000000401GB', 'YD000000499GB'), $p[1] => $other]],
            'no number on the first, one number on the two others' => [$p, [$p[0] => self::labelText(), $p[1] => self::labelText('YD000000402GB'),
                $p[2] => self::labelText('YD000000402GB')]]] as $why => [$pdfs, $texts]) {
            $api = self::api(self::served(self::labels(...$pdfs)));
            try {
                $api->labelTracking(150000401, self::HASH, new FakePdfText($texts), count($pdfs));
                self::fail("{$why}: refused");
            } catch (CwException $e) {
                self::assertSame('p2g_label_mismatch', $e->errorCode, $why);
                self::assertStringNotContainsString('150000402', $e->getMessage(), $why);
                self::assertStringNotContainsString(P2gFixtures::PERSON, $e->getMessage(), $why);
            }
            self::assertSame(count($pdfs), $api->labelPdfs(), "{$why}: every label PDF was read");
        }
        // no usable number on the first, the second fine: read, 0 numbers (never a part of the line), the second read and checked too
        $api = self::api(self::served(self::labels($p[0], $p[1])));
        self::assertSame(['state' => 'read', 'numbers' => []], $api->labelTracking(150000401, self::HASH, new FakePdfText([$p[0] => self::labelText(),
            $p[1] => self::labelText('YD000000402GB')]), 2));
        self::assertSame(2, $api->labelPdfs());
    }

    public function testAnAnswerWithNoLabelIsEmptyNotRead(): void
    {
        // PGL16 (the re-check, previous #13): HTTP 200 with Base64EncodedLabels null or [] is not a label read
        foreach (['null' => ['SuccessfulLabels' => 0, 'FailedLabels' => 0, 'Base64EncodedLabels' => null],
            'none' => ['SuccessfulLabels' => 0, 'FailedLabels' => 0, 'Base64EncodedLabels' => []], 'no counts' => ['Base64EncodedLabels' => null]] as $why => $answer) {
            $api = self::api(self::served($answer));
            self::assertSame(['state' => 'empty', 'numbers' => []], $api->labelTracking(150000401, self::HASH, new FakePdfText(), 1), $why);
            self::assertSame(0, $api->labelPdfs(), "{$why}: no PDF read");
        }
    }

    public function testTheLabelsTimeReachesTheHttpTheTokenAndThePdfReader(): void
    {
        // PGL16 (the re-check, previous #11): a label GET started with 1.6 s left waits 2 s at most (not TIMEOUT_SEC); the token it needs too; the
        // PDF reader is given what is left
        $pdf = '%PDF-1.4 a';
        $http = self::served(self::labels($pdf));
        $text = new FakePdfText([$pdf => self::labelText('YD000000401GB')]);
        self::assertSame(['YD000000401GB'], self::api($http)->labelTracking(150000401, self::HASH, $text, 1, 4, microtime(true) + 1.6)['numbers']);
        self::assertSame([['POST', 2], ['GET', 2]], array_map(static fn (array $q): array => [$q['method'], $q['timeout']], $http->requests));
        self::assertCount(1, $text->given);
        self::assertTrue($text->given[0] !== null && $text->given[0] > 0.5 && $text->given[0] <= 1.6, 'the reader is given what is left of the labels\' time');
        // no time given: the full timeout, the reader its own
        $http = self::served(self::labels($pdf));
        $text = new FakePdfText([$pdf => self::labelText('YD000000401GB')]);
        self::api($http)->labelTracking(150000401, self::HASH, $text, 1);
        self::assertSame([P2gApi::TIMEOUT_SEC, P2gApi::TIMEOUT_SEC], array_column($http->requests, 'timeout'));
        self::assertSame([null], $text->given);
        // a 401: the new token is asked within the label's time, and its 503 is not waited for past it (was: 4 token tries outside it, 60 s each)
        $http = new class implements P2gHttp {
            /** @var list<array{0: string, 1: int}> */
            public array $requests = [];

            public function request(string $method, string $url, array $headers, ?string $body, int $timeoutSec, int $maxBytes): array
            {
                $this->requests[] = [$method, $timeoutSec];
                if ($method === 'POST') {
                    return count($this->requests) === 1 ? ['status' => 200, 'body' => (string) json_encode(['access_token' => 'test.token.abcdefghij', 'token_type' => 'Bearer']),
                        'headers' => []] : ['status' => 503, 'body' => 'down', 'headers' => []];
                }
                return ['status' => 401, 'body' => '', 'headers' => []];
            }
        };
        $slept = [];
        $api = new P2gApi(P2gFixtures::key('p2g_vapebig'), $http, static function (int $s) use (&$slept): void {
            $slept[] = $s;
        });
        try {
            $api->labelTracking(150000401, self::HASH, new FakePdfText(), 1, 4, microtime(true) + 1.5);
            self::fail('the renewal has no time left to wait');
        } catch (CwException $e) {
            self::assertSame('p2g_label_budget', $e->errorCode);
        }
        self::assertSame([['POST', 2], ['GET', 2], ['POST', 2]], $http->requests, 'one renewal, within the label\'s time');
        self::assertSame([], $slept);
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
