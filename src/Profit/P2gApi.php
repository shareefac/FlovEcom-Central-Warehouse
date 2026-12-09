<?php

declare(strict_types=1);

namespace CW\Profit;

use CW\Clock;
use CW\CwException;

/**
 * Parcel2Go's API, read only (docs/decisions.md PGL6; its public reference https://www.parcel2go.com/api/swagger/docs/v1, read 26 Nov 2026).
 * Exactly these calls ever leave CW with an account's key (CALLS; anything else is refused before a request is made, a test proves it):
 *   POST {base}/auth/connect/token            client credentials, scope `public-api` (a token that cannot pay; never `payment` here: D4)
 *   GET  {base}/api/me/orders/detail          the account's 25 most recent order lines (no price, no tracking number)
 *   GET  {base}/api/tracking/{P2G number}     the courier's tracking number (ParcelNumber), once the courier scanned it
 *   GET  {base}/api/invoices/{n}              ?referenceType=OrderId (n: the basket, TransactionId) or OrderLineId (n: a P2G number)[&hash=]:
 *                                             the basket's invoice, a PDF (one per checkout: every label's price, TX-<transaction id>)
 *   GET  {base}/api/labels/{P2G number}       ?referenceType=OrderLineId&detailLevel=Labels&labelMedia=A4&labelFormat=PDF&hash=<the line's Hash>
 *                                             (exactly so): a Royal Mail line's label PDFs, read ONLY for the Royal Mail number printed on them
 *                                             when the tracking feed names none (CW-1234, PGL15: since 27 Nov 2026); the PDFs and their text
 *                                             (the customer's name and address) are never kept, logged or shown; at most the GETs and the time
 *                                             the caller gives (labelTracking: 429 tries count; PGL16: the time bounds the HTTP timeout, a
 *                                             401's token renewal and the PDF reader too)
 * Each answer is reduced at once to the fields CW keeps (keep*()): no name, address, postcode, e-mail, phone, contents or text reaches the
 * caller. A request that fails (no answer, 429, 5xx) is tried TRIES times (2, 4, 8 s apart, Retry-After honoured up to 30 s, never past the
 * deadline); a 401 asks for a new token once. A refusal says the call and the HTTP status, never Parcel2Go's text, the key or the token.
 * WAITS FOR THE PROBE (B0, P2G_STATE 1.6): the shapes below are the public reference's; what the live answers really hold (the hash, the
 * dates' zone, whether invoices need the payment scope) is checked by the lead's probe before the accounts are switched on.
 */
