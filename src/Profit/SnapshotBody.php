<?php

declare(strict_types=1);

namespace CW\Profit;

use CW\Clock;
use CW\CwException;
use CW\Idempotency;
use CW\Reservations;

/**
 * The shop -> CW order snapshot (the agreed contract: /root/cw_work/profit_20261119/build/CONTRACT.md; docs/decisions.md PR1-PR3): one
 * whole picture of an order's money and parcels. parse() checks every field the contract names and returns the NORMALISED body: only
 * those fields, in a fixed shape (ids as strings, times as UTC "Y-m-d H:i:s.u", money as integer pence inc VAT). An unknown field is
 * ignored and never kept (forward compatible, and no personal data can ride in on a field CW does not know). A bad field is 400
 * bad_snapshot with `field` naming it (lines[3].price_inc).
 *
 * hash() is the content's fingerprint WITHOUT the version: the same content sent again with a newer version is "same".
 *
 * CW-1204 (connector 0.4.21, docs/decisions.md PC1-PC3): the optional `discounts` list, the order's points spent and coupon codes. Absent: no
 * key in the normalised body (exactly the body CW stored before, so its hash is unchanged: "not sent by this shop yet"); [] = none on the
 * order. Each entry {kind: coupon, code (A-Z 0-9 - _, 1-64, or null), amount_inc, refunded} or {kind: points, points, amount_inc, refunded},
 * at most MAX_DISCOUNTS, every field checked (a bad one = 400 bad_snapshot naming it, discounts[2].code); an entry keeps only its own
 * fields. No name or e-mail can be kept: a code is only that shape.
 *
 * CW-1147 (docs/decisions.md RPL2; CONTRACT change 10): the optional `replacement` object of a replacement order ({kind: free | paid, reason: a
 * word of the shops' list or null, of: the order it replaces or null}). Absent or null: no key in the normalised body (its hash unchanged); a
 * note or any other key is never kept.
 *
 * No free text is ever kept (the final review of 6d59eda, b-HIGH2; docs/decisions.md PR96): every text field takes only the shapes the
 * connector really sends. The four ids are the connector's own shapes (connector 0.4.17; the Codex check of the fix round, F12 PARTLY,
 * PR153), refused otherwise (they are keys): the order ref and a line_id the shop's number with a proto copy's store prefix at most, a
 * variant_id digits, parent_ref and sub_of an order's number from 1 (the prefix at most) or null; a parcel ref is odl:/orl: + digits; the
 * order number is digits, else ""; the delivery method id is digits, the service code 1-3 digits or one of Royal Mail's
 * codes, else null / ""; statuses, the payment way and the carrier are words of a fixed list, else "other"; a delivery method or service
 * name is kept only when it is one of the real names (SERVICE_NAMES, in its own spelling), else null / "" (PR155). So a name, an e-mail
 * address, a phone number or a postal address can never be stored, whatever a connector maps into a field.
 */