final class P2gApi
{
    public const SCOPE = 'public-api';
    public const TOKEN_PATH = '/auth/connect/token';
    /** method => path patterns (the only calls CW makes). */
    public const CALLS = [
        'POST' => ['#^/auth/connect/token$#D'],
        'GET' => ['#^/api/me/orders/detail$#D', '#^/api/tracking/[0-9]{1,12}$#D', '#^/api/invoices/[0-9]{1,12}\?referenceType=(OrderId|OrderLineId)(&hash=[A-Za-z0-9%._~-]{8,400})?$#D',
            // the label (PGL15): its parameters exactly these, in this order; the hash as rawurlencode() writes a kept Hash (keepLine: A-Z a-z 0-9 + / = _ -)
            '#^/api/labels/[0-9]{1,12}\?referenceType=OrderLineId&detailLevel=Labels&labelMedia=A4&labelFormat=PDF&hash=(?:[A-Za-z0-9_-]|%2B|%2F|%3D){8,384}$#D'],
    ];
    /** Parcel2Go's Source words (OrderDetailResponse.Source); any other is kept as "other". */
    public const SOURCES = ['OrderProcess', 'BulkUpload', 'Api', 'Reorder', 'Return', 'SoapApi', 'AutoTopup', 'RetailerReturn', 'AutoSend', 'Kiosk', 'QuickSend'];
    public const TRIES = 4;
    public const TIMEOUT_SEC = 60;
    public const MAX_JSON_BYTES = 2_000_000;
    public const MAX_PDF_BYTES = 2_000_000;
    /** The most order lines a recent list may hold (the reference: 25). */
    public const MAX_LINES = 200;
    /** A line's label answer (PGL15): at most this many label PDFs (a line has at most 50 parcels) in at most this many bytes. */
    public const MAX_LABELS = 50;
    public const MAX_LABEL_JSON_BYTES = 8_000_000;
    /** Label answers that mean "not ready yet, ask later" (Parcel2Go's docs: straight after payment the label is sometimes not ready). */
    public const LABEL_LATER = [404, 408];
    /**
     * A Royal Mail number as a WHOLE token of a label's text (PGL15, the final review): two capital letters, 9 digits, GB, single spaces or
     * hyphens between its parts at most as printed, never touching another letter or digit (never a piece of a longer reference).
     */
    public const LABEL_RM_TOKEN = '/(?<![A-Za-z0-9])[A-Z]{2}(?:[ -]?[0-9]){9}[ -]?GB(?![A-Za-z0-9])/';
    /** A label's number is printed at least this many times (PGL16; the lead's probe of 7 real labels, 8 Dec: the barcode's caption and the tracking field). */
    public const LABEL_RM_PRINTED = 2;
    /**
     * A Parcel2Go line's reference as a label may print it (PGL16): "P2G", a space or hyphen at most, then 6 or more digits (any case, even inside a
     * longer run: a reference that is not the line's own is never let through).
     */
    public const LABEL_P2G_REF = '/P2G[ -]?([0-9]{6,})/i';
    /** labelTracking's answers: not ready yet (404 / 408), an answer with no label, the labels read. */
    public const LABEL_LATER_STATE = 'later';
    public const LABEL_EMPTY_STATE = 'empty';
    public const LABEL_READ_STATE = 'read';
    /** A line's hash as CW keeps it (p2g_line.doc_hash; labelTracking asks with nothing else). */
    public const KEPT_HASH = '/^[A-Za-z0-9+\/=_-]{8,128}$/D';
    /** The path of a line's label link in Parcel2Go's list (PGL18: www.parcel2go.com/label/orderline?media=..&orderlineid=..&hash=..). */
    public const LABEL_LINK_PATH = '/label/orderline';

    private ?string $token = null;
    private int $calls = 0;
    /** Label GETs sent so far (each try counts), and this label call's own limits (labelTracking: set for its one request, then cleared). */
    private int $labelCalls = 0;
    private ?int $labelGetsLeft = null;
    private ?float $labelUntil = null;
    /** labelTracking's request is under way (its GETs and the token it may need keep to its time: PGL16). */
    private bool $inLabel = false;
    /** Label PDFs read so far (their text taken: PGL16's "read"). */
    private int $labelPdfs = 0;
    /** @var \Closure(int): void */
    private readonly \Closure $sleep;

    /**
     * @param (\Closure(int): void)|null $sleep waits this many seconds (tests: no wait)
     * @param float|null $deadline microtime(true) after which no request is started (the job's own deadline)
     */
    public function __construct(private readonly P2gKey $key, private readonly P2gHttp $http, ?\Closure $sleep = null, private readonly ?float $deadline = null)
    {
        $this->sleep = $sleep ?? static function (int $s): void {
            sleep($s);
        };
    }

    public function account(): string
    {
        return $this->key->account;
    }

    /** Requests sent so far. */
    public function calls(): int
    {
        return $this->calls;
    }

    /** Label GETs sent so far (PGL15: every try counts, a 429 tried again too). */
    public function labelCalls(): int
    {
        return $this->labelCalls;
    }

    /** Label PDFs read so far (PGL16: an answer with no label, or a PDF the reader could not read, is not one). */
    public function labelPdfs(): int
    {
        return $this->labelPdfs;
    }

    /** A new token asked for with this key (a pasted key is set only once this works: P2gKeyDrop::take). */
    public function proveToken(): void
    {
        $this->token = null;
        $this->token();
    }

    /**
     * The account's most recent order lines, as CW keeps them.
     *
     * @return list<array{order_line_id: int, transaction_id: ?int, paid_at: ?string, service_slug: ?string, courier_slug: ?string, p2g_source: ?string,
     *   kind: string, country_iso3: ?string, parcels: int, doc_hash: ?string}> paid_at: UTC 'Y-m-d H:i:s.u' or null (not paid)
     */
    public function recent(): array
    {
        $j = $this->json('GET', '/api/me/orders/detail');
        if (!is_array($j) || !array_key_exists('Orders', $j) || !is_array($j['Orders']) || !array_is_list($j['Orders'])) {
            throw new CwException('p2g_shape', 'Parcel2Go\'s list of recent orders is not in the form CW knows: nothing was read', 502);
        }
        if (count($j['Orders']) > self::MAX_LINES) {
            throw new CwException('p2g_shape', 'Parcel2Go\'s list of recent orders is longer than CW expects: nothing was read', 502);
        }
        $out = [];
        foreach ($j['Orders'] as $i => $o) {
            $out[] = self::keepLine(is_array($o) ? $o : [], $i + 1);
        }
        return $out;
    }

    /**
     * The courier tracking numbers Parcel2Go's tracking of a line names (its events' ParcelNumber), in CW's form; [] when the line cannot be
     * tracked yet (404: not scanned yet, or too old). $dpd: the line is a DPD one (its feed's "<14 digits>*<digits>" read: trackingNo()).
     *
     * @return list<string>
     */
    public function tracking(int $orderLineId, bool $dpd = false): array
    {
        $r = $this->send('GET', '/api/tracking/' . self::id($orderLineId), null, self::MAX_JSON_BYTES, [404]);
        if ($r['status'] === 404) {
            return [];
        }
        $j = self::decode($r['body'], 'its tracking');
        if (!is_array($j) || (array_key_exists('Results', $j) && $j['Results'] !== null && !is_array($j['Results']))) {
            throw new CwException('p2g_shape', 'Parcel2Go\'s tracking of a line is not in the form CW knows', 502);
        }
        $out = [];
        foreach (is_array($j['Results'] ?? null) ? $j['Results'] : [] as $ev) {
            $n = is_array($ev) && is_string($ev['ParcelNumber'] ?? null) ? self::trackingNo($ev['ParcelNumber'], $dpd) : null;
            if ($n !== null) {
                $out[$n] = true;
            }
        }
        // strings (a DPD number is all digits: as an array key PHP made it an int; the lessons checklist 44)
        $out = array_map('strval', array_keys($out));
        sort($out, SORT_STRING);
        return $out;
    }

    /** An invoice, a PDF's bytes (checked to start as a PDF does): of a basket ($type OrderId, $ref its TransactionId) or of a label's basket (OrderLineId). */
    public function invoice(int $ref, string $type, ?string $hash): string
    {
        if (!in_array($type, ['OrderId', 'OrderLineId'], true)) {
            throw new \InvalidArgumentException('an invoice is asked for by OrderId or OrderLineId');
        }
        $path = '/api/invoices/' . self::id($ref) . '?referenceType=' . $type . ($hash === null ? '' : '&hash=' . rawurlencode($hash));
        $j = $this->json('GET', $path, (int) (self::MAX_PDF_BYTES * 1.4) + 4096);
        $b64 = is_array($j) && is_string($j['Base64EncodedInvoice'] ?? null) ? $j['Base64EncodedInvoice'] : null;
        if ($b64 === null || $b64 === '') {
            throw new CwException('p2g_no_invoice', 'Parcel2Go gave no invoice for this label', 502);
        }
        $pdf = base64_decode($b64, true);
        if (!is_string($pdf) || strlen($pdf) > self::MAX_PDF_BYTES || !str_starts_with($pdf, '%PDF-')) {
            throw new CwException('p2g_no_invoice', 'Parcel2Go\'s invoice for this label is not a PDF CW can read', 502);
        }
        return $pdf;
    }