final class SnapshotBody
{
    public const MAX_LINES = 1000;
    public const MAX_PARCELS = 50;
    public const MAX_BYTES = 256 * 1024;
    /** A shop line is ONE unit (one orders_items row: the connector always sends qty 1; the final review of 6d59eda, c-M1, PR97). */
    public const LINE_QTY = 1;
    /** A code (a parcel ref before its own shape below is checked), never a text with spaces or @. */
    public const CODE = '/^[A-Za-z0-9][A-Za-z0-9:_.\-]{0,63}$/D';
    /**
     * The four ids in the connector's real shapes (0.4.17, src/central_warehouse/snapshot.php and lib/config.php; README of build/A, "The four
     * ids' real shapes"; the Codex check of the fix round, F12 PARTLY, PR153): the store prefix (ref_prefix) is '' on a live site and
     * `[a-z][a-z0-9]{0,11}-` on a proto copy only. The order ref (the PUT path's {ref}, a bulk line's "ref": cw_order_ref = prefix + ord_id) and
     * a line_id (prefix + ordi_id, the CW unit id) are the shop's number with that prefix at most; a variant_id is the shop's ordi_prodt_id,
     * digits (no prefix; "0" when the row has none); parent_ref and sub_of (cw_snapshot_ref) an order's number from 1 with the prefix at most,
     * or null. The real month (65,363 orders, 781,037 lines of 1 Oct - 19 Nov) holds no other shape. So a person's name, an e-mail address or
     * an address is never stored as a key.
     */
    public const ORDER_REF = '/^(?:[a-z][a-z0-9]{0,11}-)?[1-9][0-9]{0,18}$/D';
    public const LINE_ID = self::ORDER_REF;
    /**
     * Canonical integers (the third final review, b-HIGH2, PR154): the connector writes each id with PHP's (int) cast, so its digits never
     * start with 0 ("0" itself only for a variant: a row with none) and fit a 64-bit integer (at most 19 digits). "07700900123" (a phone
     * number) is never an id, wherever it is sent.
     */
    public const VARIANT_ID = '/^(?:0|[1-9][0-9]{0,18})$/D';
    public const PARENT_REF = self::ORDER_REF;
    /** The order number the customer sees: digits (1567469; all 65,363 orders of the real month), or "" (PR153: no letters before it). */
    public const ORDER_NO = '/^(?:[1-9][0-9]{0,9})?$/D';
    /** The shops' order statuses (lower case words); any other is kept as "other". */
    public const ORDER_STATUSES = ['completed', 'cancelled', 'canceled', 'processing', 'failed', 'pending', 'pending_payment', 'awaiting_payment', 'refunded',
        'partially_refunded', 'on_hold', 'hold', 'paid', 'dispatched', 'part_dispatched', 'partially_dispatched', 'shipped', 'partially_shipped', 'delivered',
        'returned', 'draft', 'new', 'abandoned', 'expired', 'declined', 'error', 'fraud', 'awaiting_dispatch', 'packed', 'picked', 'ready', 'collected', 'backorder',
        'back_order', 'pre_order', 'void', 'voided', 'archived', 'other'];
    /** The parcels' statuses (lower case words); any other is kept as "other". */
    public const PARCEL_STATUSES = ['generated', 'created', 'cancelled', 'canceled', 'error', 'failed', 'printed', 'dispatched', 'shipped', 'delivered', 'returned',
        'void', 'voided', 'pending', 'manifested', 'collected', 'awaiting_label', 'label_created', 'in_transit', 'out_for_delivery', 'lost', 'damaged', 'held',
        'booked', 'submitted', 'accepted', 'rejected', 'completed', 'processing', 'new', 'draft', 'ready', 'packed', 'other'];
    /** The shops' payment ways (CONTRACT change 3); any other is kept as "other". */
    public const GATEWAYS = ['', 'globalpay', 'pp', 'pphf', 'viva', 'payroc', 'office', 'paypal', 'worldpay', 'stripe', 'card', 'cash', 'bank_transfer', 'cod', 'other'];
    /** The carriers (the connector's words); any other is kept as "other". */
    public const CARRIERS = ['', 'royal_mail', 'dpd', 'dpd_local', 'manual', 'in_store', 'evri', 'hermes', 'parcel2go', 'ups', 'dhl', 'fedex', 'yodel', 'parcelforce',
        'apc', 'tnt', 'amazon', 'inpost', 'collection', 'other'];
    /**
     * The delivery method and parcel service names CW keeps (the final re-check of the fix round, p-HIGH, PR155): every name seen 5 times or
     * more on the parcels of the 50 real Vape and Go day files (1 Oct - 19 Nov 2026, 65,769 parcels; the rest were 4 rows of 2 odd shapes),
     * the shop's shiping_master.shipm_providor (connector snapshot.php: a parcel's service and the order's delivery method alike), and the
     * return label (CONTRACT change 4). A name is compared trimmed, its inner white space as one space, without case; it is stored in this
     * spelling. Any other text is not kept (null / ""), never refused. Electrofag's and Vape Big's own names are not here yet: add them
     * before those stores are switched on (README of build/A, known limit 41).
     */
    public const SERVICE_NAMES = ['Royal Mail Tracked 48 (2-4 Working Days)', 'DPD', 'Royal Mail Tracked 24(1-2 Working Days)', 'DPD Pickup (2 day Service)',
        'Royal Mail Local Collect (1-2 Working days)', 'Royal Mail Special Next Day Delivery', 'DPD Weekend Delivery', 'EVRI International', 'DPD Sunday Delivery',
        'In Store Collection Preston', 'DPD 2 Day Service', 'Return label', 'Royal Mail International Tracked'];
    /** A parcel's ref: the shop's dispatch row (odl:<id>) or return label (orl:<id>), CONTRACT change 4; nothing else (PR141). */
    public const PARCEL_REF = '/^(?:odl|orl):[0-9]{1,18}$/iD';
    /** A negative discount (a coupon's rounding pennies) is at most this many pence (CONTRACT.md, change 1). */
    public const MAX_NEGATIVE_DISCOUNT = 10_000;
    /**
     * How far below 0 a line's price may go, and how far below minus its price its discount may go, in pence (CONTRACT.md change 8, PR83:
     * the shop leaves spread remainders of -2p / -3p and a coupon's remainder of -99p on a 49p line).
     */
    public const MAX_NEGATIVE_PRICE = 100;
    /** CW-1204: the most entries a discounts list may hold (the connector sends none rather than more). */
    public const MAX_DISCOUNTS = 20;
    /** CW-1204: the kinds of a discounts entry (the owner: points and coupon codes only, no multi-buy). */
    public const DISCOUNT_KINDS = ['coupon', 'points'];
    /** CW-1204: a coupon code as the connector sends it (trimmed and upper case by the shop's side), else it sends null. */
    public const COUPON_CODE = '/^[A-Z0-9_-]{1,64}$/D';
    /** CW-1204: the most points one entry may hold (INT; the shops' biggest is a few thousand). */
    public const MAX_POINTS = 2_147_483_647;
    /** The swap release (SW1): the most cancelled lines one replacement line may name in `replaces`. */
    public const MAX_REPLACES = 10;
    /** The swap release (SW1): the words of a swap's and a cancel's `reason`; any other string is kept as `other`. */
    public const REASONS = ['not_on_shelf', 'damaged', 'other'];
    /** CW-1147 (docs/decisions.md RPL2; CONTRACT change 10): the kinds of the optional `replacement` object (the shop's FREE clone, its PAID office order). */
    public const REPLACEMENT_KINDS = ['free', 'paid'];
    /**
     * CW-1147 (RPL2): the words of a replacement's `reason`: the shops' own list (App office_replacement_words.php orp_reasons(), live 14 Dec 2026);
     * any other string is kept as `other` (no free text is ever kept). The same list, in this order, is sale_order.repl_reason's ENUM (0104).
     * CW-1278 (RPL13): returned_undelivered (the parcel came back to the shop not delivered; VPG T-930), added at the END of both (0106).
     */
    public const REPLACEMENT_REASONS = ['lost', 'damaged', 'faulty', 'wrong_item', 'missing', 'goodwill', 'other', 'returned_undelivered'];
    /** A paid or label time may be at most this far after CW's clock (the shops' clocks drift a little). */
    public const MAX_AHEAD_SEC = Clock::MAX_AHEAD_SEC;
    /**
     * CW-1230 (docs/decisions.md MC3; DESIGN D3, the contract with connector 0.4.25): a MONEY channel's (an orders_only WooCommerce shop with its
     * money switch on) own shapes, checked only for such a channel (parse() with $money): a line's variant_id is the CW item CODE (CW-nnnnnn, the
     * commit's code rule upper case, at most 32 characters: CW resolves it to the item itself, MC5), a parcel ref is the shop's Woo parcel row
     * `wpa:<digits>`. Every other field is the three shops' (the order ref and a line id are digits: the Woo order id and the Woo line id x 1000 +
     * n). A website's body is parsed exactly as before: its shapes, keys and hash never change.
     */
    public const MONEY_VARIANT_ID = '/^CW-[0-9]{6,29}$/D';
    public const MONEY_PARCEL_REF = '/^wpa:[0-9]{1,18}$/D';
    private const MONEY_VARIANT_WORDS = "a CW item code: CW- and at least 6 digits, upper case (CW-003392)";