    /**
     * The Royal Mail numbers printed on a Royal Mail line's labels (PGL15, PGL16). ONE request, tried at most $maxGets times (429 and 5xx tries
     * count) and never started, tried again or waited for after $until (p2g_label_budget); the time left bounds the request's HTTP timeout, a
     * 401's token renewal and each PDF's reading too (PGL16). The answer:
     *  - 404 / 408 (LABEL_LATER): state 'later' (not ready yet: asked again later);
     *  - no label (Base64EncodedLabels null or [], no failed label said): state 'empty' (never a read);
     *  - an answer that does not add up: REFUSED, p2g_label_mismatch (the caller counts it failed): it says labels failed (FailedLabels above 0),
     *    its SuccessfulLabels is not the labels it holds, its labels are not one for each of the line's $parcels, a label names a Parcel2Go
     *    line that is not this one (LABEL_P2G_REF), or two labels print the same number;
     *  - else EACH label PDF is read (labelPdfs() counts it) and checked before the line is classed (PGL17): its number is the ONE Royal Mail
     *    number of its text printed at least LABEL_RM_PRINTED times (labelTokens(): whole tokens); any label naming another line or printing a
     *    number another label of the line prints refuses the line (p2g_label_mismatch, above); then a label without such a number gives NO number
     *    of the line (state 'read', [] : never a part, never a guess); else state 'read' with one number a label.
     * The PDFs and their text hold the customer's name and address: they live only in this call (never stored, logged, printed or put in a
     * refusal; the text is read through $pdf, PdftotextText: the PDF on the converter's standard input, nothing written to disk).
     *
     * @param string $hash the line's Hash as kept (p2g_line.doc_hash; keepLine's shape)
     * @param int $parcels the line's parcels (p2g_parcel rows): its labels must be one for each
     * @return array{state: 'later'|'empty'|'read', numbers: list<string>}
     */
    public function labelTracking(int $orderLineId, #[\SensitiveParameter] string $hash, P2gPdfText $pdf, int $parcels, int $maxGets = self::TRIES,
        ?float $until = null): array
    {
        if (preg_match('/^[A-Za-z0-9+\/=_-]{8,128}$/D', $hash) !== 1) {
            throw new \InvalidArgumentException('a label is asked for with its line\'s hash as Parcel2Go gave it');
        }
        if ($parcels < 1 || $parcels > self::MAX_LABELS) {
            throw new \InvalidArgumentException('a line has 1 to ' . self::MAX_LABELS . ' parcels');
        }
        $path = '/api/labels/' . self::id($orderLineId) . '?referenceType=OrderLineId&detailLevel=Labels&labelMedia=A4&labelFormat=PDF&hash=' . rawurlencode($hash);
        $this->labelGetsLeft = max(0, min(self::TRIES, $maxGets));
        $this->labelUntil = $until;
        $this->inLabel = true;
        try {
            $r = $this->send('GET', $path, null, self::MAX_LABEL_JSON_BYTES, self::LABEL_LATER);
        } finally {
            $this->labelGetsLeft = null;
            $this->labelUntil = null;
            $this->inLabel = false;
        }
        if ($r['status'] !== 200) {
            return ['state' => self::LABEL_LATER_STATE, 'numbers' => []]; // not ready yet (404 / 408): asked again later
        }
        $j = self::decode($r['body'], 'its labels');
        unset($r);
        if (!is_array($j) || !array_key_exists('Base64EncodedLabels', $j)) {
            throw new CwException('p2g_shape', 'Parcel2Go\'s labels of a line are not in the form CW knows', 502);
        }
        $labels = $j['Base64EncodedLabels'] ?? [];
        $failed = $j['FailedLabels'] ?? null;
        $made = $j['SuccessfulLabels'] ?? null;
        if (!is_array($labels) || !array_is_list($labels) || count($labels) > self::MAX_LABELS || ($failed !== null && (!is_int($failed) || $failed < 0))
            || ($made !== null && (!is_int($made) || $made < 0))) {
            throw new CwException('p2g_shape', 'Parcel2Go\'s labels of a line are not in the form CW knows', 502);
        }
        unset($j);
        // an answer that does not add up gives nothing of the line, and says so (PGL16): never a number from it
        $mismatch = static fn (string $why): CwException => new CwException('p2g_label_mismatch', 'Parcel2Go\'s labels of this line do not add up (' . $why
            . '): no number was read from them', 502);
        if (is_int($failed) && $failed > 0) {
            throw $mismatch('it says labels failed');
        }
        if ($made !== null && $made !== count($labels)) {
            throw $mismatch('its count of labels is not the labels it holds');
        }
        if ($labels === []) {
            return ['state' => self::LABEL_EMPTY_STATE, 'numbers' => []]; // no label: not a read
        }
        if (count($labels) !== $parcels) {
            throw $mismatch('not one label for each of its parcels');
        }
        // EVERY label is read and checked (its references, its number) before the line is classed (PGL17, the second re-check: a first label with
        // no usable number ended the read, so a later one naming another line, or repeating another's number, went unseen)
        $out = [];
        $unusable = false;
        foreach ($labels as $b64) {
            $left = $this->labelLeft($until);
            if ($left !== null && $left <= 0) {
                throw new CwException('p2g_label_budget', 'this run\'s time for labels was up before a label could be read: the next run goes on', 503);
            }
            $bytes = is_string($b64) && $b64 !== '' && strlen($b64) <= (int) ceil(self::MAX_PDF_BYTES / 3) * 4 + 4 ? base64_decode($b64, true) : false;
            if (!is_string($bytes) || strlen($bytes) > self::MAX_PDF_BYTES || !str_starts_with($bytes, '%PDF-')) {
                throw new CwException('p2g_shape', 'a label Parcel2Go gave for a line is not a PDF CW can read', 502);
            }
            $text = $pdf->text($bytes, $left);
            unset($bytes);
            $this->labelPdfs++;
            $refs = self::labelRefs($text);
            $found = self::labelTokens($text);
            unset($text);
            if (array_diff($refs, [(string) $orderLineId]) !== []) {
                throw $mismatch('a label names another Parcel2Go line');
            }
            if (count($found) !== 1 || reset($found) < self::LABEL_RM_PRINTED) {
                $unusable = true; // none, more than one, or printed once: no number of this line from its labels (the others still checked)
                continue;
            }
            $n = (string) array_key_first($found);
            if (isset($out[$n])) {
                throw $mismatch('two of its labels print the same number');
            }
            $out[$n] = true;
        }
        if ($unusable) {
            return ['state' => self::LABEL_READ_STATE, 'numbers' => []]; // every label checked, one gives no number: none of the line's (never a part)
        }
        $out = array_map('strval', array_keys($out));
        sort($out, SORT_STRING);
        return ['state' => self::LABEL_READ_STATE, 'numbers' => $out];
    }