    /**
     * @param array<string, mixed> $raw the decoded JSON object
     * @param bool $money CW-1230 (MC3): the body of a MONEY channel (its own variant and parcel shapes, and the optional payment_fee_pence); false:
     *        a website's, exactly as before
     * @return array<string, mixed> the normalised body
     */
    public static function parse(array $raw, \DateTimeImmutable $now, bool $money = false): array
    {
        if (($raw['v'] ?? null) !== 1) {
            throw self::bad('v', 'v must be 1');
        }
        $version = $raw['version'] ?? null;
        if (!is_int($version) || $version < 1) {
            throw self::bad('version', 'version must be a whole number from 1');
        }
        $currency = $raw['currency'] ?? null;
        if ($currency !== 'GBP') {
            throw self::bad('currency', 'currency must be GBP');
        }
        $placed = self::time($raw['placed_at'] ?? null, 'placed_at', $now, true);
        // paid_at is always sent (null when not paid): a body without it is refused, never read as "not paid", which would take a paid sale
        // off its day (the final review of 6d59eda, b-M; PR101).
        if (!array_key_exists('paid_at', $raw)) {
            throw self::bad('paid_at', 'paid_at must be sent (null when the order is not paid)');
        }
        $paid = self::time($raw['paid_at'], 'paid_at', $now, true);
        // parent_ref is always sent too (null when the order is no re-send): a body without it is refused, never read as "no parent", which
        // would make a replacement its own sale again (the second final review of 3c31d94, b-M2, PR142; connector 0.4.17 always sends it).
        if (!array_key_exists('parent_ref', $raw)) {
            throw self::bad('parent_ref', 'parent_ref must be sent (null when the order is no re-send)');
        }
        $parent = $raw['parent_ref'];
        if ($parent !== null) {
            $parent = self::ref($parent, 'parent_ref', self::PARENT_REF, self::PARENT_WORDS);
        }
        // An office "sub order" (CONTRACT.md, change 2): its own sale, kept to show the link.
        $subOf = $raw['sub_of'] ?? null;
        if ($subOf !== null) {
            $subOf = self::ref($subOf, 'sub_of', self::PARENT_REF, self::PARENT_WORDS);
        }
        $lines = $raw['lines'] ?? null;
        if (!is_array($lines) || !array_is_list($lines)) {
            throw self::bad('lines', 'lines must be a list');
        }
        if (count($lines) > self::MAX_LINES) {
            throw self::bad('lines', 'an order may have at most ' . self::MAX_LINES . ' lines');
        }
        $outLines = [];
        $seen = [];
        foreach ($lines as $i => $l) {
            $f = "lines[{$i}]";
            if (!is_array($l) || array_is_list($l) && $l !== []) {
                throw self::bad($f, "{$f} must be an object");
            }
            $id = self::ref($l['line_id'] ?? null, "{$f}.line_id", self::LINE_ID, self::LINE_WORDS);
            // The same line in another case is the same line to the database (its key compares without case: the final review of 6d59eda, b-M).
            if (isset($seen[strtolower($id)])) {
                throw self::bad("{$f}.line_id", "line {$id} appears twice");
            }
            $seen[strtolower($id)] = true;
            $qty = $l['qty'] ?? null;
            if ($qty !== self::LINE_QTY) {
                throw self::bad("{$f}.qty", "{$f}.qty must be 1 (one shop order line is one unit)");
            }
            // A price may be a few pence below 0 (CONTRACT.md change 8, PR83: a spread remainder the shop stores next to free lines), down to
            // -MAX_NEGATIVE_PRICE.
            $price = self::pence($l['price_inc'] ?? null, "{$f}.price_inc", true);
            if ($price < -self::MAX_NEGATIVE_PRICE) {
                throw self::bad("{$f}.price_inc", "{$f}.price_inc may be below 0 by at most " . self::MAX_NEGATIVE_PRICE . ' pence');
            }
            // A discount may be below 0 (CONTRACT.md changes 1 and 8): the shop leaves a coupon's rounding pennies on one line; never below
            // minus (the line's price + MAX_NEGATIVE_PRICE), nor below -MAX_NEGATIVE_DISCOUNT.
            $discount = self::pence($l['discount_inc'] ?? 0, "{$f}.discount_inc", true);
            if ($discount < -min($price + self::MAX_NEGATIVE_PRICE, self::MAX_NEGATIVE_DISCOUNT)) {
                throw self::bad("{$f}.discount_inc", "{$f}.discount_inc may be below 0 by at most the line's price + " . self::MAX_NEGATIVE_PRICE . ' pence and at most '
                    . self::MAX_NEGATIVE_DISCOUNT . ' pence');
            }
            $line = [
                'line_id' => $id,
                'variant_id' => $money ? self::ref($l['variant_id'] ?? null, "{$f}.variant_id", self::MONEY_VARIANT_ID, self::MONEY_VARIANT_WORDS)
                    : self::ref($l['variant_id'] ?? null, "{$f}.variant_id", self::VARIANT_ID, self::VARIANT_WORDS),
                'qty' => $qty,
                'price_inc' => $price,
                'discount_inc' => $discount,
                'cancelled' => self::flag($l['cancelled'] ?? false, "{$f}.cancelled"),
                'refund_inc' => self::pence($l['refund_inc'] ?? 0, "{$f}.refund_inc"),
                'free' => self::flag($l['free'] ?? false, "{$f}.free"),
            ];
            // The swap release (docs/decisions.md SW1): `replaces` + `reason` only when `replaces` was sent (absent: the line, the body and its hash
            // exactly as CW stored them before); `reason` is checked whenever it is sent, kept only beside `replaces`.
            $reason = array_key_exists('reason', $l) ? self::reason($l['reason'], "{$f}.reason") : null;
            if (array_key_exists('replaces', $l)) {
                $line['replaces'] = self::replaces($l['replaces'], "{$f}.replaces", $id);
                $line['reason'] = $reason;
            }
            $outLines[] = $line;
        }
        $d = $raw['delivery'] ?? null;
        if ($d !== null && (!is_array($d) || (array_is_list($d) && $d !== []))) {
            throw self::bad('delivery', 'delivery must be an object or null');
        }
        $d ??= [];
        $delivery = [
            'method_id' => self::digits(self::optText($d['method_id'] ?? null, 'delivery.method_id', 64, true)),
            'method' => self::serviceName($d['method'] ?? null),
            'charged_inc' => self::pence($d['charged_inc'] ?? 0, 'delivery.charged_inc'),
            'refund_inc' => self::pence($d['refund_inc'] ?? 0, 'delivery.refund_inc'),
        ];
        $parcels = $raw['parcels'] ?? [];
        if (!is_array($parcels) || !array_is_list($parcels)) {
            throw self::bad('parcels', 'parcels must be a list');
        }
        if (count($parcels) > self::MAX_PARCELS) {
            throw self::bad('parcels', 'an order may have at most ' . self::MAX_PARCELS . ' parcels');
        }
        $outParcels = [];
        $seenP = [];
        foreach ($parcels as $i => $p) {
            $f = "parcels[{$i}]";
            if (!is_array($p) || (array_is_list($p) && $p !== [])) {
                throw self::bad($f, "{$f} must be an object");
            }
            $ref = self::ref($p['parcel_ref'] ?? null, "{$f}.parcel_ref");
            // Only the shop's own shapes: a name or any other text there is refused, never kept (it would stay after the parcel is gone).
            if ($money ? preg_match(self::MONEY_PARCEL_REF, $ref) !== 1 : preg_match(self::PARCEL_REF, $ref) !== 1) {
                throw self::bad("{$f}.parcel_ref", $money ? "{$f}.parcel_ref must be wpa:<number>" : "{$f}.parcel_ref must be odl:<number> or orl:<number>");
            }
            if (isset($seenP[strtolower($ref)])) {
                throw self::bad("{$f}.parcel_ref", "parcel {$ref} appears twice");
            }
            $seenP[strtolower($ref)] = true;
            $carrier = self::word((string) self::optText($p['carrier'] ?? null, "{$f}.carrier", 32), self::CARRIERS);
            $outParcels[] = [
                'parcel_ref' => $ref,
                'tracking_no' => self::tracking(self::optText($p['tracking_no'] ?? null, "{$f}.tracking_no", 64, true), $carrier,
                    self::flag($p['manual'] ?? false, "{$f}.manual")),
                'carrier' => $carrier,
                // Any code outside the carriers' list is "", never a refusal (a long or broken text too: the Codex check of the fix round, r13 b).
                'service_code' => self::serviceCode(is_int($p['service_code'] ?? null) ? (string) $p['service_code']
                    : (is_string($p['service_code'] ?? null) ? trim($p['service_code']) : null)),
                // Any name outside the list is "", never a refusal (the final re-check of the fix round, p-HIGH, PR155).
                'service' => (string) self::serviceName($p['service'] ?? null),
                'status' => self::word((string) self::optText($p['status'] ?? null, "{$f}.status", 32), self::PARCEL_STATUSES),
                'label_at' => self::time($p['label_at'] ?? null, "{$f}.label_at", $now, true),
                'shipped_at' => self::time($p['shipped_at'] ?? null, "{$f}.shipped_at", $now, true),
                'manual' => self::flag($p['manual'] ?? false, "{$f}.manual"),
                'partial' => self::flag($p['partial'] ?? false, "{$f}.partial"),
            ];
        }
        $out = [
            'v' => 1,
            'version' => $version,
            'order_no' => self::orderNo(self::optText($raw['order_no'] ?? null, 'order_no', 64, true)),
            'status' => self::word((string) self::optText($raw['status'] ?? null, 'status', 32), self::ORDER_STATUSES),
            'placed_at' => $placed,
            'paid_at' => $paid,
            'gateway' => self::word((string) self::optText($raw['gateway'] ?? null, 'gateway', 32), self::GATEWAYS),
            'currency' => 'GBP',
            'parent_ref' => $parent,
            'sub_of' => $subOf,
            'lines' => $outLines,
            'delivery' => $delivery,
            'order_refund_inc' => self::pence($raw['order_refund_inc'] ?? 0, 'order_refund_inc'),
            'grand_inc' => self::pence($raw['grand_inc'] ?? 0, 'grand_inc'),
            'parcels' => $outParcels,
        ];
        // CW-1230 (MC12): a money channel's payment fee the shop kept for the order (Hayati: PayPal's fee less what its refunds gave back), whole
        // pence from 0; absent or null: not known (no key: CW estimates it from a rate setting, or none). A website's body never keeps the field.
        if ($money && ($raw['payment_fee_pence'] ?? null) !== null) {
            $out['payment_fee_pence'] = self::pence($raw['payment_fee_pence'], 'payment_fee_pence');
        }
        // CW-1204: the list only when sent (its absence keeps the body, and its hash, as it always was)
        if (array_key_exists('discounts', $raw)) {
            $out['discounts'] = self::discounts($raw['discounts']);
            // F3 #4 (Codex final2): when the shop READ that list (connector 0.4.21: the batch's read time, UTC with milliseconds): the list's version
            // in CW (SaleDiscounts: the newest list wins), never the later time the snapshot was queued; without it, the snapshot's version
            if (array_key_exists('discounts_as_of', $raw)) {
                try {
                    $out['discounts_as_of'] = SaleDiscounts::asOfMs($raw['discounts_as_of'], $now, 'discounts_as_of');
                } catch (CwException $e) {
                    throw self::bad('discounts_as_of', $e->getMessage());
                }
            }
        } elseif (array_key_exists('discounts_as_of', $raw)) {
            throw self::bad('discounts_as_of', 'discounts_as_of goes only with a discounts list');
        }
        // CW-1147 (docs/decisions.md RPL2; CONTRACT change 10): the optional `replacement` object only when sent and not null (absent or null: no key,
        // so every body CW holds keeps exactly its shape and its hash)
        if (($raw['replacement'] ?? null) !== null) {
            $out['replacement'] = self::replacement($raw['replacement'], $parent);
        }
        return $out;
    }

    /**
     * CW-1147 (RPL2): the `replacement` object checked and normalised to {kind, reason, of}, in that order; every other key (a note) is never kept.
     * kind: free or paid, exactly (400 replacement.kind otherwise); reason: absent or null = none, else one word of REPLACEMENT_REASONS, any other
     * string `other` (400 replacement.reason for anything that is not a string); of: absent or null = none, else the order it replaces in the
     * parent_ref shape (400 replacement.of), never another order than a parent_ref sent beside it (one replacement replaces one order). That `of` is
     * not the order itself is checked by OrderSnapshots::accept (it knows the ref).
     *
     * @return array{kind: string, reason: ?string, of: ?string}
     */
    private static function replacement(mixed $r, ?string $parent): array
    {
        if (!is_array($r) || (array_is_list($r) && $r !== [])) {
            throw self::bad('replacement', 'replacement must be an object or null');
        }
        $kind = $r['kind'] ?? null;
        if (!is_string($kind) || !in_array($kind, self::REPLACEMENT_KINDS, true)) {
            throw self::bad('replacement.kind', 'replacement.kind must be free or paid');
        }
        $reason = $r['reason'] ?? null;
        if ($reason !== null && !is_string($reason)) {
            throw self::bad('replacement.reason', 'replacement.reason must be one word: ' . implode(', ', self::REPLACEMENT_REASONS) . ', or null');
        }
        $of = $r['of'] ?? null;
        if ($of !== null) {
            $of = self::ref($of, 'replacement.of', self::PARENT_REF, self::PARENT_WORDS);
            if ($parent !== null && strcasecmp($of, $parent) !== 0) {
                throw self::bad('replacement.of', 'replacement.of must be the parent_ref when both are sent');
            }
        }
        return ['kind' => $kind, 'reason' => $reason === null ? null : (in_array($reason, self::REPLACEMENT_REASONS, true) ? $reason : 'other'), 'of' => $of];
    }