    /** What is left of a label call's time: the caller's $until and the job's deadline, whichever comes first; null: no limit. */
    private function labelLeft(?float $until): ?float
    {
        $ends = array_filter([$until, $this->deadline], static fn (?float $t): bool => $t !== null);
        return $ends === [] ? null : min($ends) - microtime(true);
    }

    /**
     * The Royal Mail numbers a label's text prints (distinct, sorted; PGL15), in CW's form (SnapshotBody::tracking): WHOLE tokens only
     * (LABEL_RM_TOKEN, line by line, never across lines); a number printed twice is one.
     *
     * @return list<string>
     */
    public static function labelNumbers(string $text): array
    {
        $out = array_map('strval', array_keys(self::labelTokens($text)));
        sort($out, SORT_STRING);
        return $out;
    }

    /**
     * Each Royal Mail number a label's text prints, in CW's form, and how many times (PGL16): WHOLE tokens only (LABEL_RM_TOKEN, line by line,
     * never across lines); "YD 0000 0040 1GB" and "YD000000401GB" are the same number.
     *
     * @return array<string, int>
     */
    public static function labelTokens(string $text): array
    {
        $found = [];
        foreach (preg_split('/\r\n|\r|\n|\f/', $text) ?: [] as $line) {
            preg_match_all(self::LABEL_RM_TOKEN, $line, $m);
            foreach ($m[0] as $n) {
                $k = str_replace([' ', '-'], '', $n);
                $found[$k] = ($found[$k] ?? 0) + 1;
            }
        }
        ksort($found, SORT_STRING);
        return $found;
    }

    /**
     * The Parcel2Go line references a label's text prints (LABEL_P2G_REF; PGL16), each once, its digits without leading zeros, sorted.
     *
     * @return list<string>
     */
    public static function labelRefs(string $text): array
    {
        preg_match_all(self::LABEL_P2G_REF, $text, $m);
        $out = array_values(array_unique(array_map(static fn (string $d): string => ltrim($d, '0') === '' ? '0' : ltrim($d, '0'), $m[1])));
        sort($out, SORT_STRING);
        return $out;
    }