    /**
     * CW-1204 (PC2): the discounts list checked and normalised: a list of at most MAX_DISCOUNTS objects; kind coupon or points (exact); a
     * coupon's code key present, null or COUPON_CODE; a points entry's points whole from 0 to MAX_POINTS; amount_inc whole pence from 0;
     * refunded true / false. Each entry keeps only its own fields, in a fixed order.
     *
     * @return list<array<string, mixed>>
     */
    /**
     * CW-1204 F2 (PC12): a list checked exactly as a snapshot's `discounts` (POST /v1/order-discounts), its bad field named after $prefix
     * (orders[3].discounts[0].code).
     *
     * @return list<array<string, mixed>>
     */
    public static function discountsList(mixed $list, string $prefix = ''): array
    {
        try {
            return self::discounts($list);
        } catch (CwException $e) {
            throw new CwException($e->errorCode, $e->getMessage(), $e->httpStatus, ['field' => $prefix . (string) ($e->detail['field'] ?? 'discounts')]);
        }
    }

    private static function discounts(mixed $list): array
    {
        if (!is_array($list) || !array_is_list($list)) {
            throw self::bad('discounts', 'discounts must be a list');
        }
        if (count($list) > self::MAX_DISCOUNTS) {
            throw self::bad('discounts', 'an order may have at most ' . self::MAX_DISCOUNTS . ' discounts');
        }
        $out = [];
        foreach ($list as $i => $e) {
            $f = "discounts[{$i}]";
            if (!is_array($e) || (array_is_list($e) && $e !== [])) {
                throw self::bad($f, "{$f} must be an object");
            }
            $kind = $e['kind'] ?? null;
            if (!is_string($kind) || !in_array($kind, self::DISCOUNT_KINDS, true)) {
                throw self::bad("{$f}.kind", "{$f}.kind must be coupon or points");
            }
            if ($kind === 'coupon') {
                if (!array_key_exists('code', $e) || ($e['code'] !== null && (!is_string($e['code']) || preg_match(self::COUPON_CODE, $e['code']) !== 1))) {
                    throw self::bad("{$f}.code", "{$f}.code must be a code of capital letters, digits, - and _ (at most 64), or null");
                }
                $entry = ['kind' => 'coupon', 'code' => $e['code']];
            } else {
                $points = $e['points'] ?? null;
                if (!is_int($points) || $points < 0 || $points > self::MAX_POINTS) {
                    throw self::bad("{$f}.points", "{$f}.points must be a whole number from 0 to " . self::MAX_POINTS);
                }
                $entry = ['kind' => 'points', 'points' => $points];
            }
            $entry['amount_inc'] = self::pence($e['amount_inc'] ?? null, "{$f}.amount_inc");
            $entry['refunded'] = self::flag($e['refunded'] ?? null, "{$f}.refunded");
            $out[] = $entry;
        }
        return $out;
    }

    /**
     * The swap release (docs/decisions.md SW1): a line's `replaces`, the cancelled line(s) of the original this line was sent in place of: a list
     * of 1 to MAX_REPLACES line ids in the LINE_ID shape, none twice (without case, as the key compares) and never the line's own id. A bad shape is
     * 400 bad_snapshot naming the entry (lines[3].replaces[1]); a line id that names no cancelled line of the original is never refused here (the
     * link is kept and listed: SaleSwaps).
     *
     * @return list<string>
     */
    private static function replaces(mixed $list, string $field, string $ownId): array
    {
        if (!is_array($list) || !array_is_list($list)) {
            throw self::bad($field, "{$field} must be a list of line ids");
        }
        if ($list === [] || count($list) > self::MAX_REPLACES) {
            throw self::bad($field, "{$field} must name 1 to " . self::MAX_REPLACES . ' lines');
        }
        $out = [];
        $seen = [];
        foreach ($list as $i => $v) {
            $id = self::ref($v, "{$field}[{$i}]", self::LINE_ID, self::LINE_WORDS);
            if (strcasecmp($id, $ownId) === 0) {
                throw self::bad("{$field}[{$i}]", "{$field}[{$i}] is the line itself");
            }
            if (isset($seen[strtolower($id)])) {
                throw self::bad("{$field}[{$i}]", "{$field}[{$i}]: line {$id} appears twice");
            }
            $seen[strtolower($id)] = true;
            $out[] = $id;
        }
        return $out;
    }

    /**
     * The swap release (SW1): why a line was swapped or a unit cancelled, one word of REASONS; any other STRING is kept as `other` (no free text
     * is ever kept); anything that is not a string (null included) is 400 naming the field. Also the cancel's `reason` (POST
     * /v1/reservations/{ref}/cancel; ReservationsController).
     */
    public static function reason(mixed $v, string $field, string $code = 'bad_snapshot'): string
    {
        if (!is_string($v)) {
            throw new CwException($code, "{$field} must be one word: " . implode(', ', self::REASONS), 400, ['field' => $field]);
        }
        return in_array($v, self::REASONS, true) ? $v : 'other';
    }