    /**
     * One line of the recent list as CW keeps it: the rest of the answer (addresses, names, contents, links) is never read, but for the
     * line's hash from its label links when its Hash is empty (labelLinkHash, PGL18).
     *
     * @param array<mixed> $o
     * @return array{order_line_id: int, transaction_id: ?int, paid_at: ?string, service_slug: ?string, courier_slug: ?string, p2g_source: ?string,
     *   kind: string, country_iso3: ?string, parcels: int, doc_hash: ?string}
     */
    public static function keepLine(array $o, int $n): array
    {
        $olid = $o['OrderLineId'] ?? null;
        if (!is_int($olid) || $olid <= 0) {
            throw new CwException('p2g_shape', "line {$n} of Parcel2Go's list has no order line number: nothing was read", 502);
        }
        $tx = $o['TransactionId'] ?? null;
        $paid = $o['PaidDate'] ?? null;
        $source = is_string($o['Source'] ?? null) ? (in_array($o['Source'], self::SOURCES, true) ? $o['Source'] : 'other') : null;
        $parcels = is_array($o['Parcels'] ?? null) ? count($o['Parcels']) : 1;
        $country = is_array($o['DeliveryAddress'] ?? null) && is_string($o['DeliveryAddress']['CountryIsoCode'] ?? null)
            && preg_match('/^[A-Z]{3}$/D', $o['DeliveryAddress']['CountryIsoCode']) === 1 ? $o['DeliveryAddress']['CountryIsoCode'] : null;
        // the line's hash (PGL18): its label links' when they give one; Hash alone only when no label link gives one; both, but different: none
        // (a Hash that is not the label's, e.g. the basket's, is never kept: a kept hash is never replaced by a later list)
        $given = is_string($o['Hash'] ?? null) && preg_match(self::KEPT_HASH, $o['Hash']) === 1 ? $o['Hash'] : null;
        $linked = self::labelLinkHash($o['Links'] ?? null, $olid);
        $hash = $given === null || $linked === null ? $given ?? $linked : ($given === $linked ? $given : null);
        return ['order_line_id' => $olid, 'transaction_id' => is_int($tx) && $tx > 0 ? $tx : null,
            'paid_at' => $paid === null ? null : (is_string($paid) ? self::utc($paid, $n) : throw new CwException('p2g_shape', "line {$n} of Parcel2Go's list has a paid date CW cannot read", 502)),
            // the service as its NAME's slug, as the invoice prints it (a price row must be the label's own service: Parcel2Go::store); no name: unknown
            'service_slug' => is_string($o['Service'] ?? null) ? self::slug($o['Service'], 64) : null,
            'courier_slug' => is_string($o['Courier'] ?? null) ? self::slug($o['Courier'], 40) : null, 'p2g_source' => $source,
            'kind' => $source === 'AutoTopup' ? 'topup' : 'parcel', 'country_iso3' => $country, 'parcels' => max(1, min(50, $parcels)), 'doc_hash' => $hash];
    }

    /**
     * A line's hash from its label links (PGL18, CW-1234; the lead's read-only probe of the real list, 9 Dec 2026): Parcel2Go's list leaves
     * the line's Hash empty (null on 25 of 25 lines) and gives it in the line's label links instead,
     * www.parcel2go.com/label/orderline?media=<n>&orderlineid=<the line>&hash=<it> (three of them a line, one hash). Taken only when EVERY label
     * link of the line names this very line and the same hash, in KEPT_HASH's shape, each parameter once; else null (never a guess: the label
     * is then not read, as before). Only that one value of a link is kept. A link holding a space or a control character makes none
     * (parse_url would turn it into "_": the final review of 9 Dec).
     */
    public static function labelLinkHash(mixed $links, int $olid): ?string
    {
        if (!is_array($links)) {
            return null;
        }
        $found = null;
        foreach ($links as $l) {
            $url = is_array($l) && is_string($l['Link'] ?? null) ? $l['Link'] : null;
            if ($url !== null && preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
                return null; // not a link as Parcel2Go writes one
            }
            $path = $url === null ? null : parse_url($url, PHP_URL_PATH);
            if (!is_string($path) || strcasecmp(rtrim($path, '/'), self::LABEL_LINK_PATH) !== 0) {
                continue; // not a label link (the invoice, the order's page, its tracking page)
            }
            $q = [];
            foreach (explode('&', (string) parse_url((string) $url, PHP_URL_QUERY)) as $part) {
                [$k, $v] = array_pad(explode('=', $part, 2), 2, '');
                $k = strtolower(rawurldecode($k));
                if (array_key_exists($k, $q)) {
                    return null; // a parameter twice: not a link CW reads
                }
                $q[$k] = rawurldecode($v);
            }
            $h = $q['hash'] ?? null;
            if (($q['orderlineid'] ?? null) !== (string) $olid || !is_string($h) || preg_match(self::KEPT_HASH, $h) !== 1 || ($found !== null && $found !== $h)) {
                return null; // another line's label, no hash, a hash of another form, or two hashes: none
            }
            $found = $h;
        }
        return $found;
    }