    /**
     * An order never names itself: parent_ref (the third final review, b-L1, PR154) and replacement.of (CW-1147, RPL2; the final review C5) name
     * ANOTHER order of the store (without case, as the key compares). ONE check for the API and the bulk files, the dry run included
     * (OrderSnapshots::accept, SnapshotImport's pass): 400 bad_snapshot naming the field.
     *
     * @param array<string, mixed> $body the normalised body (parse())
     */
    public static function notItself(array $body, string $ref): void
    {
        if (strcasecmp((string) $body['parent_ref'], $ref) === 0) {
            throw self::bad('parent_ref', 'parent_ref must be another order');
        }
        if (($body['replacement']['of'] ?? null) !== null && strcasecmp((string) $body['replacement']['of'], $ref) === 0) {
            throw self::bad('replacement.of', 'replacement.of must be another order');
        }
    }

    /** sha256 of the normalised content without its version (and without any `ref` of a bulk line). */
    public static function hash(array $body): string
    {
        // (F3 #4: discounts_as_of is when the shop read the list, not its content: an identical resend read later is the same snapshot)
        unset($body['version'], $body['ref'], $body['discounts_as_of']);
        return hash('sha256', Idempotency::canonicalJson($body));
    }

    /**
     * A carrier's tracking number as CONTRACT.md change 5b says it (builder B, 20 Nov 2026): written as the carriers' invoices print it (spaces
     * and hyphens taken out, upper case) and kept only in one of the carriers' own shapes: Royal Mail XX123456789GB, DPD 10 or 14 digits,
     * Evri / Parcel2Go H + 15 letters or digits, UPS 1Z + 16. Anything else (a note typed by hand, a phone number, a name) is kept as null,
     * so no free text reaches CW (the Codex reviews of 92efa82 b12 and of 57d98ad).
     */
    public static function tracking(?string $t, string $carrier = '', bool $manual = false): ?string
    {
        if ($t === null) {
            return null;
        }
        $n = strtoupper((string) preg_replace('/[\s-]+/', '', $t));
        foreach (['/^[A-Z]{2}[0-9]{9}GB$/D', '/^H[A-Z0-9]{15}$/D', '/^1Z[A-Z0-9]{16}$/D'] as $shape) {
            if (preg_match($shape, $n) === 1) {
                return $n;
            }
        }
        // Digits alone are DPD's shape only on a DPD label the shop made (never on a parcel marked by hand, whose number a person typed: a
        // phone number has 10 or 11 digits; the Codex re-check of 37a2cf0, b12).
        if (preg_match('/^([0-9]{10}|[0-9]{14})$/D', $n) === 1 && strtolower(trim($carrier)) === 'dpd' && !$manual) {
            return $n;
        }
        return null;
    }

    /** The order ref of a path or a bulk line: the shop's order number with a proto copy's store prefix at most (ORDER_REF; 1-64 characters). */
    public static function orderRef(mixed $v, string $field = 'ref'): string
    {
        return self::ref($v, $field, self::ORDER_REF, self::ORDER_REF_WORDS);
    }

    /** What each id's refusal says it must be (400 bad_snapshot naming the field, as a bad code always was). */
    private const ORDER_REF_WORDS = "the shop's order number: digits, a proto copy's store prefix before them at most (1567469, proto1-1567469)";
    private const LINE_WORDS = "the shop's line number: digits, a proto copy's store prefix before them at most (8812345, proto1-8812345)";
    private const VARIANT_WORDS = "the shop's variant number: digits (40123)";
    private const PARENT_WORDS = "another order's number: digits from 1, a proto copy's store prefix before them at most (1567000, proto1-1567000), or null";
    private const CODE_WORDS = 'a code: letters, digits and : _ . - (at most 64)';

    private static function ref(mixed $v, string $field, string $shape = self::CODE, string $words = self::CODE_WORDS): string
    {
        if (is_int($v) && $v >= 0) {
            $v = (string) $v;
        }
        if (!is_string($v)) {
            throw self::bad($field, "{$field} must be a string or a whole number");
        }
        try {
            $v = Reservations::ref($v);
        } catch (CwException) {
            throw self::bad($field, "{$field} must be 1-64 printable characters");
        }
        if (preg_match(self::CODE, $v) !== 1 || preg_match($shape, $v) !== 1) {
            throw self::bad($field, "{$field} must be {$words}");
        }
        return $v;
    }

    /**
     * Whether a JSON body holds its lists as lists (`lines`, `parcels`) and its delivery as an object: decoded to PHP arrays, `{}` and `[]`
     * look alike, so `"lines": {}` would read as an order with no lines and take every line off it (the final review of 6d59eda, b-M;
     * PR101). 400 bad_snapshot naming the field.
     */
    public static function checkJsonShapes(string $json): void
    {
        try {
            $o = json_decode($json, false, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return; // the caller's own decode says what is wrong
        }
        if (!$o instanceof \stdClass) {
            return;
        }
        foreach (['lines', 'parcels', 'discounts'] as $k) { // CW-1204: discounts too ({} would read as an empty list)
            if (property_exists($o, $k) && !is_array($o->{$k})) {
                throw self::bad($k, "{$k} must be a list");
            }
        }
        if (property_exists($o, 'delivery') && $o->delivery !== null && !$o->delivery instanceof \stdClass) {
            throw self::bad('delivery', 'delivery must be an object or null');
        }
        // CW-1147 (RPL2): `replacement` is an object or null (a JSON list [] would decode like {})
        if (property_exists($o, 'replacement') && $o->replacement !== null && !$o->replacement instanceof \stdClass) {
            throw self::bad('replacement', 'replacement must be an object or null');
        }
        // The swap release (SW1): a line's `replaces` is a JSON list ({"0": "8812345"} would decode as one)
        if (property_exists($o, 'lines') && is_array($o->lines)) {
            foreach ($o->lines as $i => $l) {
                if ($l instanceof \stdClass && property_exists($l, 'replaces') && !is_array($l->replaces)) {
                    throw self::bad("lines[{$i}].replaces", "lines[{$i}].replaces must be a list of line ids");
                }
            }
        }
    }

    /** A word of $list (lower case, spaces as "_"), "" when there is none, else "other". */
    private static function word(string $v, array $list): string
    {
        $w = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(trim($v))), '_');
        if ($w === '') {
            return '';
        }
        return in_array($w, $list, true) ? $w : 'other';
    }

    /**
     * A delivery method or service name: the SERVICE_NAMES name it is (white space, a no-break space too, collapsed to one space and taken
     * off both ends, never another character such as a NUL; without case), else null (a text that is no UTF-8 too: the r14 Codex check).
     */
    public static function serviceName(mixed $v): ?string
    {
        if (!is_string($v)) {
            return null;
        }
        $key = strtolower(trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $v), ' '));
        foreach (self::SERVICE_NAMES as $name) {
            if (strtolower($name) === $key) {
                return $name;
            }
        }
        return null;
    }

    /**
     * The carriers' service codes CW keeps (the third final review, all three b/c-HIGH and a-HIGH5, PR154): DPD's and the in-store codes are
     * 1-3 digits (68, 72, 76, 11, 80, and "0" on a parcel marked by hand); Royal Mail's are exactly these Click & Drop codes (the 12 codes of
     * the 65,769 real parcels of 1 Oct - 19 Nov hold no other; the repository names no further Royal Mail code). Anything else is "" (never a
     * refusal): a name ("Jane.Smith"), a postcode ("SW1A1AA") or a word ("jane") a connector mapped into the field is never stored.
     */
    public const ROYAL_MAIL_CODES = ['TPL48HV', 'TPM24HV', 'SD1', 'TSS', 'TRN24', 'OTC'];

    /** A carrier's service code: 1-3 digits or exactly one of ROYAL_MAIL_CODES, else "". */
    public static function serviceCode(?string $v): string
    {
        return $v !== null && (preg_match('/^[0-9]{1,3}$/D', $v) === 1 || in_array($v, self::ROYAL_MAIL_CODES, true)) ? $v : '';
    }

    /** An id of digits (a shipping method's number), else null. */
    private static function digits(?string $v): ?string
    {
        return $v !== null && preg_match('/^[0-9]{1,9}$/D', $v) === 1 ? $v : null;
    }

    /** The order number in its shape (ORDER_NO), else "". */
    private static function orderNo(?string $v): string
    {
        return $v !== null && preg_match(self::ORDER_NO, $v) === 1 ? $v : '';
    }

    private static function pence(mixed $v, string $field, bool $signed = false): int
    {
        $min = $signed ? -ProfitMath::MAX_PENCE : 0;
        if (!is_int($v) || $v < $min || $v > ProfitMath::MAX_PENCE) {
            throw self::bad($field, "{$field} must be whole pence from {$min} to " . ProfitMath::MAX_PENCE);
        }
        return $v;
    }

    private static function flag(mixed $v, string $field): bool
    {
        if (!is_bool($v)) {
            throw self::bad($field, "{$field} must be true or false");
        }
        return $v;
    }

    /** A short text (null => null); with $ids a whole number is taken as its digits. No control characters. */
    private static function optText(mixed $v, string $field, int $max, bool $ids = false): ?string
    {
        if ($v === null) {
            return null;
        }
        if ($ids && is_int($v)) {
            $v = (string) $v;
        }
        if (!is_string($v) || mb_strlen($v) > $max || preg_match('/[\x00-\x1f\x7f]/', $v) === 1) {
            throw self::bad($field, "{$field} must be a text of at most {$max} characters");
        }
        return trim($v);
    }

    /** A UTC time ("Y-m-d H:i:s.u") from an ISO-8601 one, or null; never more than MAX_AHEAD_SEC after CW's clock, never before 2000. */
    private static function time(mixed $v, string $field, \DateTimeImmutable $now, bool $nullable): ?string
    {
        if ($v === null && $nullable) {
            return null;
        }
        // With its zone (Z or an offset): a time without one is never taken as UTC (a London time would move a sale to the next day: the
        // final review of 6d59eda, b-LOW).
        if (!is_string($v) || preg_match('/(Z|[+-][0-9]{2}:?[0-9]{2})$/D', $v) !== 1) {
            throw self::bad($field, "{$field} must be an ISO-8601 time with its zone");
        }
        try {
            $t = Clock::parse($v, $field);
        } catch (CwException) {
            throw self::bad($field, "{$field} must be an ISO-8601 time with its zone");
        }
        if ((int) $t->format('Y') < 2000 || Clock::diff($now, $t) > self::MAX_AHEAD_SEC) {
            throw self::bad($field, "{$field} must be a real time, not in the future");
        }
        return Clock::db($t);
    }

    private static function bad(string $field, string $message): CwException
    {
        return new CwException('bad_snapshot', $message, 400, ['field' => $field]);
    }
}