    /**
     * A date as Parcel2Go gives it (ISO-8601) in UTC. One with no zone is read as UK time (WAITS FOR THE PROBE, U3: the reference does not say).
     */
    public static function utc(string $s, int $n = 0): string
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2}:\d{2})(\.\d{1,7})?(Z|[+-]\d{2}:\d{2})?$/D', $s, $m) !== 1) {
            throw new CwException('p2g_shape', "line {$n} of Parcel2Go's list has a paid date CW cannot read", 502);
        }
        $zone = ($m[4] ?? '') === '' ? new \DateTimeZone('Europe/London') : new \DateTimeZone($m[4] === 'Z' ? '+00:00' : $m[4]);
        $frac = substr(str_pad(ltrim($m[3] ?? '', '.'), 6, '0'), 0, 6);
        $t = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', "{$m[1]} {$m[2]}.{$frac}", $zone);
        if ($t === false || $t->format('Y-m-d H:i:s') !== "{$m[1]} {$m[2]}") {
            throw new CwException('p2g_shape', "line {$n} of Parcel2Go's list has a paid date CW cannot read", 502);
        }
        return $t->setTimezone(Clock::utc())->format('Y-m-d H:i:s.u');
    }

    /**
     * A courier tracking number in the form CW's parcels keep it (upper case, no spaces or hyphens: SnapshotBody::tracking), or null. On a DPD
     * line only ($dpd: its courier is DPD), the number as Parcel2Go's tracking feed names it, "<the 14-digit parcel number>*<digits>" (the
     * lead's probe of 7 Dec 2026), is its 14 digits (PGL15; only that exact shape; any other line's such value stays refused, the final review).
     */
    public static function trackingNo(string $t, bool $dpd = false): ?string
    {
        $n = strtoupper((string) preg_replace('/[\s-]+/', '', $t));
        if ($dpd && preg_match('/^([0-9]{14})\*[0-9]{1,10}$/D', $n, $m) === 1) {
            return $m[1];
        }
        return preg_match('/^[A-Z0-9]{8,32}$/D', $n) === 1 ? $n : null;
    }

    /** A slug as CW keeps a service or a courier ("Evri Standard" -> evri-standard), or null. */
    public static function slug(string $s, int $max): ?string
    {
        $t = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($s)), '-');
        return $t !== '' && strlen($t) <= $max ? $t : null;
    }

    private static function id(int $n): string
    {
        if ($n <= 0 || $n > 999_999_999_999) {
            throw new \InvalidArgumentException('a P2G number is 1 to 12 digits');
        }
        return (string) $n;
    }

    private function json(string $method, string $path, int $maxBytes = self::MAX_JSON_BYTES): mixed
    {
        return self::decode($this->send($method, $path, null, $maxBytes)['body'], 'its answer');
    }

    private static function decode(string $body, string $what): mixed
    {
        try {
            return json_decode($body, true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            throw new CwException('p2g_shape', "Parcel2Go's answer ({$what}) is not JSON", 502);
        }
    }

    private function token(): string
    {
        if ($this->token !== null) {
            return $this->token;
        }
        $r = $this->send('POST', self::TOKEN_PATH, $this->key->tokenForm(self::SCOPE), 65536);
        $j = self::decode($r['body'], 'the token');
        $t = is_array($j) && is_string($j['access_token'] ?? null) ? $j['access_token'] : '';
        if (preg_match('/^[A-Za-z0-9._~+\/=-]{10,8000}$/D', $t) !== 1 || strtolower((string) ($j['token_type'] ?? 'bearer')) !== 'bearer') {
            throw new CwException('p2g_token', 'Parcel2Go gave no token CW can use', 502);
        }
        return $this->token = $t;
    }

    /**
     * One allowed call, with its tries. $ok: statuses given back to the caller instead of refused (404 of the tracking).
     *
     * @param list<int> $ok
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    private function send(string $method, string $path, #[\SensitiveParameter] ?string $body, int $maxBytes, array $ok = []): array
    {
        self::allowed($method, $path);
        $isToken = $path === self::TOKEN_PATH;
        $isLabel = str_starts_with($path, '/api/labels/');
        // a label call's GETs and the token they may need (a first one, or a 401's renewal) keep to the label call's time (PGL16)
        $timed = $this->inLabel && ($isLabel || $isToken);
        $budget = static fn (): CwException => new CwException('p2g_label_budget', 'this run\'s label reads or their time were used up: the next run goes on', 503);
        $renewed = false;
        for ($try = 1; ; $try++) {
            if ($this->deadline !== null && microtime(true) >= $this->deadline) {
                throw new CwException('p2g_deadline', 'this run\'s time was up before Parcel2Go could be asked again: the next run goes on', 503);
            }
            // a label: never more GETs than the caller gives (every try counts, a 429 too), never after its time (PGL15, the final review)
            if (($isLabel && $this->labelGetsLeft !== null && $this->labelGetsLeft <= 0) || ($timed && $this->labelUntil !== null && microtime(true) >= $this->labelUntil)) {
                throw $budget();
            }
            $headers = ['Accept: application/json'];
            if ($isToken) {
                $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            } else {
                $headers[] = 'Authorization: Bearer ' . $this->token();
            }
            // the HTTP timeout: what is left of the label call's time when that is shorter (a GET started with 1 s left never waits 60 s; PGL16)
            $timeout = self::TIMEOUT_SEC;
            $left = $timed ? $this->labelLeft($this->labelUntil) : null;
            if ($left !== null) {
                if ($left <= 0) {
                    throw $budget();
                }
                $timeout = max(1, min(self::TIMEOUT_SEC, (int) ceil($left)));
            }
            $this->calls++;
            if ($isLabel) {
                $this->labelCalls++;
                $this->labelGetsLeft = $this->labelGetsLeft === null ? null : $this->labelGetsLeft - 1;
            }
            $wait = null;
            try {
                $r = $this->http->request($method, $this->key->apiBase . $path, $headers, $body, $timeout, $maxBytes);
            } catch (P2gHttpFailed $e) {
                $r = null;
                $why = $e->getMessage();
            }
            if ($r !== null) {
                $s = (int) $r['status'];
                if (($s >= 200 && $s < 300) || in_array($s, $ok, true)) {
                    return $r;
                }
                if ($s === 401 && !$isToken && !$renewed) {
                    $this->token = null;
                    $renewed = true;
                    $try--;
                    continue;
                }
                $why = 'HTTP ' . $s;
                if ($s !== 429 && $s < 500) {
                    throw new CwException('p2g_refused', sprintf('Parcel2Go refused %s %s (%s)', $method, self::named($path), $why), 502, ['status' => $s]);
                }
                $ra = $r['headers']['retry-after'] ?? null;
                $wait = is_string($ra) && ctype_digit($ra) ? min(30, (int) $ra) : null;
            }
            if ($try >= self::TRIES) {
                throw new CwException('p2g_unreachable', sprintf('Parcel2Go could not be read (%s %s: %s, %d tries): the next run tries again', $method, self::named($path),
                    $why, self::TRIES), 503);
            }
            $wait ??= 2 ** $try;
            if (($isLabel && $this->labelGetsLeft !== null && $this->labelGetsLeft <= 0) || ($timed && $this->labelUntil !== null && microtime(true) + $wait >= $this->labelUntil)) {
                throw $budget();
            }
            ($this->sleep)($wait);
        }
    }

    /** Refuses any call CW does not make (before anything is sent). */
    public static function allowed(string $method, string $path): void
    {
        foreach (self::CALLS[$method] ?? [] as $re) {
            if (preg_match($re, $path) === 1) {
                return;
            }
        }
        throw new \LogicException('CW never sends this request to Parcel2Go');
    }

    /** A call's name for a refusal: its path without the line's number or hash. */
    private static function named(string $path): string
    {
        return (string) preg_replace(['/\?.*$/s', '#/[0-9]{1,12}$#'], ['', '/{n}'], $path);
    }
}
