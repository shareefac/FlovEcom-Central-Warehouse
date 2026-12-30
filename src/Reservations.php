<?php

declare(strict_types=1);

namespace CW;

use CW\Mapping\DecisionService;
use DateTimeImmutable;

/**
 * The reservation state machine on (channel, order_ref) (plan §3, §4, §8.1).
 *
 *   reserve   new -> held (201) | refused (409, per-line available); held + same lines -> TTL
 *             extended (200, with the same per-line payload as 201); held + other lines -> 422;
 *             released/expired -> new attempt (attempt+1) or 409; tombstone -> 409 (no hold);
 *             committed -> 200 already_paid.
 *   commit    held -> allocated; also without a hold (outage, late or resurrected payments):
 *             creates/revives the reservation and snapshots today's links. Never refused;
 *             a strict/stopped item pushed below zero -> oversell_event. Body lines win.
 *   release   held -> released; stale attempt ignored; committed -> 409 use_cancel;
 *             unknown ref -> released tombstone.
 *   cancel    allocated (or held) -> cancelled; restockable=false on an allocated unit: under the setting
 *             stock.cancel_not_restockable = write_off (the owner's rule, CW-1180, NR1-NR3) ONE write-off of the
 *             unit at its warehouse at the item's average cost, no VERIFY move, no recount; under `verify` (the
 *             way before, D37) the units move to VERIFY and a recount opens.
 *   ship      allocated -> shipped: allocated -u, on_hand -u; dispatched at/before the last
 *             count's counted_at: allocated -u only ("pre_count"); within ±10 min: count review.
 *   unship    shipped -> allocated: allocated +u, on_hand +u; a reset at/before the last
 *             count's counted_at: allocated +u only ("pre_count"); within ±10 min: count review.
 *   return    shipped -> returned: on_hand +u, once per unit (an orders_only shop's: against the item's counts, returnOrdersOnly()).
 *   uncancel  cancelled -> allocated (D46): allocated +u under the unit's snapshot; a unit its last
 *             cancel parked in VERIFY and nobody has touched since comes back with the paired
 *             movement (availability unchanged); one a person already dealt with is allocated and
 *             a count review opened; a unit its last cancel wrote off comes back with that write-off
 *             taken back (NR4: availability unchanged), unless its item was counted at its warehouse
 *             since (allocated and a count review, NR5); a strict/stopped item left below zero ->
 *             oversell_event.
 *             ship / unship / return / uncancel need a committed order; before the commit they
 *             throw 409 not_committed, which is not stored (the site retries the same key).
 *   expire    held past expires_at -> expired (cron; no idempotency key needed).
 *
 * Line kinds (§2.3): unlinked lines (listing not mapped/quarantined) are recorded with
 * sku NULL and move no bucket; a line for a LANDING PAGE (status landing, docs/decisions.md LP7) is such a line too, and is also
 * written to the website-bug list (landing_order, flagLandingLines()) in the same transaction: a website bug, never a stock event; linked lines move buckets whatever the policy; only when the
 * channel is `live` does CW refuse: strict when short, stopped items and quarantined listings
 * always (D31). One reservation_unit row per sold unit snapshots listing, sku, u and warehouse,
 * so every later reversal uses the link as it was at sale time.
 *
 * Every public operation is idempotent through Idempotency (same key -> same stored result).
 *
 * Caller-reported times (dispatched_at, a reset's `at`, T0) must be plausible (R5): at most
 * Clock::MAX_AHEAD_SEC ahead of CW's clock and at most EVENT_MAX_AGE_SEC old; a reset must be
 * later than the dispatch it reverses. An order has at most MAX_ORDER_UNITS units (R15).
 */
final class Reservations
{
    public const ORIGINS = ['reserved', 'unreserved', 'opening'];
    public const MAX_LINES = 500;
    /** Units per opening_orders call (D40). */
    public const MAX_UNITS = 20_000;
    /**
     * Units per order (reserve, commit, one opening order) and per unit operation (R15). Checked
     * before any lock: every unit is one row, one UPDATE and one ledger row under the item's
     * balance lock, so an unbounded order would hold that item for every other site.
     */
    public const MAX_ORDER_UNITS = 1_000;
    /** Oldest dispatch / reset time accepted (R5): the connector's nightly backstop looks back 30 days. */
    public const EVENT_MAX_AGE_SEC = 90 * 86_400;
    /** attempt is INT UNSIGNED. */
    public const MAX_ATTEMPT = 4_294_967_295;
    private const ER_DUP_ENTRY = 1062;
    /**
     * CW-1180 (0081; docs/decisions.md NR1): what a not-restockable cancel of a paid unit does, a setting on the Settings page: `write_off`
     * (the owner's rule, seeded: the unit leaves stock at once at its cost) or `verify` (the way before, D37: parked in VERIFY for a recount).
     */
    public const NOT_RESTOCKABLE_SETTING = 'stock.cancel_not_restockable';
    public const NOT_RESTOCKABLE_MODES = ['write_off', 'verify'];
    /** What CW does while the setting is missing (a release running a moment before 0081) or holds anything else: the way before (NR1). */
    public const NOT_RESTOCKABLE_FALLBACK = 'verify';
    /** The ledger note of a cancel's write-off (NR2; the same words as the VERIFY move of the way before) and of its take-back (NR4). */
    public const NOTE_NOT_RESTOCKABLE = 'cancel_not_restockable';
    public const NOTE_WRITE_OFF_BACK = 'uncancel_from_write_off';
    /**
     * CW-1180 NR10 (the lead, 25 Nov 2026: no connector release): the per-unit `outcome`, an ADDITIVE field beside `result`, of the write-off
     * way. `result` stays one the shops' connectors know (cancelled; uncancelled; uncancelled_after_verify: "a person should look"), so they
     * never log an anomaly or raise a false alert; `outcome` says what CW did. The way before (VERIFY) answers as it always did: no outcome.
     */
    public const OUTCOME_WRITTEN_OFF = 'written_off';
    public const OUTCOME_TAKEN_BACK = 'write_off_taken_back';
    public const OUTCOME_AFTER_WRITE_OFF = 'after_write_off';
    /**
     * The swap release (0093; docs/decisions.md SW13-SW20): what a cancel's `reason` not_on_shelf does, a setting on the Settings page: `on` (the
     * owner's rule, seeded: judged from CW's own figures before the cancel) or `off` (the reason is only noted on the movement). Missing or
     * anything else: `off`, exactly the way before.
     */
    public const REASON_RULE_SETTING = 'stock.cancel_reason_rule';
    public const REASON_RULE_MODES = ['on', 'off'];
    public const REASON_RULE_FALLBACK = 'off';
    /**
     * SW14: the per-unit outcome of a not_on_shelf cancel of a paid unit whose stock is on its way (incoming above 0, or nothing on the shelf):
     * only freed, as a restockable cancel (result `cancelled`: a result the shops' connectors know, NR10's rule).
     */
    public const OUTCOME_ON_ITS_WAY = 'on_its_way';
    /** SW15: the Count today mark's count_review source (one open per warehouse and item: its dedupe key notOnShelfKey()). */
    public const REVIEW_NOT_ON_SHELF = 'not_on_shelf';
    /**
     * SW16: the note of a cancel's own allocated row when the store sent a reason: `reason_<word>`; under the rule, a not_on_shelf unit judged on
     * its way or to be counted says so. Stock > Movements shows them in words (Ui\Words::LEDGER_NOTE).
     */
    public const NOTE_ON_ITS_WAY = 'not_on_shelf_on_its_way';
    public const NOTE_TO_COUNT = 'not_on_shelf_count';
    /** CW-1145 (HY9): the oversell kind of a short commit of an orders_only shop (oversell_event.kind is a VARCHAR: no schema change). */
    public const PAID_IMPORT = 'paid_import';
    /** HY4: why an orders_only commit could not record a unit (the per-unit `reason` of `not_linked`; the staff exception's reason). */
    public const NOT_LINKED_REASONS = ['unknown_item', 'own_item'];
    /** HY10: the count reviews an orders_only shop's dispatches open (the Count differences list shows them, accept only). */
    public const REVIEW_RETURN = 'orders_only_return';
    public const REVIEW_LATE = 'orders_only_late';
    /** CW-1327 (RW1): goods of a sent order came back and the item's figure may have them already: count the item (accept only). */
    public const REVIEW_BACK = 'orders_only_back';
    /** The note of these shops' dispatches and returns that names the parcel; another one is not compared (returnOrdersOnly()). */
    private const PARCEL_NOTE = '/^wp:[0-9]{1,10}$/D';
    /** RW1: this `count` row (alias l) was taken back: its sheet line, or its whole sheet; or it is the copy that a cancelled sheet booked. */
    private const COUNT_PUT_BACK = 'EXISTS (SELECT 1 FROM document d LEFT JOIN count_sheet_line c ON c.document_id = d.id AND c.sku_id = l.sku_id '
        . "WHERE d.id = l.document_id AND (d.status = 'reversed' OR d.reverses_id IS NOT NULL OR c.reversal_document_id IS NOT NULL))";
    /** HY4: the most count rows the read route lists per item (newest last). */
    public const UNITS_COUNTS_MAX = 100;

    private readonly Stock $stock;
    private readonly Idempotency $idem;
    /** @var \Closure(): DateTimeImmutable */
    private readonly \Closure $clock;

    /** @param (\Closure(): DateTimeImmutable)|null $clock */
    public function __construct(private readonly Db $db, ?Stock $stock = null, ?\Closure $clock = null)
    {
        $this->stock = $stock ?? new Stock($db);
        $this->idem = new Idempotency($db);
        $this->clock = $clock ?? static fn (): DateTimeImmutable => Clock::now();
    }

    // ==========================================================================================
    // reserve
    // ==========================================================================================

    /** @param list<array{variant_id: string|int, qty?: int, unit_ids: list<string|int>}> $lines */
    public function reserve(Caller $caller, string $orderRef, array $lines, string $idemKey): OpResult
    {
        $ch = $this->channel($caller);
        self::refuseOrdersOnly($ch, 'reserve');
        $orderRef = self::ref($orderRef);
        $norm = self::normaliseLines($lines);
        $this->ensureListings($ch['id'], array_column($norm, 'variant_id'));
        return $this->idem->run(
            $caller, $idemKey, 'reservation.reserve', '/v1/reservations', ['order_ref' => $orderRef, 'lines' => $norm],
            'reservation', $orderRef,
            fn (Db $db): OpResult => $this->doReserve($caller, $ch, $orderRef, $norm, $idemKey),
        );
    }

    /**
     * @param array{id: int, code: string, mode: string, ttl: int, warehouse_id: int} $ch
     * @param list<array{variant_id: string, qty: int, unit_ids: list<string>}> $lines
     */
    private function doReserve(Caller $caller, array $ch, string $orderRef, array $lines, string $idemKey): OpResult
    {
        $ch = $this->lockedChannel($ch);
        $hash = self::linesHash($lines);
        $res = $this->lockReservation($ch['id'], $orderRef);
        $base = ['order_ref' => $orderRef];
        if ($res !== null) {
            if ($res['status'] === 'committed') {
                return OpResult::of(200, $base + ['result' => 'already_paid', 'status' => 'committed', 'attempt' => $res['attempt'], 'revision' => $res['revision'], 'expires_at' => null]);
            }
            if ($res['status'] === 'held') {
                if ($res['lines_hash'] !== null && hash_equals($res['lines_hash'], $hash)) {
                    $expires = $this->expiry($ch);
                    // CW-1193 (RV1): an extension is a change of the hold: its revision moves (a release decided before it is refused, RV3)
                    $this->db->exec('UPDATE reservation SET expires_at = ?, revision = revision + 1 WHERE id = ?', [Clock::db($expires), $res['id']]);
                    return OpResult::of(200, $base + ['result' => 'extended', 'status' => 'held', 'attempt' => $res['attempt'], 'revision' => $res['revision'] + 1,
                        'expires_at' => Clock::iso(Clock::db($expires)), 'lines' => $this->heldViews($res['id'], $lines, $ch)]);
                }
                return OpResult::of(422, $base + ['error' => 'lines_changed', 'status' => 'held', 'attempt' => $res['attempt'], 'revision' => $res['revision'],
                    'expires_at' => self::holdExpiry($res), 'message' => 'the order is held with other lines; release it first']);
            }
            if ($res['is_tombstone']) {
                // A release arrived before this reserve (the site rolled the order back): no hold.
                return OpResult::of(409, $base + ['error' => 'released', 'result' => 'tombstone', 'status' => $res['status'], 'revision' => $res['revision'], 'expires_at' => null]);
            }
        }

        // A new order, or a fresh attempt on a released/expired one.
        $existing = $res === null ? [] : $this->unitsOf($res['id']);
        $conflict = $this->unitConflicts($ch['id'], $res['id'] ?? null, $lines);
        if ($conflict !== null) {
            // R2 + final review #15: a reserve answer says the order's reservation's revision and the hold's expiry (explicit null: none)
            return OpResult::of($conflict->status, $conflict->body + ['revision' => $res['revision'] ?? null, 'expires_at' => $res === null ? null : self::holdExpiry($res)]);
        }
        $snap = $this->listings($ch['id'], array_column($lines, 'variant_id'));
        $wh = $ch['warehouse_id'];
        $pairs = [];
        foreach ($snap as $l) {
            if ($l['sku_id'] !== null) {
                $pairs[] = [$wh, $l['sku_id']];
            }
        }
        $this->stock->lock($pairs);
        $skus = $this->lockSkus(array_column($pairs, 1));
        // CW-1279 (B2; PLAN s6.3, Codex #3): the shown bond's units on top, read AFTER the balance locks (a bond record holds this balance too)
        $shown = $this->shownOnHand($ch, $wh, array_column($pairs, 1));

        $need = [];
        foreach ($lines as $line) {
            $l = $snap[$line['variant_id']];
            if ($l['sku_id'] !== null) {
                $need[$l['sku_id']] = ($need[$l['sku_id']] ?? 0) + $line['qty'] * $l['u'];
            }
        }
        $refusable = $ch['mode'] === 'live';
        $views = [];
        $reasons = [];
        foreach ($lines as $line) {
            $l = $snap[$line['variant_id']];
            $v = ['variant_id' => $line['variant_id'], 'qty' => $line['qty'], 'units_per_item' => $l['u']];
            if ($l['sku_id'] === null) {
                $views[] = $v + ['kind' => 'unlinked', 'result' => 'unlinked', 'sku_code' => null, 'available' => null];
                continue;
            }
            $sku = $l['sku_id'];
            $policy = $skus[$sku]['policy'];
            $avail = $this->stock->available($wh, $sku) + ($shown[$sku] ?? 0);
            $problem = null;
            if ($refusable) {
                // A legacy line is never refused (§2.3), even on a quarantined listing (R8).
                if ($l['status'] === 'quarantined' && $policy !== 'legacy') {
                    $problem = 'quarantined';
                } elseif ($policy === 'stopped') {
                    $problem = 'stopped';
                } elseif ($policy === 'strict' && $need[$sku] > $avail) {
                    $problem = 'short';
                }
            }
            if ($problem !== null) {
                $reasons[$problem] = true;
            }
            $views[] = $v + ['kind' => $policy, 'result' => $problem ?? 'ok', 'sku_code' => $skus[$sku]['code'],
                'quarantined' => $l['status'] === 'quarantined', 'available' => self::listingUnits($avail, $l['u'])];
        }
        if ($reasons !== []) {
            return OpResult::of(409, $base + ['error' => 'refused', 'reasons' => array_keys($reasons),
                'status' => $res['status'] ?? 'none', 'revision' => $res['revision'] ?? null, 'expires_at' => $res === null ? null : self::holdExpiry($res), 'lines' => $views]);
        }

        $expires = $this->expiry($ch);
        if ($res === null) {
            $attempt = 1;
            $revision = 1;
            $resId = $this->insertReservation($ch['id'], $orderRef, 'held', 1, $hash, 'reserved', Clock::db($expires), null);
        } else {
            $attempt = $res['attempt'] + 1;
            $revision = $res['revision'] + 1;
            $resId = $res['id'];
            $this->db->exec(
                "UPDATE reservation SET status = 'held', attempt = ?, lines_hash = ?, expires_at = ?, revision = revision + 1 WHERE id = ?",
                [$attempt, $hash, Clock::db($expires), $resId],
            );
        }
        foreach ($lines as $line) {
            $l = $snap[$line['variant_id']];
            foreach ($line['unit_ids'] as $unitId) {
                $this->writeUnit($ch['id'], $unitId, $resId, $l, $wh, 'held', isset($existing[$unitId]));
                if ($l['sku_id'] !== null) {
                    $this->stock->apply($wh, $l['sku_id'], 'held', $l['u'],
                        $this->move('reserve', $caller, $orderRef, $unitId, $idemKey));
                }
            }
        }
        $this->stock->flush();
        $this->flagLandingLines($ch['id'], $orderRef, $resId, $lines, 'reserve');
        foreach ($views as $i => $v) {
            if ($v['kind'] !== 'unlinked') {
                $l = $snap[$v['variant_id']];
                $views[$i]['available'] = self::listingUnits($this->stock->available($wh, (int) $l['sku_id']) + ($shown[(int) $l['sku_id']] ?? 0), $l['u']);
                $views[$i]['result'] = 'held';
            }
        }
        return OpResult::of(201, $base + ['result' => 'held', 'status' => 'held', 'attempt' => $attempt, 'revision' => $revision,
            'expires_at' => Clock::iso(Clock::db($expires)), 'lines' => $views]);
    }

    /**
     * The per-line payload of an extended hold (A17): the keys of a fresh hold's lines, in the same
     * order. Item, u and warehouse are the units' snapshot (what the hold sits on); kind (policy),
     * code, quarantined and available are read as they are now, without locks: an extension moves
     * no bucket, and READ COMMITTED reads the latest committed balance. CW-1279 (B2; Codex #3): available
     * is the shops' figure, the unit's warehouse plus the warehouses $channelId shows (the bond while the
     * switch is on), summed in ONE statement per warehouse (one moment: a take-out in between is never
     * counted twice or not at all).
     *
     * @param list<array{variant_id: string, qty: int, unit_ids: list<string>}> $lines
     * @param array{id: int, warehouse_id: int} $ch the channel as lockedChannel() read it
     * @return list<array<string, mixed>>
     */
    private function heldViews(int $reservationId, array $lines, array $ch): array
    {
        $units = [];
        foreach ($this->unitsOf($reservationId) as $id => $u) {
            // unit_id compares with the column's _ai_ci collation; ids are printable ASCII.
            $units[strtolower((string) $id)] = $u;
        }
        $first = [];
        $skuIds = [];
        $listingIds = [];
        $balances = [];
        foreach ($lines as $i => $line) {
            $u = $units[strtolower($line['unit_ids'][0])] ?? null;
            if ($u === null) {
                throw new \LogicException("held reservation {$reservationId} lacks unit {$line['unit_ids'][0]} of its own lines");
            }
            $first[$i] = $u;
            if ($u['sku_id'] !== null) {
                $skuIds[$u['sku_id']] = true;
                $listingIds[$u['listing_id']] = true;
                $balances[Stock::key($u['warehouse_id'], $u['sku_id'])] = [$u['warehouse_id'], $u['sku_id']];
            }
        }
        $skus = [];
        foreach (array_chunk(array_keys($skuIds), 1000) as $chunk) {
            foreach ($this->db->all('SELECT id, code, sell_policy FROM sku WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')', $chunk) as $r) {
                $skus[(int) $r['id']] = ['code' => (string) $r['code'], 'policy' => (string) $r['sell_policy']];
            }
        }
        $status = [];
        foreach (array_chunk(array_keys($listingIds), 1000) as $chunk) {
            foreach ($this->db->all('SELECT id, status FROM channel_listing WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')', $chunk) as $r) {
                $status[(int) $r['id']] = (string) $r['status'];
            }
        }
        $byWarehouse = [];
        foreach ($balances as [$wh, $sku]) {
            $byWarehouse[$wh][] = $sku;
        }
        // CW-1279 (B2; Codex #3): the warehouses the channel shows on top (the bond while the switch is on), summed into each balance's figure in
        // ONE statement (READ COMMITTED: one moment), so a take-out committing in between is never counted twice or not at all. Fix round 2 (#1,
        // docs/decisions.md BW60): only on the balances of the warehouse the channel sells from now (read under its lock, lockedChannel()): a hold
        // made elsewhere before a channel's move keeps that warehouse's own figure.
        $shown = Availability::shownWarehouses($this->db, (int) $ch['id']);
        $avail = [];
        foreach ($byWarehouse as $wh => $whSkus) {
            $set = (int) $wh === (int) $ch['warehouse_id'] ? array_values(array_unique([(int) $wh, ...$shown])) : [(int) $wh];
            foreach (array_chunk($whSkus, 1000) as $chunk) {
                foreach ($this->db->all(
                    'SELECT sku_id, SUM(on_hand + incoming - allocated - held) AS available FROM stock_balance WHERE warehouse_id IN ('
                    . implode(',', array_fill(0, count($set), '?')) . ') AND sku_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') GROUP BY sku_id',
                    [...$set, ...$chunk],
                ) as $r) {
                    $avail[Stock::key((int) $wh, (int) $r['sku_id'])] = (int) $r['available'];
                }
            }
        }
        $views = [];
        foreach ($lines as $i => $line) {
            $u = $first[$i];
            $v = ['variant_id' => $line['variant_id'], 'qty' => $line['qty'], 'units_per_item' => $u['u']];
            if ($u['sku_id'] === null) {
                $views[] = $v + ['kind' => 'unlinked', 'result' => 'unlinked', 'sku_code' => null, 'available' => null];
                continue;
            }
            $sku = $skus[$u['sku_id']] ?? throw new \LogicException("unit {$u['unit_id']} names item {$u['sku_id']}, which does not exist");
            $views[] = $v + ['kind' => $sku['policy'], 'result' => 'held', 'sku_code' => $sku['code'],
                'quarantined' => ($status[$u['listing_id']] ?? null) === 'quarantined',
                'available' => self::listingUnits($avail[Stock::key($u['warehouse_id'], $u['sku_id'])] ?? 0, $u['u'])];
        }
        return $views;
    }

    // ==========================================================================================
    // commit
    // ==========================================================================================

    /** @param list<array{variant_id: string|int, qty?: int, unit_ids: list<string|int>}> $lines */
    public function commit(Caller $caller, string $orderRef, array $lines, string $origin, string $idemKey): OpResult
    {
        $ch = $this->channel($caller);
        $orderRef = self::ref($orderRef);
        $norm = self::normaliseLines($lines);
        self::checkOrigin($origin);
        if ($ch['kind'] === ChannelKind::ORDERS_ONLY) {
            return $this->commitOrdersOnly($caller, $ch, $orderRef, $norm, $origin, $idemKey);
        }
        $this->ensureListings($ch['id'], array_column($norm, 'variant_id'));
        return $this->idem->run(
            $caller, $idemKey, 'reservation.commit', '/v1/reservations/' . $orderRef . '/commit',
            ['order_ref' => $orderRef, 'lines' => $norm, 'origin' => $origin], 'reservation', $orderRef,
            function (Db $db) use ($caller, $ch, $orderRef, $norm, $origin, $idemKey): OpResult {
                $ch = $this->lockedChannel($ch);
                $res = $this->lockReservation($ch['id'], $orderRef);
                if ($res !== null && $res['status'] === 'committed') {
                    return OpResult::of(200, ['order_ref' => $orderRef, 'result' => 'already_committed', 'status' => 'committed',
                        'attempt' => $res['attempt'], 'origin' => $res['origin']]);
                }
                $plan = $this->planCommit($ch, $res, $norm);
                if ($plan instanceof OpResult) {
                    return $plan;
                }
                $this->stock->lock($plan['pairs']);
                $skus = $this->lockSkus(array_column($plan['pairs'], 1));
                return $this->applyCommit($caller, $ch, $orderRef, $res, $norm, $origin, $plan, $skus, $idemKey);
            },
        );
    }

    /**
     * CW-1145 (0089; docs/decisions.md HY3-HY5, HY9): the commit of an orders_only shop (Hayati Vapes). Its lines name CW ITEM CODES
     * (`variant_id` = sku.code), 1 unit each, paid and never held before (origin `unreserved`, refused otherwise: 400 bad_origin). CW links
     * each code itself, PER UNIT, in the commit's transaction (DecisionService::linkOrdersOnly: listing external_variant_id = the code,
     * units_per_item 1, status mapped, map_version + 1, audited):
     *   - a code whose item was MERGED is followed to the kept item (merged_into_sku_id chain): the listing links the kept item and the
     *     unit answers `alias_of` (the code asked), `sku_code` the kept item's: the stock moves where the 3 shops read it;
     *   - a code with no item (unknown_item) or whose item is a shop's own item (own_item, CW-1153 ItemOwners) is NOT recorded: no
     *     listing, no unit, no bucket moves (an unlinked unit can never exist on this channel), the unit answers `not_linked` with the
     *     reason, and a staff exception is opened or refreshed (orders_only_exception: code, order ref, units, why, since when); the other
     *     units of the call are recorded as normal. A later commit that links the code closes its open exceptions (HY5).
     * Every recorded unit is allocated without a hold (`no_hold`); a short strict/stopped item gets the oversell kind `paid_import`.
     * The answer is a commit's, plus `units`: [{unit_id, result: allocated | not_linked, sku_code, units_per_item, alias_of?, reason?}]
     * in unit id order. No unit linked: nothing is written but the exceptions (no reservation): result `not_linked`, status `none`.
     *
     * Lock order (as a link decision, M4): the idempotency claim -> the reservation row -> the channel's listing rows of these codes (X,
     * DecisionService) -> the items (FOR SHARE, the codes and their merge chains) -> balances -> items (FOR SHARE, lockSkus) -> the
     * exception rows (as a cancel takes them, after its balances) -> item value clocks -> feed clock.
     *
     * @param array{id: int, code: string, mode: string, ttl: int, warehouse_id: int, kind: string} $ch
     * @param list<array{variant_id: string, qty: int, unit_ids: list<string>}> $lines
     */
    private function commitOrdersOnly(Caller $caller, array $ch, string $orderRef, array $lines, string $origin, string $idemKey): OpResult
    {
        if ($origin !== 'unreserved') {
            throw new CwException('bad_origin', 'an orders_only shop commits paid orders it never held: origin must be unreserved', 400, ['field' => 'origin']);
        }
        return $this->idem->run(
            $caller, $idemKey, 'reservation.commit', '/v1/reservations/' . $orderRef . '/commit',
            ['order_ref' => $orderRef, 'lines' => $lines, 'origin' => $origin], 'reservation', $orderRef,
            function (Db $db) use ($caller, $ch, $orderRef, $lines, $origin, $idemKey): OpResult {
                $ch = $this->lockedChannel($ch);
                $res = $this->lockReservation($ch['id'], $orderRef);
                if ($res !== null && $res['status'] === 'committed') {
                    return OpResult::of(200, ['order_ref' => $orderRef, 'result' => 'already_committed', 'status' => 'committed',
                        'attempt' => $res['attempt'], 'origin' => $res['origin']]);
                }
                $links = DecisionService::linkOrdersOnly($db, $caller, $ch['id'], array_values(array_unique(array_column($lines, 'variant_id'))),
                    fn (array $codes): array => $this->resolveOrdersOnlyCodes($codes), $idemKey);
                $now = Clock::db($this->now());
                $linked = [];
                $units = [];
                $refused = [];
                foreach ($lines as $line) {
                    $l = $links[mb_strtolower($line['variant_id'])];
                    foreach ($line['unit_ids'] as $unitId) {
                        $units[$unitId] = $l['sku_id'] === null
                            ? ['unit_id' => $unitId, 'result' => 'not_linked', 'sku_code' => null, 'units_per_item' => null, 'reason' => $l['reason']]
                            : ['unit_id' => $unitId, 'result' => 'allocated', 'sku_code' => $l['sku_code'], 'units_per_item' => 1]
                                + ($l['alias_of'] === null ? [] : ['alias_of' => $l['alias_of']]);
                    }
                    if ($l['sku_id'] === null) {
                        $refused[$l['code']] = ['reason' => $l['reason'], 'units' => ($refused[$l['code']]['units'] ?? 0) + $line['qty']];
                    } else {
                        $linked[] = $line;
                    }
                }
                ksort($units, SORT_STRING);
                if ($linked === []) {
                    $this->recordOrdersOnlyExceptions($ch['id'], $orderRef, $refused, $links, $now);
                    return OpResult::of(200, ['order_ref' => $orderRef, 'result' => 'not_linked', 'status' => $res['status'] ?? 'none',
                        'origin' => $origin, 'oversell' => [], 'units' => array_values($units)]);
                }
                $plan = $this->planCommit($ch, $res, $linked);
                if ($plan instanceof OpResult) {
                    return $plan;
                }
                $this->stock->lock($plan['pairs']);
                $skus = $this->lockSkus(array_column($plan['pairs'], 1));
                $r = $this->applyCommit($caller, $ch, $orderRef, $res, $linked, $origin, $plan, $skus, $idemKey, false);
                // the exception rows after the balances, as a cancel writes them (unitOperation): one lock order; then the clocks and the feed
                $this->recordOrdersOnlyExceptions($ch['id'], $orderRef, $refused, $links, $now);
                $this->stock->flush();
                return OpResult::of($r->status, $r->body + ['units' => array_values($units)]);
            },
        );
    }

    /**
     * HY4: what each CW item code of an orders_only commit is, read FOR SHARE after the listing rows (OrdersOnlyCodes, the rule the read-only
     * check shares): the kept item of a merged code, or unknown_item / own_item.
     *
     * @param list<string> $codes
     * @return array<string, array{sku_id: ?int, sku_code: ?string, alias_of: ?string, reason: ?string}>
     */
    private function resolveOrdersOnlyCodes(array $codes): array
    {
        return OrdersOnlyCodes::resolve($this->db, $codes, true);
    }

    /**
     * HY5: opens a staff exception per code this commit could not record, or refreshes the OPEN one of the same ORDER and code (A3: the
     * connector retries an unlinkable code under the refused ref or a new one; either refreshes that row: the latest ref, units and reason,
     * last seen, seen + 1; a closed exception never reopens, a new problem opens a new row: the unique key holds open rows only), and closes
     * every open exception of the codes it linked (`linked`: the item links now, the connector's later commit recorded it). In the commit's
     * transaction.
     *
     * @param array<string, array{reason: string, units: int}> $refused code => why, units
     * @param array<string, array{code: string, sku_id: ?int}> $links
     */
    private function recordOrdersOnlyExceptions(int $channelId, string $orderRef, array $refused, array $links, string $now): void
    {
        ksort($refused, SORT_STRING);
        foreach ($refused as $code => $r) {
            $this->db->exec(
                'INSERT INTO orders_only_exception (channel_id, order_key, order_ref, item_code, reason, units, first_seen_at, last_seen_at) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?) AS n ON DUPLICATE KEY UPDATE order_ref = n.order_ref, reason = n.reason, units = n.units, '
                . 'last_seen_at = n.last_seen_at, seen = orders_only_exception.seen + 1',
                [$channelId, self::orderKey($orderRef), $orderRef, mb_substr((string) $code, 0, 64), $r['reason'], $r['units'], $now, $now],
            );
        }
        $done = [];
        foreach ($links as $l) {
            if ($l['sku_id'] !== null) {
                $done[$l['code']] = true;
            }
        }
        foreach (array_keys($done) as $code) {
            $this->db->exec("UPDATE orders_only_exception SET status = 'closed', closed_at = ?, closed_how = 'linked', closed_note = ? "
                . "WHERE channel_id = ? AND item_code = ? AND status = 'open'", [$now, mb_substr('linked by ' . $orderRef, 0, 191), $channelId, (string) $code]);
        }
    }

    /**
     * HY5: after a cancel (or an undo) on an orders_only shop, when NO unit of the ref's ORDER is held, allocated, shipped or returned any
     * more (every one cancelled), the order's open exceptions close by themselves (`cancelled`): their units no longer need a link. The order
     * of a ref is the ref up to its last dot (W<woo id>.<seq> -> W<woo id>, PLAN 6.4); a ref without a dot is its own order. An order whose
     * only lines were codes CW could not link sends no cancel (CW holds nothing of it): its exceptions close when the code links or by hand.
     * In the operation's transaction, after its balances and before the feed (one lock order with the commit).
     */
    private function closeCancelledOrderExceptions(int $channelId, string $orderRef, string $idemKey): void
    {
        $order = self::orderKey($orderRef);
        $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $order) . '.%';
        $live = (int) $this->db->value("SELECT COUNT(*) FROM reservation_unit u JOIN reservation r ON r.id = u.reservation_id WHERE r.channel_id = ? "
            . "AND (r.order_ref = ? OR r.order_ref LIKE ?) AND u.state IN ('held', 'allocated', 'shipped', 'returned')", [$channelId, $order, $like]);
        if ($live > 0) {
            return;
        }
        $this->db->exec("UPDATE orders_only_exception SET status = 'closed', closed_at = ?, closed_how = 'cancelled', closed_note = ? "
            . "WHERE channel_id = ? AND order_key = ? AND status = 'open'", [Clock::db($this->now()), mb_substr("order cancelled ({$orderRef})", 0, 191), $channelId, $order]);
    }

    /** HY5: the ORDER of a ref: the ref up to its last dot (W<woo id>.<seq> -> W<woo id>, PLAN 6.4); a ref without a dot is its own order. */
    public static function orderKey(string $orderRef): string
    {
        $dot = strrpos($orderRef, '.');
        return $dot === false || $dot === 0 ? $orderRef : substr($orderRef, 0, $dot);
    }

    /**
     * Works out what a commit does to each unit, before any balance is locked.
     *
     * @param array{id: int, code: string, mode: string, ttl: int, warehouse_id: int} $ch
     * @param array{id: int, status: string, attempt: int, lines_hash: ?string, origin: string, is_tombstone: bool, expires_at: ?string}|null $res
     * @param list<array{variant_id: string, qty: int, unit_ids: list<string>}> $lines
     * @return OpResult|array{actions: list<array<string, mixed>>, pairs: list<array{0: int, 1: int}>, differs: bool,
     *         released: list<string>, fresh: list<string>}
     */
    private function planCommit(array $ch, ?array $res, array $lines): OpResult|array
    {
        $conflict = $this->unitConflicts($ch['id'], $res['id'] ?? null, $lines);
        if ($conflict !== null) {
            return $conflict;
        }
        $existing = $res === null ? [] : $this->unitsOf($res['id']);
        $snap = $this->listings($ch['id'], array_column($lines, 'variant_id'));
        $wh = $ch['warehouse_id'];
        $actions = [];
        $pairs = [];
        $inBody = [];
        $released = [];
        $fresh = [];
        foreach ($lines as $line) {
            $l = $snap[$line['variant_id']];
            foreach ($line['unit_ids'] as $unitId) {
                $inBody[$unitId] = true;
                $ex = $existing[$unitId] ?? null;
                if ($ex !== null && $ex['state'] === 'held' && $ex['listing_id'] === $l['listing_id']) {
                    // Paid for what was held: keep the sale-time snapshot.
                    $actions[] = ['do' => 'convert', 'unit' => $ex];
                    if ($ex['sku_id'] !== null) {
                        $pairs[] = [$ex['warehouse_id'], $ex['sku_id']];
                    }
                    continue;
                }
                if ($ex !== null && $ex['state'] === 'held') {
                    // Held under another listing: body wins; drop the old hold first.
                    $actions[] = ['do' => 'release', 'unit' => $ex];
                    $released[] = $unitId;
                    if ($ex['sku_id'] !== null) {
                        $pairs[] = [$ex['warehouse_id'], $ex['sku_id']];
                    }
                }
                $actions[] = ['do' => 'allocate', 'unit_id' => $unitId, 'listing' => $l, 'warehouse_id' => $wh, 'exists' => $ex !== null];
                $fresh[] = $unitId;
                if ($l['sku_id'] !== null) {
                    $pairs[] = [$wh, $l['sku_id']];
                }
            }
        }
        foreach ($existing as $ex) {
            if ($ex['state'] === 'held' && !isset($inBody[$ex['unit_id']])) {
                // Held but not paid for (body lines win over stored ones).
                $actions[] = ['do' => 'release', 'unit' => $ex, 'final' => true];
                $released[] = $ex['unit_id'];
                if ($ex['sku_id'] !== null) {
                    $pairs[] = [$ex['warehouse_id'], $ex['sku_id']];
                }
            }
        }
        $heldBefore = array_values(array_map(static fn (array $u): string => $u['unit_id'],
            array_filter($existing, static fn (array $u): bool => $u['state'] === 'held')));
        $differs = $res !== null && $res['status'] === 'held' && ($released !== [] || $fresh !== []);
        return ['actions' => $actions, 'pairs' => $pairs, 'differs' => $differs, 'released' => $released,
            'fresh' => $fresh, 'held_before' => $heldBefore];
    }

    /**
     * @param array{id: int, code: string, mode: string, ttl: int, warehouse_id: int} $ch
     * @param array{id: int, status: string, attempt: int, lines_hash: ?string, origin: string, is_tombstone: bool, expires_at: ?string}|null $res
     * @param list<array{variant_id: string, qty: int, unit_ids: list<string>}> $lines
     * @param array{actions: list<array<string, mixed>>, pairs: list<array{0: int, 1: int}>, differs: bool, released: list<string>, fresh: list<string>} $plan
     * @param array<int, array{code: string, policy: string}> $skus
     */
    private function applyCommit(Caller $caller, array $ch, string $orderRef, ?array $res, array $lines, string $origin,
        array $plan, array $skus, string $idemKey, bool $flush = true): OpResult
    {
        $now = Clock::db($this->now());
        $hash = self::linesHash($lines);
        if ($res === null) {
            $attempt = 1;
            $resId = $this->insertReservation($ch['id'], $orderRef, 'committed', 1, $hash, $origin, null, $now);
        } else {
            $attempt = $res['attempt'];
            $resId = $res['id'];
            $this->db->exec(
                "UPDATE reservation SET status = 'committed', origin = ?, lines_hash = ?, committed_at = ?, expires_at = NULL, revision = revision + 1 WHERE id = ?",
                [$origin, $hash, $now, $resId],
            );
        }

        $unheld = []; // central units allocated without a hold, per balance
        $unheldQuarantined = []; // ... of them sold through a quarantined listing
        foreach ($plan['actions'] as $a) {
            if ($a['do'] === 'convert') {
                $u = $a['unit'];
                $this->setUnitState($ch['id'], $u['unit_id'], 'allocated');
                if ($u['sku_id'] !== null) {
                    $m = $this->move('commit', $caller, $orderRef, $u['unit_id'], $idemKey);
                    $this->stock->apply($u['warehouse_id'], $u['sku_id'], 'held', -$u['u'], $m);
                    $this->stock->apply($u['warehouse_id'], $u['sku_id'], 'allocated', $u['u'], $m);
                }
            } elseif ($a['do'] === 'release') {
                $u = $a['unit'];
                $this->setUnitState($ch['id'], $u['unit_id'], 'released');
                if ($u['sku_id'] !== null) {
                    $this->stock->apply($u['warehouse_id'], $u['sku_id'], 'held', -$u['u'],
                        $this->move('commit_release', $caller, $orderRef, $u['unit_id'], $idemKey));
                }
            } else {
                $l = $a['listing'];
                $this->writeUnit($ch['id'], $a['unit_id'], $resId, $l, $a['warehouse_id'], 'allocated', $a['exists']);
                if ($l['sku_id'] !== null) {
                    $this->stock->apply($a['warehouse_id'], $l['sku_id'], 'allocated', $l['u'],
                        $this->move('commit', $caller, $orderRef, $a['unit_id'], $idemKey, 'no_hold'));
                    $k = Stock::key($a['warehouse_id'], $l['sku_id']);
                    $unheld[$k] = ($unheld[$k] ?? 0) + $l['u'];
                    if ($l['status'] === 'quarantined') {
                        $unheldQuarantined[$k] = ($unheldQuarantined[$k] ?? 0) + $l['u'];
                    }
                }
            }
        }

        // Freeze membership of this payment independently of later unit states, including units sold while unlinked.
        $this->db->exec("UPDATE reservation_unit SET was_paid = 1 WHERE reservation_id = ? AND state = 'allocated'", [$resId]);
        $this->flagLandingLines($ch['id'], $orderRef, $resId, $lines, $origin === 'opening' ? 'opening' : 'commit');

        $kind = match (true) {
            // CW-1145 (HY9): a paid order of an orders_only shop (Hayati Vapes) took more than was free: never an outage
            ($ch['kind'] ?? ChannelKind::SITE) === ChannelKind::ORDERS_ONLY => self::PAID_IMPORT,
            $origin === 'unreserved' => 'outage_order',
            $origin === 'opening' => 'opening_short',
            $res !== null && in_array($res['status'], ['released', 'expired'], true) => 'commit_after_expiry',
            default => 'commit_short',
        };
        $oversell = [];
        $live = $ch['mode'] === 'live';
        // CW-1279 (B2; PLAN s6.4): short is judged on the shops' figure, here plus the bond the channel shows (read after the balance locks)
        $shown = $unheld === [] ? [] : $this->shownOnHand($ch, $ch['warehouse_id'], array_map(static fn (string $k): int => (int) explode(':', $k)[1], array_keys($unheld)));
        foreach ($unheld as $k => $units) {
            [$wh, $sku] = array_map('intval', explode(':', $k));
            $policy = $skus[$sku]['policy'];
            $avail = $this->stock->available($wh, $sku) + ($wh === $ch['warehouse_id'] ? ($shown[$sku] ?? 0) : 0);
            $quarantined = $unheldQuarantined[$k] ?? 0;
            if ($live && $policy === 'stopped') {
                // A sale CW always refuses on a live site got through without a hold (an outage
                // order, a payment after expiry): flagged whatever the stock (R7, §4).
                [$evKind, $shortfall] = ['stopped_sale', $units];
            } elseif ($live && $quarantined > 0 && $policy !== 'legacy') {
                [$evKind, $shortfall] = ['quarantined_sale', $quarantined];
            } elseif (in_array($policy, ['strict', 'stopped'], true) && $avail < 0) {
                [$evKind, $shortfall] = [$kind, min($units, -$avail)];
            } else {
                continue; // legacy: today's behaviour; backorder: selling below zero is intended
            }
            $this->db->exec(
                'INSERT INTO oversell_event (warehouse_id, sku_id, channel_id, reservation_id, order_ref, kind, shortfall, available_after, detail, dedupe_key) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE id = id',
                [$wh, $sku, $ch['id'], $resId, $orderRef, $evKind, $shortfall, $avail,
                    Idempotency::json(['policy' => $policy, 'unheld_units' => $units, 'quarantined_units' => $quarantined,
                        'origin' => $origin, 'channel_mode' => $ch['mode']]),
                    mb_strcut("commit:{$ch['id']}:{$orderRef}:{$wh}:{$sku}", 0, 191, 'UTF-8')],
            );
            $oversell[] = ['sku_code' => $skus[$sku]['code'], 'kind' => $evKind, 'shortfall' => $shortfall, 'available_after' => $avail];
        }
        if ($plan['differs']) {
            Audit::write($this->db, $caller, 'reservation.commit_lines_differ', 'reservation', $orderRef, $idemKey, [
                'held_units' => $plan['held_before'], 'released_units' => $plan['released'], 'allocated_without_hold' => $plan['fresh'],
            ]);
        }
        if ($flush) {
            $this->stock->flush();
        }
        return OpResult::of(200, ['order_ref' => $orderRef, 'result' => 'committed', 'status' => 'committed', 'attempt' => $attempt,
            'origin' => $origin, 'oversell' => $oversell]);
    }

    // ==========================================================================================
    // release / expire
    // ==========================================================================================

    /**
     * $attempt null means attempt 1 (R9), the only attempt a site can fail to know: a release
     * without it can never drop the hold of a later attempt (that customer may be paying).
     *
     * CW-1193 (RV3): $expectedRevision, when given, is the reservation's revision the shop decided on (the latest reserve answer it saw):
     * if the reservation is no longer at it - an extension, a new attempt, a commit or an expiry came after, or there is none - NOTHING
     * changes (no tombstone either) and the answer is 409 reservation_changed with the current status, attempt and revision. Null: the
     * release as it always was (older connectors). Every answer says the revision.
     */
    public function release(Caller $caller, string $orderRef, ?int $attempt, string $idemKey, ?int $expectedRevision = null): OpResult
    {
        $ch = $this->channel($caller);
        self::refuseOrdersOnly($ch, 'release');
        $orderRef = self::ref($orderRef);
        if ($attempt !== null && ($attempt < 1 || $attempt > self::MAX_ATTEMPT)) {
            throw new CwException('bad_attempt', 'attempt must be between 1 and ' . self::MAX_ATTEMPT, 400);
        }
        if ($expectedRevision !== null && $expectedRevision < 1) {
            throw new CwException('bad_request', 'expected_revision must be an integer >= 1', 400, ['field' => 'expected_revision']);
        }
        $attempt ??= 1;
        // the request a key stands for: with the field only when given, so a key stored by an older connector replays as before
        $request = ['order_ref' => $orderRef, 'attempt' => $attempt] + ($expectedRevision === null ? [] : ['expected_revision' => $expectedRevision]);
        return $this->idem->run(
            $caller, $idemKey, 'reservation.release', '/v1/reservations/' . $orderRef . '/release',
            $request, 'reservation', $orderRef,
            function (Db $db) use ($caller, $ch, $orderRef, $attempt, $idemKey, $expectedRevision): OpResult {
                $base = ['order_ref' => $orderRef];
                $res = $this->lockReservation($ch['id'], $orderRef);
                if ($expectedRevision !== null && ($res === null || $res['revision'] !== $expectedRevision)) {
                    return OpResult::of(409, $base + ['error' => 'reservation_changed', 'status' => $res['status'] ?? 'none', 'attempt' => $res['attempt'] ?? null,
                        'revision' => $res['revision'] ?? null, 'expires_at' => $res === null ? null : self::holdExpiry($res), 'expected_revision' => $expectedRevision,
                        'message' => 'the reservation changed after that revision (an extension, a new attempt, a commit or an expiry): nothing was released']);
                }
                if ($res === null) {
                    // Unknown ref: remember it, so a reserve that arrives late creates no hold.
                    $this->insertReservation($ch['id'], $orderRef, 'released', $attempt, null, 'reserved', null, null,
                        Clock::db($this->now()), true);
                    return OpResult::of(200, $base + ['result' => 'tombstoned', 'status' => 'released', 'attempt' => $attempt, 'revision' => 1, 'expires_at' => null]);
                }
                if ($res['status'] === 'committed') {
                    return OpResult::of(409, $base + ['error' => 'use_cancel', 'status' => 'committed', 'revision' => $res['revision'], 'expires_at' => null,
                        'message' => 'the order is paid; cancel its units instead']);
                }
                if ($res['status'] !== 'held') {
                    return OpResult::of(200, $base + ['result' => 'already_released', 'status' => $res['status'], 'attempt' => $res['attempt'], 'revision' => $res['revision'], 'expires_at' => null]);
                }
                if ($attempt < $res['attempt']) {
                    return OpResult::of(200, $base + ['result' => 'stale_attempt', 'status' => 'held', 'attempt' => $res['attempt'], 'revision' => $res['revision'], 'expires_at' => self::holdExpiry($res)]);
                }
                $this->releaseHeld($caller, $res['id'], $orderRef, 'release', 'released', $idemKey);
                return OpResult::of(200, $base + ['result' => 'released', 'status' => 'released', 'attempt' => $res['attempt'], 'revision' => $res['revision'] + 1, 'expires_at' => null]);
            },
        );
    }

    /**
     * Expires holds past their TTL (cron). Selects ids without locks, then runs each through
     * the normal path (lock the reservation, re-check). Returns how many were expired.
     *
     * With $onError, a reservation whose expiry fails is reported as $onError(id, error) and
     * skipped, so one bad row (a lock-wait timeout, a corrupt balance) cannot stop every other
     * hold from expiring; the cron (bin/expire_reservations.php) uses this. Without it the
     * error propagates.
     *
     * @param null|callable(int, \Throwable): void $onError
     */
    public function expireDue(int $limit = 500, ?callable $onError = null): int
    {
        $now = Clock::db($this->now());
        $ids = $this->db->column(
            "SELECT id FROM reservation WHERE status = 'held' AND expires_at <= ? ORDER BY expires_at LIMIT ?",
            [$now, max(1, $limit)],
        );
        $caller = Caller::system('expiry');
        $n = 0;
        foreach ($ids as $id) {
            try {
                $n += $this->db->transaction(function (Db $db) use ($id, $now, $caller): int {
                    $r = $db->one('SELECT id, order_ref, status, expires_at FROM reservation WHERE id = ? FOR UPDATE', [(int) $id]);
                    if ($r === null || $r['status'] !== 'held' || (string) $r['expires_at'] > $now) {
                        return 0; // paid, released or extended meanwhile
                    }
                    $this->releaseHeld($caller, (int) $r['id'], (string) $r['order_ref'], 'expire', 'expired', null);
                    Audit::write($db, $caller, 'reservation.expire', 'reservation', (string) $r['order_ref'], null, ['reservation_id' => (int) $r['id']]);
                    return 1;
                });
            } catch (\Throwable $e) {
                if ($onError === null) {
                    throw $e;
                }
                $onError((int) $id, $e);
            }
        }
        return $n;
    }

    /** held units -> released, held -u each; reservation -> $status. Caller holds the reservation lock. */
    private function releaseHeld(Caller $caller, int $resId, string $orderRef, string $type, string $status, ?string $idemKey): void
    {
        $units = array_filter($this->unitsOf($resId), static fn (array $u): bool => $u['state'] === 'held');
        $pairs = [];
        foreach ($units as $u) {
            if ($u['sku_id'] !== null) {
                $pairs[] = [$u['warehouse_id'], $u['sku_id']];
            }
        }
        $this->stock->lock($pairs);
        foreach ($units as $u) {
            $this->setUnitState($u['channel_id'], $u['unit_id'], 'released');
            if ($u['sku_id'] !== null) {
                $this->stock->apply($u['warehouse_id'], $u['sku_id'], 'held', -$u['u'],
                    ['type' => $type, 'actor' => $caller->actor, 'channel_id' => $u['channel_id'], 'order_ref' => $orderRef,
                        'unit_id' => $u['unit_id'], 'idem_key' => $idemKey]);
            }
        }
        $this->db->exec('UPDATE reservation SET status = ?, released_at = ?, revision = revision + 1 WHERE id = ?', [$status, Clock::db($this->now()), $resId]);
        $this->stock->flush();
    }

    // ==========================================================================================
    // cancel / ship / unship / return (per unit)
    // ==========================================================================================

    /**
     * A cancel of units (D36, D37; CW-1180 NR1-NR3). A paid (allocated) unit the store marked not restockable is, under the setting
     * stock.cancel_not_restockable:
     *   - `write_off` (the owner's rule): written off at once at its sale warehouse, ONE `write_off` row of on_hand -u noted
     *     cancel_not_restockable with the order and the unit on it, at booking time (D45), at the item's average cost so far (CostHints::average,
     *     the stock value's own rule; none when no unit of it came in with a cost: NR3) -> result "cancelled" with outcome "written_off" (NR10:
     *     a result the shops' connectors know, the precise outcome beside it). No VERIFY move, no recount.
     *     allocated -u and on_hand -u together: availability does not move (no feed row, never an oversell);
     *   - `verify` (the way before, D37): moved to VERIFY with a recount -> "cancelled_to_verify".
     * The setting is read in the transaction, once per call; missing or anything else: `verify` (NR1). The average costs are read before any
     * lock with the items' value-clock versions, and checked under the balance locks and the items' value clocks (Stock::lockValueClocks, the
     * documents' own pattern): a version that moved meanwhile has its cost read again there, once (NR11 M1, NR12). The cost is the average of
     * exactly what comes before the write-off in the item's value sequence.
     *
     * The swap release (0093; docs/decisions.md SW13-SW20): an optional $reason (not_on_shelf | damaged | other; the controller keeps any other
     * word as other). It is NEVER part of the request's identity (the final review, SW41): the key, the unit list and restockable are, exactly
     * what the release before hashes, so a retry replays across a CW switch either way, and a replay under the same key with another reason (or
     * none) returns the stored result (the cancel happened). Under stock.cancel_reason_rule = on, a paid unit cancelled not restockable with the
     * reason not_on_shelf is judged from CW's own figures at its sale warehouse BEFORE this cancel, read under the balance lock (less the units
     * of the same item this call already took off the shelf before it: F5): stock on its way
     * (incoming above 0) or nothing on the shelf (on hand 0 or below) or - CW-1279 (R3-8; docs/decisions.md BWS5) - a pack bigger than what is
     * on the shelf (u > on hand, whole packs) of an item the bond holds while the channel shows it (it waits for a take-out) = only freed
     * (allocated -u, as a restockable cancel; no write-off, no VERIFY move, no mark; outcome on_its_way); else the rule above as before PLUS one
     * Count today mark (count_review not_on_shelf, one open per
     * warehouse and item, a second report adds to it). The item stays on sale: no rule or mode of it is ever changed. The reason is written on the
     * cancel's own allocated row (NOTE_*, `reason_<word>`). damaged / other, a restockable cancel, a held unit, the rule off: as before. An
     * orders_only shop never gets here with a reason (the controller ignores it).
     *
     * @param list<string|int> $unitIds
     */
    public function cancel(Caller $caller, string $orderRef, array $unitIds, bool $restockable, string $idemKey, ?string $reason = null): OpResult
    {
        if ($reason !== null && !in_array($reason, \CW\Profit\SnapshotBody::REASONS, true)) {
            throw new \InvalidArgumentException("unknown cancel reason {$reason}");
        }
        // the final review (SW41): `reason` is never hashed: the request is what the release before hashes
        return $this->unitOperation($caller, 'cancel', $orderRef, $unitIds, ['restockable' => $restockable], $idemKey,
            function (string $orderRef, array $units, array $wanted, string $idemKey, array $ctx) use ($caller, $restockable, $reason): array {
                $verify = $this->stock->warehouseId('VERIFY');
                $writeOff = !$restockable && $this->notRestockableMode() === 'write_off';
                // SW14: judged only for not_on_shelf on a website under the rule (read in the transaction, once per call)
                $judge = $reason === 'not_on_shelf' && !$restockable && ($ctx['channel']['kind'] ?? null) !== ChannelKind::ORDERS_ONLY
                    && $this->cancelReasonRule() === 'on';
                $pairs = [];
                $costOf = [];
                foreach ($units as $u) {
                    if ($u['sku_id'] !== null && in_array($u['state'], ['held', 'allocated'], true)) {
                        $pairs[] = [$u['warehouse_id'], $u['sku_id']];
                        if (!$restockable && $u['state'] === 'allocated') {
                            if ($writeOff) {
                                $costOf[$u['sku_id']] = true;
                            } else {
                                $pairs[] = [$verify, $u['sku_id']];
                            }
                        }
                    }
                }
                // The unit's cost: the item's average so far, as the stock value takes it (NR3). Read BEFORE any lock (NR12: a scan of the
                // item's value rows never runs under a balance lock), together with the item's value-clock version, read first; then, under the
                // balance locks and the items' value clocks, the versions again: unchanged = nothing took a place in the item's value sequence
                // since the read, the cost stands; changed (a delivery committed meanwhile) = read again there, once (the clocks are held: it
                // cannot move again). So the cost is always the average of exactly what precedes the write-off in that sequence (NR11 M1).
                $costs = [];
                $skuIds = array_keys($costOf);
                $hints = new StockOps\CostHints($this->db);
                $seen = $skuIds === [] ? [] : $this->valueVersions($skuIds);
                if ($skuIds !== []) {
                    $costs = $hints->average($skuIds);
                }
                $this->stock->lock($pairs);
                // SW14: the figures each paid unit's balance had BEFORE this cancel (read under its lock, before any movement of this call)
                $before = [];
                $bondCover = [];
                if ($judge) {
                    foreach ($units as $u) {
                        if ($u['sku_id'] !== null && $u['state'] === 'allocated') {
                            $before[Stock::key($u['warehouse_id'], $u['sku_id'])] ??= $this->stock->row($u['warehouse_id'], $u['sku_id']);
                        }
                    }
                    // CW-1279 (B2; R3-8): the bond the channel shows, read after the balance locks: a pack bigger than what is here, of an item the
                    // bond holds, is waiting for a take-out, not lost from the shelf
                    $bondCover = $this->shownOnHand($ctx['channel'], (int) $ctx['channel']['warehouse_id'],
                        array_map(static fn (string $k): int => (int) explode(':', $k)[1], array_keys($before)));
                }
                if ($skuIds !== []) {
                    $this->stock->lockValueClocks($skuIds);
                    $held = $this->valueVersions($skuIds);
                    $moved = array_values(array_filter($skuIds, static fn (int $s): bool => ($held[$s] ?? 0) !== ($seen[$s] ?? 0)));
                    if ($moved !== []) {
                        $again = $hints->average($moved);
                        foreach ($moved as $s) {
                            unset($costs[$s]);
                            if (isset($again[$s])) {
                                $costs[$s] = $again[$s];
                            }
                        }
                    }
                }
                $out = [];
                foreach ($wanted as $id) {
                    $u = $units[$id] ?? null;
                    if ($u === null) {
                        $out[] = ['unit_id' => $id, 'result' => 'unknown_unit'];
                        continue;
                    }
                    if (!in_array($u['state'], ['held', 'allocated'], true)) {
                        $out[] = ['unit_id' => $id, 'result' => $u['state'] === 'cancelled' ? 'already_cancelled' : $u['state']];
                        continue;
                    }
                    $this->setUnitState($u['channel_id'], $id, 'cancelled');
                    $result = 'cancelled';
                    $outcome = null;
                    if ($u['sku_id'] !== null) {
                        // SW14: a paid unit not on the shelf whose stock is on its way, or of which none is on the shelf, by CW's figures before this cancel
                        // (the final review, F5: a RUNNING figure: the units of the same item before it in this call that left the shelf are taken off,
                        // so one call judges as the same cancels sent one by one)
                        $bKey = Stock::key($u['warehouse_id'], $u['sku_id']);
                        $b = $judge && $u['state'] === 'allocated' ? ($before[$bKey] ?? null) : null;
                        $onItsWay = $b !== null && ($b['incoming'] > 0 || $b['on_hand'] <= 0
                            || ($u['warehouse_id'] === (int) $ctx['channel']['warehouse_id'] && ($bondCover[$u['sku_id']] ?? 0) > 0 && $u['u'] > $b['on_hand']));
                        $note = $reason === null ? null : ($b === null ? 'reason_' . $reason : ($onItsWay ? self::NOTE_ON_ITS_WAY : self::NOTE_TO_COUNT));
                        $m = $this->move('cancel', $caller, $orderRef, $id, $idemKey, $note);
                        $this->stock->apply($u['warehouse_id'], $u['sku_id'], $u['state'], -$u['u'], $m);
                        if ($b !== null) {
                            if ($onItsWay) {
                                // only freed, exactly what a restockable cancel moves (allocated -u): no write-off, no VERIFY move, no mark (SW14)
                                $out[] = ['unit_id' => $id, 'result' => 'cancelled', 'outcome' => self::OUTCOME_ON_ITS_WAY];
                                continue;
                            }
                            // it should be on the shelf: one Count today mark (SW15), then the rule as before
                            $this->markNotOnShelf($u['warehouse_id'], $u['sku_id'], $u['channel_id'], $orderRef, $id, $b);
                        }
                        if ($writeOff && $u['state'] === 'allocated') {
                            // The owner's rule (CW-1180, NR2): the store said it cannot go back on sale, so it leaves stock now, at its cost.
                            $cost = $costs[$u['sku_id']] ?? null;
                            $this->stock->apply($u['warehouse_id'], $u['sku_id'], 'on_hand', -$u['u'],
                                $this->move('write_off', $caller, $orderRef, $id, $idemKey, self::NOTE_NOT_RESTOCKABLE)
                                + ['effective_at' => Clock::db($this->now())] // booking time (D45)
                                + ($cost === null ? [] : ['unit_cost' => $cost, 'cost_source' => 'estimate']));
                            $outcome = self::OUTCOME_WRITTEN_OFF; // result stays "cancelled" (NR10)
                            if ($b !== null) {
                                $before[$bKey]['on_hand'] -= $u['u']; // F5: what the next unit of this item in this call sees
                            }
                        } elseif (!$restockable && $u['state'] === 'allocated') {
                            // Doubtful: the goods never left, but staff did not confirm they are back
                            // on the shelf. Park them in VERIFY for a recount; never a write-off here.
                            $booked = ['effective_at' => Clock::db($this->now())]; // booking time (D45)
                            $this->stock->apply($u['warehouse_id'], $u['sku_id'], 'on_hand', -$u['u'],
                                $this->move('transfer_out', $caller, $orderRef, $id, $idemKey, 'cancel_not_restockable') + $booked);
                            $this->stock->apply($verify, $u['sku_id'], 'on_hand', $u['u'],
                                $this->move('transfer_in', $caller, $orderRef, $id, $idemKey, 'cancel_not_restockable') + $booked);
                            $this->stock->openCountReview($verify, $u['sku_id'], 'verify_recount', null,
                                "{$u['channel_id']}:{$orderRef}:{$id}",
                                ['order_ref' => $orderRef, 'unit_id' => $id, 'units' => $u['u'], 'from_warehouse_id' => $u['warehouse_id']],
                                "verify:{$u['channel_id']}:{$id}");
                            $result = 'cancelled_to_verify';
                            if ($b !== null) {
                                $before[$bKey]['on_hand'] -= $u['u']; // F5: it left the sale warehouse's shelf too
                            }
                        }
                    }
                    // NR10: the outcome only where it says more than the result (the write-off way); the way before answers as it always did
                    $out[] = ['unit_id' => $id, 'result' => $result] + ($outcome === null ? [] : ['outcome' => $outcome]);
                }
                return $out;
            });
    }

    /**
     * CW-1145 (HY10): $note, an orders_only shop's only (a website's ship takes none: 400), is what its connector ties the dispatch to (the
     * parcel), 1-64 printable characters: kept on the ship's ledger rows as their doc_ref (the note column carries `pre_count`, which
     * other readers match exactly: RollbackExport), so the go-live check ties each ledger row to its parcel (bin/hayati_check.php). On
     * an orders_only shop a `shipped_pre_count` result also opens a count review `orders_only_late` (the stock rule is unchanged).
     *
     * @param list<string|int> $unitIds
     */
    public function ship(Caller $caller, string $orderRef, array $unitIds, mixed $dispatchedAt, string $idemKey, ?string $note = null): OpResult
    {
        $at = Clock::parse($dispatchedAt, 'dispatched_at');
        $atDb = Clock::db($at);
        $oo = $this->channel($caller)['kind'] === ChannelKind::ORDERS_ONLY;
        if ($note !== null && (!$oo || $note === '' || strlen($note) > 64 || preg_match('/^[\x21-\x7e]+$/D', $note) !== 1)) {
            throw new CwException('bad_request', $oo ? 'note must be 1-64 printable characters' : 'a website\'s ship takes no note', 400, ['field' => 'note']);
        }
        return $this->unitOperation($caller, 'ship', $orderRef, $unitIds, ['dispatched_at' => $atDb] + ($note === null ? [] : ['note' => $note]), $idemKey,
            function (string $orderRef, array $units, array $wanted, string $idemKey) use ($caller, $at, $atDb, $note, $oo): array {
                // Checked here, after the idempotency lookup, so a stored answer is still replayed.
                Clock::checkWindow($at, 'dispatched_at', $this->now(), self::EVENT_MAX_AGE_SEC);
                $pairs = [];
                foreach ($units as $u) {
                    if ($u['sku_id'] !== null && $u['state'] === 'allocated') {
                        $pairs[] = [$u['warehouse_id'], $u['sku_id']];
                    }
                }
                $this->stock->lock($pairs);
                $out = [];
                foreach ($wanted as $id) {
                    $u = $units[$id] ?? null;
                    if ($u === null) {
                        $out[] = ['unit_id' => $id, 'result' => 'unknown_unit'];
                        continue;
                    }
                    if ($u['state'] !== 'allocated') {
                        $out[] = ['unit_id' => $id, 'result' => $u['state'] === 'shipped' ? 'already_shipped' : $u['state']];
                        continue;
                    }
                    $result = 'shipped';
                    if ($u['sku_id'] !== null) {
                        $countedAt = $this->stock->row($u['warehouse_id'], $u['sku_id'])['counted_at'];
                        // §8.2: dispatched at/before the last count -> the count already excluded it.
                        $preCount = $countedAt !== null && $countedAt >= $atDb;
                        $m = $this->move('ship', $caller, $orderRef, $id, $idemKey, $preCount ? 'pre_count' : null) + ['effective_at' => $atDb]
                            + ($note === null ? [] : ['doc_ref' => $note]);
                        $this->stock->apply($u['warehouse_id'], $u['sku_id'], 'allocated', -$u['u'], $m);
                        if (!$preCount) {
                            $this->stock->apply($u['warehouse_id'], $u['sku_id'], 'on_hand', -$u['u'], $m);
                        } else {
                            $result = 'shipped_pre_count';
                            if ($oo) {
                                // HY10: a late report of a dispatch the count already took in: a person looks (accept only)
                                $this->stock->openCountReview($u['warehouse_id'], $u['sku_id'], self::REVIEW_LATE, null, "{$u['channel_id']}:{$orderRef}:{$id}",
                                    ['unit_id' => $id, 'dispatched_at' => $atDb, 'counted_at' => $countedAt, 'note' => $note, 'applied' => 'pre_count'],
                                    self::REVIEW_LATE . ":{$u['channel_id']}:{$id}:{$atDb}");
                            }
                        }
                        if ($countedAt !== null && abs(Clock::diff(Clock::fromDb($countedAt), $at)) <= Stock::NEAR_COUNT_SEC) {
                            $this->stock->openCountReview($u['warehouse_id'], $u['sku_id'], 'ship_near_count', null,
                                "{$u['channel_id']}:{$orderRef}:{$id}",
                                ['unit_id' => $id, 'dispatched_at' => $atDb, 'counted_at' => $countedAt, 'applied' => $preCount ? 'pre_count' : 'normal'],
                                "ship_near_count:{$u['channel_id']}:{$id}");
                        }
                    }
                    $this->db->exec("UPDATE reservation_unit SET state = 'shipped', dispatched_at = ? WHERE channel_id = ? AND unit_id = ?",
                        [$atDb, $u['channel_id'], $id]);
                    $out[] = ['unit_id' => $id, 'result' => $result];
                }
                return $out;
            });
    }

    /**
     * A dispatch reset: the unit is back in the building, still paid. allocated +u, on_hand +u.
     * $at = when the reset happened (default: now); it is the ledger rows' effective time (D35).
     * An explicit $at must be plausible (R5) and later than each unit's stored dispatch time: a
     * reset cannot precede the dispatch it reverses, and a connector that sends the ship's own
     * dispatched_at would otherwise turn a reset after a count into a pre-count one (R10).
     *
     * @param list<string|int> $unitIds
     */
    public function unship(Caller $caller, string $orderRef, array $unitIds, mixed $at, string $idemKey, mixed $earliest = null, bool $undo = false): OpResult
    {
        if ($this->channel($caller)['kind'] === ChannelKind::ORDERS_ONLY) {
            return $this->unshipOrdersOnly($caller, $orderRef, $unitIds, $at, $earliest, $undo, $idemKey);
        }
        if ($earliest !== null || $undo) {
            throw new CwException('bad_request', 'earliest and undo are for a shop whose orders only hold and take stock in CW (orders_only)', 400,
                ['field' => $undo ? 'undo' : 'earliest']);
        }
        $parsed = $at === null ? null : Clock::parse($at, 'at');
        $when = $parsed === null ? null : Clock::db($parsed);
        return $this->unitOperation($caller, 'unship', $orderRef, $unitIds, ['at' => $when], $idemKey,
            function (string $orderRef, array $units, array $wanted, string $idemKey) use ($caller, $parsed, $when): array {
                if ($parsed !== null) {
                    Clock::checkWindow($parsed, 'at', $this->now(), self::EVENT_MAX_AGE_SEC);
                    foreach ($wanted as $id) {
                        $u = $units[$id] ?? null;
                        if ($u !== null && $u['state'] === 'shipped' && $u['dispatched_at'] !== null && $when <= $u['dispatched_at']) {
                            throw new CwException('bad_time', "at ({$when}) is not after unit {$id}'s dispatch ({$u['dispatched_at']}): "
                                . 'send the time of the reset, not of the dispatch', 400,
                                ['field' => 'at', 'reason' => 'not_after_dispatch', 'unit_id' => $id, 'dispatched_at' => Clock::iso($u['dispatched_at'])]);
                        }
                    }
                }
                $effective = $when ?? Clock::db($this->now());
                $pairs = [];
                foreach ($units as $u) {
                    if ($u['sku_id'] !== null && $u['state'] === 'shipped') {
                        $pairs[] = [$u['warehouse_id'], $u['sku_id']];
                    }
                }
                $this->stock->lock($pairs);
                $out = [];
                foreach ($wanted as $id) {
                    $u = $units[$id] ?? null;
                    if ($u === null) {
                        $out[] = ['unit_id' => $id, 'result' => 'unknown_unit'];
                        continue;
                    }
                    if ($u['state'] !== 'shipped') {
                        $out[] = ['unit_id' => $id, 'result' => $u['state'] === 'allocated' ? 'not_shipped' : $u['state']];
                        continue;
                    }
                    $result = 'unshipped';
                    if ($u['sku_id'] !== null) {
                        $countedAt = $this->stock->row($u['warehouse_id'], $u['sku_id'])['counted_at'];
                        // The mirror of the §8.2 ship rule (D35): a reset at/before the last count's
                        // counted_at put the unit back on the shelf before it was counted, so the
                        // count already includes it; only allocated moves.
                        $preCount = $countedAt !== null && $countedAt >= $effective;
                        $m = $this->move('unship', $caller, $orderRef, $id, $idemKey, $preCount ? 'pre_count' : null) + ['effective_at' => $effective];
                        if (!$preCount) {
                            $this->stock->apply($u['warehouse_id'], $u['sku_id'], 'on_hand', $u['u'], $m);
                        } else {
                            $result = 'unshipped_pre_count';
                        }
                        $this->stock->apply($u['warehouse_id'], $u['sku_id'], 'allocated', $u['u'], $m);
                        if ($countedAt !== null && abs(Clock::diff(Clock::fromDb($countedAt), Clock::fromDb($effective))) <= Stock::NEAR_COUNT_SEC) {
                            $this->stock->openCountReview($u['warehouse_id'], $u['sku_id'], 'unship_near_count', null,
                                "{$u['channel_id']}:{$orderRef}:{$id}",
                                ['unit_id' => $id, 'reset_at' => $effective, 'counted_at' => $countedAt, 'applied' => $preCount ? 'pre_count' : 'normal'],
                                "unship_near_count:{$u['channel_id']}:{$id}:{$effective}");
                        }
                    }
                    $this->db->exec("UPDATE reservation_unit SET state = 'allocated', dispatched_at = NULL WHERE channel_id = ? AND unit_id = ?",
                        [$u['channel_id'], $id]);
                    $out[] = ['unit_id' => $id, 'result' => $result];
                }
                return $out;
            });
    }

    /**
     * CW-1145 (0089; docs/decisions.md HY10): a dispatch reversed on an orders_only shop (Hayati Vapes: its label was cancelled), decided
     * per unit UNDER THE ITEM'S BALANCE LOCK, the lock a count posts under, so no count can slip in between the check and the write.
     * The body: `at` (when the label was cancelled), `earliest` (from when the goods may have been back on the shelf: the parcel's
     * "cancel started" time, else its send time; missing = the unit's own dispatch time) and optionally `undo`. Per shipped unit:
     * "The count" is everywhere the one the figure stands on, by the item's own time (standingCount(), CW-1327); only `undo` asks about any count.
     *   - CW asked for a count of this dispatch before (an `orders_only_return` review) and the item WAS counted since: the count booked after
     *     the ask AND taken after the review's event (R1, Codex #2: later than the label's cancel time, else than the ask; a
     *     count taken before the goods came back but posted later does not have them and clears nothing): the goods were back before that
     *     count, so only the hold returns (allocated +u, on hand untouched, the ledger noted pre_count) -> `unshipped_pre_count`; the review
     *     is resolved (`counted`) if a person has not answered it;
     *   - `at` missing, unreadable, outside the accepted window, not after the unit's dispatch, or `earliest` after it; or the item's last
     *     count lies between `earliest` and `at` (both included): NOTHING changes, a count review `orders_only_return` opens
     *     (one per unit and dispatch) -> `needs_count` (staff count the item; the next try is then the case above);
     *   - otherwise the normal rule (unship(), D35) at `at`: on hand +u and allocated +u, or allocated +u only after a later count ->
     *     `unshipped` / `unshipped_pre_count`;
     *   - `undo` (the owner's word, the go-live kit's unwind of a parcel taken off by mistake): ANY count of the item since the unit's
     *     dispatch (a count row booked after its ship row, or its last count time at or after the dispatch), or the dispatch was
     *     `shipped_pre_count` (it never took on hand off): NOTHING changes, a count review `orders_only_return` (reason counted_since)
     *     -> `counted_since`; else on hand +u and the unit goes straight to `cancelled`: an unship row (on hand +u, allocated +u) AT THE
     *     DISPATCH TIME (as if it never left: a later count does not add it again) and a cancel row (allocated -u) of the same key, noted
     *     `undo`, in this transaction -> `cancelled`.
     * A unit that is not shipped answers as unship() does (unknown_unit, not_shipped, ...). Stored under the Idempotency-Key like
     * every unit operation: a retry with the same key replays; the connector sends a new key for a new try (PLAN 6.4).
     *
     * @param list<string|int> $unitIds
     */
    private function unshipOrdersOnly(Caller $caller, string $orderRef, array $unitIds, mixed $at, mixed $earliest, bool $undo, string $idemKey): OpResult
    {
        [$atKey, $earlyKey, $atDb, $earlyT, $earlyBad] = $this->reportedTimes($at, $earliest);
        $atOk = $atDb !== null;
        return $this->unitOperation($caller, 'unship', $orderRef, $unitIds, ['at' => $atKey, 'earliest' => $earlyKey, 'undo' => $undo], $idemKey,
            function (string $orderRef, array $units, array $wanted, string $idemKey) use ($caller, $atOk, $atDb, $earlyT, $earlyBad, $undo): array {
                $nowDb = Clock::db($this->now());
                $pairs = [];
                foreach ($units as $u) {
                    if ($u['sku_id'] !== null && $u['state'] === 'shipped') {
                        $pairs[] = [$u['warehouse_id'], $u['sku_id']];
                    }
                }
                $this->stock->lock($pairs);
                $ships = $this->lastShips($units, $orderRef);
                $out = [];
                foreach ($wanted as $id) {
                    $u = $units[$id] ?? null;
                    if ($u === null) {
                        $out[] = ['unit_id' => $id, 'result' => 'unknown_unit'];
                        continue;
                    }
                    if ($u['state'] !== 'shipped') {
                        $out[] = ['unit_id' => $id, 'result' => $u['state'] === 'allocated' ? 'not_shipped' : $u['state']];
                        continue;
                    }
                    if ($u['sku_id'] === null) {
                        throw new \LogicException("orders_only unit {$id} has no item"); // never recorded (HY4, invariant HY12)
                    }
                    $wh = $u['warehouse_id'];
                    $sku = $u['sku_id'];
                    $countedAt = $this->stock->row($wh, $sku)['counted_at'];
                    $count = self::standingCount($this->db, $wh, $sku);
                    $ownAt = $count['own_at'] ?? null;
                    $ship = $ships[strtolower($id)] ?? ['id' => 0, 'pre_count' => false];
                    $reviewKey = self::REVIEW_RETURN . ":{$u['channel_id']}:{$id}:{$ship['id']}";
                    $review = $this->db->one('SELECT id, status, CAST(detail AS CHAR) AS detail, created_at FROM count_review WHERE dedupe_key = ? FOR UPDATE',
                        [mb_strcut($reviewKey, 0, 191, 'UTF-8')]);
                    // R1 (Codex #2): the review's EVENT: when the goods may last have come back - the label's cancel time `at` when it is a real
                    // time after the dispatch, else the moment CW asks (the cancel has happened by then). Only a count TAKEN after it clears the review.
                    $eventAt = $atOk && ($u['dispatched_at'] === null || $atDb > $u['dispatched_at']) ? $atDb : $nowDb;
                    $ask = function (string $why) use ($u, $wh, $sku, $orderRef, $id, $atDb, $earlyT, $countedAt, $ship, $reviewKey, $review, $eventAt): void {
                        if ($review !== null) {
                            return; // one review per unit and dispatch: asked already
                        }
                        $this->stock->openCountReview($wh, $sku, self::REVIEW_RETURN, null, "{$u['channel_id']}:{$orderRef}:{$id}",
                            ['unit_id' => $id, 'reason' => $why, 'at' => $atDb, 'earliest' => $earlyT instanceof DateTimeImmutable ? Clock::db($earlyT) : $u['dispatched_at'],
                                'dispatched_at' => $u['dispatched_at'], 'counted_at' => $countedAt, 'ship_ledger_id' => $ship['id'], 'event_at' => $eventAt,
                                'ledger_id' => (int) ($this->db->value('SELECT MAX(id) FROM stock_ledger WHERE warehouse_id = ? AND sku_id = ?', [$wh, $sku]) ?? 0)],
                            $reviewKey);
                    };
                    if ($undo) {
                        $countSince = $this->db->value("SELECT id FROM stock_ledger WHERE warehouse_id = ? AND sku_id = ? AND id > ? AND bucket = 'on_hand' "
                            . "AND movement_type = 'count' LIMIT 1", [$wh, $sku, (int) $ship['id']]) !== null
                            || ($countedAt !== null && $u['dispatched_at'] !== null && $countedAt >= $u['dispatched_at']);
                        if ($ship['pre_count'] || $countSince) {
                            $ask($ship['pre_count'] ? 'shipped_pre_count' : 'counted_since');
                            $out[] = ['unit_id' => $id, 'result' => 'counted_since'];
                            continue;
                        }
                        // the goods never left: on hand back and the unit cancelled in one step (the allocation the reversal recreates released). The
                        // on-hand row carries the DISPATCH time, so the pair nets to nothing for every count, before or after it (§8.2: a later
                        // count's ships_after would otherwise add the unit back a second time)
                        $m = $this->move('unship', $caller, $orderRef, $id, $idemKey, 'undo') + ['effective_at' => $u['dispatched_at'] ?? $nowDb];
                        $this->stock->apply($wh, $sku, 'on_hand', $u['u'], $m);
                        $this->stock->apply($wh, $sku, 'allocated', $u['u'], $m);
                        $this->stock->apply($wh, $sku, 'allocated', -$u['u'], $this->move('cancel', $caller, $orderRef, $id, $idemKey, 'undo'));
                        $this->db->exec("UPDATE reservation_unit SET state = 'cancelled', dispatched_at = NULL WHERE channel_id = ? AND unit_id = ?", [$u['channel_id'], $id]);
                        $out[] = ['unit_id' => $id, 'result' => 'cancelled'];
                        continue;
                    }
                    $asked = $review === null ? null : json_decode((string) $review['detail'], true);
                    // R1 (Codex #2): cleared ONLY by a count booked after CW asked (ledger id, under the balance lock) AND taken after the review's event
                    // (its counted_at, the count row's effective_at, later than event_at): a count taken before the goods came back but posted later
                    // does not have them, so it leaves the review open and the next try is judged on the item's last count as before
                    $event = is_array($asked) ? (string) ($asked['event_at'] ?? $asked['at'] ?? $review['created_at']) : null;
                    // CW-1327 (RW1): the count the figure stands on, by the item's own time; so in the rule below
                    $countedAfterAsk = is_array($asked) && $count !== null && $count['id'] > (int) ($asked['ledger_id'] ?? PHP_INT_MAX) && $ownAt > $event;
                    if ($countedAfterAsk) {
                        // counted after CW asked and after the event: the goods were back before that count, which has them: only the hold returns
                        $this->stock->apply($wh, $sku, 'allocated', $u['u'], $this->move('unship', $caller, $orderRef, $id, $idemKey, 'pre_count') + ['effective_at' => $nowDb]);
                        if ($review['status'] === 'open') {
                            $this->db->exec("UPDATE count_review SET status = 'resolved', resolution = 'counted', resolved_at = ?, note = ? WHERE id = ?",
                                [$nowDb, mb_strcut("the item was counted after CW asked; unit {$id} of {$orderRef} back on hold only (key {$idemKey})", 0, 500, 'UTF-8'), (int) $review['id']]);
                        }
                        $this->db->exec("UPDATE reservation_unit SET state = 'allocated', dispatched_at = NULL WHERE channel_id = ? AND unit_id = ?", [$u['channel_id'], $id]);
                        $out[] = ['unit_id' => $id, 'result' => 'unshipped_pre_count'];
                        continue;
                    }
                    $early = $earlyT instanceof DateTimeImmutable ? Clock::db($earlyT) : $u['dispatched_at'];
                    $unclear = !$atOk || $earlyBad || ($u['dispatched_at'] !== null && $atDb <= $u['dispatched_at'])
                        || self::otherCount($ship, $count, $u['dispatched_at']) // CW-1327 (RW1)
                        || ($ownAt !== null && $early !== null && $early <= $ownAt && $ownAt <= $atDb);
                    if ($unclear) {
                        $ask(!$atOk || $earlyBad || ($u['dispatched_at'] !== null && $atDb <= $u['dispatched_at']) ? 'time_unclear' : 'count_between');
                        $out[] = ['unit_id' => $id, 'result' => 'needs_count'];
                        continue;
                    }
                    // the normal rule (D35) at `at`, with its review of a reset within ten minutes of the count time
                    $preCount = $ownAt !== null && $ownAt >= $atDb;
                    $m = $this->move('unship', $caller, $orderRef, $id, $idemKey, $preCount ? 'pre_count' : null) + ['effective_at' => $atDb];
                    if (!$preCount) {
                        $this->stock->apply($wh, $sku, 'on_hand', $u['u'], $m);
                    }
                    $this->stock->apply($wh, $sku, 'allocated', $u['u'], $m);
                    if ($ownAt !== null && abs(Clock::diff(Clock::fromDb($ownAt), Clock::fromDb($atDb))) <= Stock::NEAR_COUNT_SEC) {
                        $this->stock->openCountReview($wh, $sku, 'unship_near_count', null, "{$u['channel_id']}:{$orderRef}:{$id}",
                            ['unit_id' => $id, 'reset_at' => $atDb, 'counted_at' => $ownAt, 'applied' => $preCount ? 'pre_count' : 'normal'],
                            "unship_near_count:{$u['channel_id']}:{$id}:{$atDb}");
                    }
                    $this->db->exec("UPDATE reservation_unit SET state = 'allocated', dispatched_at = NULL WHERE channel_id = ? AND unit_id = ?", [$u['channel_id'], $id]);
                    $out[] = ['unit_id' => $id, 'result' => $preCount ? 'unshipped_pre_count' : 'unshipped'];
                }
                foreach ($out as ['unit_id' => $id, 'result' => $result]) {
                    if (in_array($result, ['unshipped', 'unshipped_pre_count', 'cancelled'], true)) {
                        // CW-1327 (RW1): it is not sent any more, so nobody has to count for that: not for its goods marked back, not for this cancel (the
                        // count that was in the way was put back since)
                        foreach ([self::REVIEW_BACK, self::REVIEW_RETURN] as $source) {
                            $this->closeQuestion($source, $units[$id]['channel_id'], $id, $ships[strtolower($id)]['id'] ?? 0, 'unshipped',
                                "the dispatch of unit {$id} of {$orderRef} was taken back (key {$idemKey})");
                        }
                    }
                }
                return $out;
            });
    }

    /** The open question ($source: REVIEW_RETURN, or REVIEW_BACK about any figure: its key goes on) about this unit's dispatch, if there is one, is over. */
    private function closeQuestion(string $source, int $channelId, string $unitId, int $shipId, string $resolution, string $note): void
    {
        $key = mb_strcut("{$source}:{$channelId}:{$unitId}:{$shipId}", 0, 191, 'UTF-8');
        // found first, then closed by its id: an update over the range would wait for the questions of other orders
        foreach ($this->db->column("SELECT id FROM count_review WHERE (dedupe_key = ? OR dedupe_key LIKE ?) AND status = 'open'", [$key, addcslashes($key, '\\%_') . ':%']) as $id) {
            $this->db->exec("UPDATE count_review SET status = 'resolved', resolution = ?, resolved_at = ?, note = ? WHERE id = ? AND status = 'open'",
                [$resolution, Clock::db($this->now()), mb_strcut($note, 0, 500, 'UTF-8'), (int) $id]);
        }
    }

    /**
     * HY10: the two times an orders_only shop reports with a unit that is back (`at`, `earliest`), judged and never refused: what the request
     * hash takes of each, `at` in CW's form (null: missing, unreadable or outside the accepted window), `earliest` as read (null: missing,
     * false: unreadable), and whether `earliest` cannot be right (unreadable, or after `at`).
     *
     * @return array{0: ?string, 1: ?string, 2: ?string, 3: DateTimeImmutable|false|null, 4: bool}
     */
    private function reportedTimes(mixed $at, mixed $earliest): array
    {
        $read = static function (mixed $v, string $field): array {
            if ($v === null) {
                return [null, null];
            }
            try {
                $t = Clock::parse($v, $field);
                return [$t, Clock::db($t)];
            } catch (CwException) {
                return [false, is_string($v) ? mb_substr($v, 0, 40) : '?'];
            }
        };
        [$atT, $atKey] = $read($at, 'at');
        [$earlyT, $earlyKey] = $read($earliest, 'earliest');
        $now = $this->now();
        $atOk = $atT instanceof DateTimeImmutable;
        if ($atOk) {
            try {
                Clock::checkWindow($atT, 'at', $now, self::EVENT_MAX_AGE_SEC);
            } catch (CwException) {
                $atOk = false;
            }
        }
        $atDb = $atOk ? Clock::db($atT) : null;
        $earlyBad = $earlyT === false || ($earlyT instanceof DateTimeImmutable && $atDb !== null && Clock::db($earlyT) > $atDb);
        return [$atKey, $earlyKey, $atDb, $earlyT, $earlyBad];
    }

    /**
     * HY10: each unit's newest dispatch (its newest `ship` row of the allocated bucket): [lower-cased unit id => ['id' => that row's id,
     * 'pre_count' => it took no on hand (noted pre_count), 'parcel' => the shop's note of it (ship()); null: none]]. One indexed read of the
     * order's ledger rows (ix_stock_ledger_order).
     *
     * @param array<string, array<string, mixed>> $units
     * @return array<string, array{id: int, pre_count: bool, parcel: ?string}>
     */
    private function lastShips(array $units, string $orderRef): array
    {
        $ch = null;
        foreach ($units as $u) {
            $ch = (int) $u['channel_id'];
            break;
        }
        if ($ch === null) {
            return [];
        }
        $out = [];
        foreach ($this->db->all("SELECT id, unit_id, note, doc_ref FROM stock_ledger WHERE channel_id = ? AND order_ref = ? AND movement_type = 'ship' AND bucket = 'allocated' ORDER BY id",
            [$ch, $orderRef]) as $r) {
            $out[strtolower((string) $r['unit_id'])] = ['id' => (int) $r['id'], 'pre_count' => $r['note'] === 'pre_count', 'parcel' => $r['doc_ref'] === null ? null : (string) $r['doc_ref']];
        }
        return $out;
    }

    /**
     * CW-1145 (0089; docs/decisions.md HY6): GET /v1/reservations/{ref}/units, an orders_only shop's only read (its connector's repair, the
     * go-live kit): per unit its state, item code, units per item, dispatch time, its ship and unship rows (each: type, the operation's
     * key, when it happened, whether it was pre_count, the ship's note) and the item's counts at the unit's warehouse since the unit's
     * first dispatch (each counted_at; at most UNITS_COUNTS_MAX per item, newest kept). Read only, without locks, in any mode. 404
     * unknown_order for a ref CW does not have; a website is refused it (403, the kernel and here).
     *
     * @return array{order_ref: string, status: string, units: list<array<string, mixed>>}
     */
    public function units(Caller $caller, string $orderRef): array
    {
        $ch = $this->channel($caller);
        if ($ch['kind'] !== ChannelKind::ORDERS_ONLY) {
            throw new CwException('not_for_this_channel', 'this call is for a shop whose orders only hold and take stock in CW (orders_only)', 403);
        }
        $orderRef = self::ref($orderRef);
        $res = $this->db->one('SELECT id, status FROM reservation WHERE channel_id = ? AND order_ref = ?', [$ch['id'], $orderRef]);
        if ($res === null) {
            throw new CwException('unknown_order', 'CW has no reservation for this order', 404);
        }
        $rows = $this->db->all('SELECT ru.unit_id, CAST(ru.state AS CHAR) AS state, ru.sku_id, ru.units_per_item, ru.warehouse_id, ru.dispatched_at, s.code '
            . 'FROM reservation_unit ru LEFT JOIN sku s ON s.id = ru.sku_id WHERE ru.reservation_id = ? ORDER BY ru.unit_id', [(int) $res['id']]);
        $moves = [];
        $first = [];
        foreach ($this->db->all("SELECT id, unit_id, movement_type, bucket, idem_key, effective_at, note, doc_ref FROM stock_ledger WHERE channel_id = ? AND order_ref = ? "
            . "AND movement_type IN ('ship', 'unship') ORDER BY id", [$ch['id'], $orderRef]) as $l) {
            $u = strtolower((string) $l['unit_id']);
            $k = $l['movement_type'] . "\0" . (string) $l['idem_key'];
            if (!isset($moves[$u][$k])) {
                $moves[$u][$k] = ['type' => (string) $l['movement_type'], 'key' => $l['idem_key'] === null ? null : (string) $l['idem_key'],
                    'at' => Clock::iso($l['effective_at'] === null ? null : (string) $l['effective_at']), 'pre_count' => true, 'undo' => $l['note'] === 'undo',
                    'note' => $l['doc_ref'] === null ? null : (string) $l['doc_ref']];
            }
            if ($l['bucket'] === 'on_hand') {
                $moves[$u][$k]['pre_count'] = false; // it moved on hand: a normal dispatch / reset
            }
            if ($l['movement_type'] === 'ship' && $l['effective_at'] !== null && !isset($first[$u])) {
                $first[$u] = (string) $l['effective_at'];
            }
        }
        $since = [];
        foreach ($rows as $r) {
            $u = strtolower((string) $r['unit_id']);
            if ($r['sku_id'] !== null && isset($first[$u])) {
                $k = Stock::key((int) $r['warehouse_id'], (int) $r['sku_id']);
                $since[$k] = min($since[$k] ?? $first[$u], $first[$u]);
            }
        }
        $counts = [];
        foreach ($since as $k => $from) {
            [$wh, $sku] = array_map('intval', explode(':', $k));
            $counts[$k] = array_reverse(array_map(static fn (mixed $at): string => (string) $at, $this->db->column(
                "SELECT effective_at FROM stock_ledger WHERE warehouse_id = ? AND sku_id = ? AND bucket = 'on_hand' AND movement_type = 'count' AND effective_at >= ? "
                . 'ORDER BY id DESC LIMIT ' . self::UNITS_COUNTS_MAX, [$wh, $sku, $from])));
        }
        $out = [];
        foreach ($rows as $r) {
            $u = strtolower((string) $r['unit_id']);
            $k = $r['sku_id'] === null ? null : Stock::key((int) $r['warehouse_id'], (int) $r['sku_id']);
            $from = $first[$u] ?? null;
            $out[] = ['unit_id' => (string) $r['unit_id'], 'state' => (string) $r['state'], 'sku_code' => $r['code'] === null ? null : (string) $r['code'],
                'units_per_item' => (int) $r['units_per_item'], 'dispatched_at' => Clock::iso($r['dispatched_at'] === null ? null : (string) $r['dispatched_at']),
                'ledger' => array_values($moves[$u] ?? []),
                'counts' => $from === null || $k === null ? [] : array_values(array_map(static fn (string $at): array => ['counted_at' => Clock::iso($at)],
                    array_filter($counts[$k] ?? [], static fn (string $at): bool => $at >= $from)))];
        }
        return ['order_ref' => $orderRef, 'status' => (string) $res['status'], 'units' => $out];
    }

    /**
     * Goods back after dispatch: on_hand +u, once per unit whatever the key (a refund-with-restock
     * and a return receipt never double-count). $at, $earliest and $note are an orders_only shop's (returnOrdersOnly()).
     *
     * @param list<string|int> $unitIds
     */
    public function returnUnits(Caller $caller, string $orderRef, array $unitIds, string $idemKey, mixed $at = null, mixed $earliest = null, ?string $note = null): OpResult
    {
        if ($this->channel($caller)['kind'] === ChannelKind::ORDERS_ONLY) {
            return $this->returnOrdersOnly($caller, $orderRef, $unitIds, $at, $earliest, $note, $idemKey);
        }
        return $this->unitOperation($caller, 'return', $orderRef, $unitIds, [], $idemKey,
            function (string $orderRef, array $units, array $wanted, string $idemKey) use ($caller): array {
                $pairs = [];
                foreach ($units as $u) {
                    if ($u['sku_id'] !== null && $u['state'] === 'shipped') {
                        $pairs[] = [$u['warehouse_id'], $u['sku_id']];
                    }
                }
                $this->stock->lock($pairs);
                $now = Clock::db($this->now());
                $out = [];
                foreach ($wanted as $id) {
                    $u = $units[$id] ?? null;
                    if ($u === null) {
                        $out[] = ['unit_id' => $id, 'result' => 'unknown_unit'];
                        continue;
                    }
                    if ($u['state'] !== 'shipped') {
                        $out[] = ['unit_id' => $id, 'result' => $u['state'] === 'returned' ? 'already_returned' : 'not_shipped'];
                        continue;
                    }
                    if ($u['sku_id'] !== null) {
                        $this->stock->apply($u['warehouse_id'], $u['sku_id'], 'on_hand', $u['u'],
                            $this->move('return', $caller, $orderRef, $id, $idemKey) + ['effective_at' => $now]);
                    }
                    $this->setUnitState($u['channel_id'], $id, 'returned');
                    $out[] = ['unit_id' => $id, 'result' => 'returned'];
                }
                return $out;
            });
    }

    /**
     * CW-1327 (docs/decisions.md RW1, RW4): goods of a sent order of an orders_only shop are back, decided per unit UNDER THE ITEM'S BALANCE
     * LOCK like unshipOrdersOnly(). `at` = when a person said so, `earliest` = from when they may have been on the shelf (never before the unit's
     * dispatch; missing = its dispatch). Per shipped unit:
     *   - $note names another parcel (PARCEL_NOTE) than the one it was last sent in: NOTHING changes -> `not_shipped` (a person looks);
     *   - the count the item's figure stands on (standingCount()) has the goods: taken more than ten minutes after `at`, or after `at` and booked after CW
     *     asked, and no other item's stock came onto this one since (lastJoined()). Or a person accepted the question about this same figure and count
     *     ("it already has them"): nothing added -> `returned_pre_count`;
     *   - else NOTHING changes and CW asks for a count, review `orders_only_back` (one per unit, dispatch and figure) -> `needs_count`, when the item was
     *     merged into another since (asked on the kept item), a time cannot be right, that count is not older than `earliest`, the dispatch was booked
     *     against another count (otherCount()), or another item's stock came onto this one after `earliest`;
     *   - otherwise on hand +u at `at` -> `returned`.
     * A unit marked back closes what CW still asked about its dispatch.
     * `returned_pre_count` books a ZERO on-hand row (note pre_count), so the unit's history shows the return. $note (the shop's parcel) is kept as
     * ship()'s. A new try after `needs_count` needs a new key.
     *
     * @param list<string|int> $unitIds
     */
    private function returnOrdersOnly(Caller $caller, string $orderRef, array $unitIds, mixed $at, mixed $earliest, ?string $note, string $idemKey): OpResult
    {
        if ($note !== null && preg_match('/^[\x21-\x7e]{1,64}$/D', $note) !== 1) {
            throw new CwException('bad_request', 'note must be 1-64 printable characters', 400, ['field' => 'note']);
        }
        [$atKey, $earlyKey, $atDb, $earlyT, $earlyBad] = $this->reportedTimes($at, $earliest);
        return $this->unitOperation($caller, 'return', $orderRef, $unitIds, ['at' => $atKey, 'earliest' => $earlyKey] + ($note === null ? [] : ['note' => $note]), $idemKey,
            function (string $orderRef, array $units, array $wanted, string $idemKey) use ($caller, $atDb, $earlyT, $earlyBad, $note): array {
                $nowDb = Clock::db($this->now());
                $shipped = array_filter($units, static fn (array $u): bool => $u['state'] === 'shipped');
                $kept = $this->keptItems(array_column($shipped, 'sku_id'));
                $item = static fn (array $u): int => $kept[(int) $u['sku_id']]
                    ?? throw new \LogicException("orders_only unit {$u['unit_id']} has no item"); // never recorded (HY4, invariant HY12)
                $this->stock->lock(array_map(static fn (array $u): array => [$u['warehouse_id'], $item($u)], $shipped));
                $ships = $this->lastShips($shipped, $orderRef);
                $out = [];
                foreach ($wanted as $id) {
                    $u = $units[$id] ?? null;
                    if ($u === null || $u['state'] !== 'shipped') {
                        $out[] = ['unit_id' => $id, 'result' => $u === null ? 'unknown_unit' : ($u['state'] === 'returned' ? 'already_returned' : 'not_shipped')];
                        continue;
                    }
                    $ship = $ships[strtolower($id)] ?? ['id' => 0, 'pre_count' => false, 'parcel' => null];
                    if ($note !== $ship['parcel'] && preg_match(self::PARCEL_NOTE, (string) $note) === 1 && preg_match(self::PARCEL_NOTE, (string) $ship['parcel']) === 1) {
                        // another parcel's goods (a shop whose links were lost): the ones sent last are with the customer
                        $out[] = ['unit_id' => $id, 'result' => 'not_shipped'];
                        continue;
                    }
                    [$wh, $sku, $sent] = [$u['warehouse_id'], $item($u), $u['dispatched_at']];
                    $this->stock->row($wh, $sku); // locked: no count is booked meanwhile
                    $count = self::standingCount($this->db, $wh, $sku);
                    $ownAt = $count['own_at'] ?? null;
                    $when = $atDb !== null && $atDb > $sent ? $atDb : null;
                    $early = $earlyT instanceof DateTimeImmutable ? max(Clock::db($earlyT), $sent) : $sent;
                    $near = $when === null ? null : Clock::db(Clock::fromDb($when)->modify('+' . Stock::NEAR_COUNT_SEC . ' seconds'));
                    $shipId = $ship['id'];
                    // a question is about one figure: this item's since the last time another item's stock came onto it. After a merge, or its undo, it is
                    // another figure and another question; the old one, open or accepted, says nothing about it
                    [$joinedId, $joined] = $this->lastJoined($sku);
                    $merged = $sku !== $u['sku_id'];
                    $reviewKey = mb_strcut(self::REVIEW_BACK . ":{$u['channel_id']}:{$id}:{$shipId}:{$sku}:{$joinedId}", 0, 191, 'UTF-8');
                    $review = $this->db->one('SELECT id, resolution, CAST(detail AS CHAR) AS detail FROM count_review WHERE dedupe_key = ? FOR UPDATE', [$reviewKey]);
                    $asked = $review === null ? [] : json_decode((string) $review['detail'], true, 512, JSON_THROW_ON_ERROR);
                    if ($review !== null && $review['resolution'] === 'accepted' && (int) ($asked['accepted_count_id'] ?? 0) !== ($count['id'] ?? 0)) {
                        // counted since, or the count it was said of was put back: that answer was about another figure. Its key is retired, so CW can ask again
                        $this->db->exec("UPDATE count_review SET dedupe_key = CONCAT(dedupe_key, '#', id) WHERE id = ?", [(int) $review['id']]);
                        $review = null;
                    }
                    // the count was taken with every item's stock on the figure
                    $whole = $count !== null && ($joined === null || $ownAt > $joined);
                    $answered = $review !== null && ($review['resolution'] === 'accepted' || ($whole && $count['id'] > (int) $asked['ledger_id'] && $ownAt > (string) $asked['event_at']));
                    $other = self::otherCount($ship, $count, $sent);
                    $has = $whole && $near !== null && !$earlyBad && !$other && $ownAt > $near && (!$merged || $joined !== null); // merged without a decision: nobody knows when
                    $why = match (true) {
                        $answered || $has => null,
                        $merged => 'item_merged',
                        $when === null || $earlyBad => 'time_unclear',
                        $other, $ownAt !== null && $early <= $ownAt => 'count_between',
                        $joined !== null && $early <= $joined => 'item_merged',
                        default => null,
                    };
                    if ($why !== null) {
                        $detail = ['unit_id' => $id, 'reason' => $why, 'at' => $atDb, 'earliest' => $early, 'dispatched_at' => $sent, 'counted_at' => $ownAt,
                            'count_id' => $count['id'] ?? 0, 'ship_ledger_id' => $shipId, 'event_at' => $when ?? $nowDb,
                            'ledger_id' => (int) ($this->db->value('SELECT MAX(id) FROM stock_ledger WHERE warehouse_id = ? AND sku_id = ?', [$wh, $sku]) ?? 0)];
                        if ($review === null) {
                            $this->closeQuestion(self::REVIEW_BACK, $u['channel_id'], $id, $shipId, 'moved', "items were joined or taken apart since: asked again on today's item (key {$idemKey})");
                            $this->stock->openCountReview($wh, $sku, self::REVIEW_BACK, null, "{$u['channel_id']}:{$orderRef}:{$id}", $detail, $reviewKey);
                        }
                        $out[] = ['unit_id' => $id, 'result' => 'needs_count'];
                        continue;
                    }
                    $preCount = $answered || $has;
                    // a zero row carries the earlier of the two times: never "stock moved after the count"
                    $effective = $preCount && $count !== null && ($when === null || $count['at'] < $when) ? $count['at'] : $when ?? $nowDb;
                    $this->stock->apply($wh, $sku, 'on_hand', $preCount ? 0 : $u['u'], $this->move('return', $caller, $orderRef, $id, $idemKey, $preCount ? 'pre_count' : null)
                        + ['effective_at' => $effective] + ($note === null ? [] : ['doc_ref' => $note]), true);
                    $this->closeQuestion(self::REVIEW_BACK, $u['channel_id'], $id, $shipId, $preCount ? 'counted' : 'returned', $preCount
                        ? "the item was counted since; unit {$id} of {$orderRef} is back, nothing added (key {$idemKey})"
                        : "no count needed after all; unit {$id} of {$orderRef} is back and on the shelf figure again (key {$idemKey})");
                    $this->closeQuestion(self::REVIEW_RETURN, $u['channel_id'], $id, $shipId, 'returned', "unit {$id} of {$orderRef} was marked back as goods (key {$idemKey})");
                    $this->setUnitState($u['channel_id'], $id, 'returned');
                    $out[] = ['unit_id' => $id, 'result' => $preCount ? 'returned_pre_count' : 'returned'];
                }
                return $out;
            });
    }

    /**
     * RW1: the count an item's figure stands on: the last one booked that was not put back (putting one back gives the figure of before it, and only
     * the last one can be put back). `at` = the time it is booked under, `own_at` = when the item itself was counted (a sheet books a line under an
     * earlier line's time, at most counts.time_window_max_minutes before its own: CT3), `id` = its ledger row. Null: never counted, or every count was
     * put back. No count is booked after the balance's count time, so the read starts there.
     *
     * @return ?array{id: int, at: string, own_at: string}
     */
    public static function standingCount(Db $db, int $warehouseId, int $skuId): ?array
    {
        $r = $db->one('SELECT l.id, l.effective_at, s.counted_at FROM stock_balance b JOIN stock_ledger l FORCE INDEX (ix_stock_ledger_effective) '
            . "ON l.warehouse_id = b.warehouse_id AND l.sku_id = b.sku_id AND l.bucket = 'on_hand' AND l.effective_at <= b.counted_at "
            . 'LEFT JOIN count_sheet_line s ON s.document_id = l.document_id AND s.sku_id = l.sku_id '
            . "WHERE b.warehouse_id = ? AND b.sku_id = ? AND l.movement_type = 'count' AND NOT " . self::COUNT_PUT_BACK . ' ORDER BY l.effective_at DESC, l.id DESC LIMIT 1',
            [$warehouseId, $skuId]);
        return $r === null ? null : ['id' => (int) $r['id'], 'at' => (string) $r['effective_at'], 'own_at' => max((string) $r['effective_at'], (string) ($r['counted_at'] ?? ''))];
    }

    /**
     * RW1: this dispatch was booked against another count than the one the figure stands on now: it took nothing off because a count had it out
     * already, and that count was put back since; or it was told late and taken off although the count, by the item's own time, had it out. The figure
     * is wrong by this unit then: nothing is added or left alone on it, the item is counted.
     *
     * @param array{id: int, pre_count: bool} $ship
     * @param ?array{id: int, own_at: string} $count standingCount()
     */
    private static function otherCount(array $ship, ?array $count, ?string $sent): bool
    {
        $out = $count !== null && $sent !== null && $count['own_at'] >= $sent; // that count was taken after the goods had left
        return $ship['pre_count'] ? !$out : $out && $ship['id'] > $count['id'];
    }

    /**
     * RW4: the last time another item's stock came onto this one: a merge into it, or a merge undone back to it (the decision and its time; 0 and
     * null: never). From the decisions, not the ledger: a merge with nothing to move books no row.
     *
     * @return array{0: int, 1: ?string}
     */
    private function lastJoined(int $skuId): array
    {
        $d = $this->db->one("SELECT id, applied_at FROM match_decision WHERE sku_id = ? AND action IN ('merge_skus', 'split') AND state = 'applied' ORDER BY applied_at DESC, id DESC LIMIT 1", [$skuId]);
        return $d === null ? [0, null] : [(int) $d['id'], (string) $d['applied_at']];
    }

    /**
     * RW4: the item each of these is sold as now: itself, or the one it was merged into (followed to the end). Read FOR SHARE before any balance,
     * the lock order of the commit (OrdersOnlyCodes::resolve): a merge under way is waited for.
     *
     * @param list<?int> $skuIds
     * @return array<int, int> item => the kept item
     */
    private function keptItems(array $skuIds): array
    {
        $ids = array_unique(array_filter($skuIds, is_int(...)));
        sort($ids);
        $out = [];
        foreach ($ids as $id) {
            $kept = $id;
            for ($hop = 0; $hop < OrdersOnlyCodes::MAX_HOPS; $hop++) {
                $into = $this->db->value('SELECT merged_into_sku_id FROM sku WHERE id = ? FOR SHARE', [$kept]);
                if ($into === null) {
                    break;
                }
                $kept = (int) $into;
            }
            $out[$id] = $kept;
        }
        return $out;
    }

    /**
     * A cancel taken back (F7, D46): the site un-ticked a line cancel, so cancelled paid units are
     * allocated again, under each unit's sale-time snapshot (warehouse, item, u), as the inverse of
     * cancel:
     *   - last cancel restockable (or the unit was cancelled while held): allocated +u at its
     *     warehouse ("uncancelled");
     *   - last cancel parked the unit in VERIFY (restockable = false) and nobody has touched it there
     *     since (its verify_recount is still open, no count and no other on_hand row of the item at VERIFY
     *     was booked after it arrived besides other parked units coming and going, and VERIFY still holds
     *     the units): the paired movement back, transfer_out VERIFY -u and transfer_in +u
     *     at its warehouse (noted uncancel_from_verify), then allocated +u, so availability does not
     *     move; the recount is dismissed ("uncancelled_from_verify");
     *   - parked in VERIFY but already dealt with (recount closed, VERIFY counted, moved by hand or short): CW cannot
     *     tell where that unit is now, so VERIFY is left alone, the unit is allocated like a
     *     restockable one and a count_review `uncancel_after_verify` at its warehouse asks a person to
     *     reconcile ("uncancelled_after_verify");
     *   - last cancel wrote the unit off (CW-1180, NR4-NR5: stock.cancel_not_restockable = write_off): the write-off
     *     taken back at its warehouse (on_hand +u, a `write_off` noted uncancel_from_write_off, no cost of its own),
     *     then allocated +u, so availability does not move (result "uncancelled", outcome "write_off_taken_back"); when
     *     the item was counted at that warehouse since, on_hand is left alone, the unit is allocated and a count_review
     *     `uncancel_after_write_off` asks a person to look (result "uncancelled_after_verify", outcome "after_write_off":
     *     NR10, results the shops' connectors know). What the LAST cancel did decides, whatever the setting says now;
     *   - sold while its listing was unlinked, linked since: adopted with today's link, as a commit
     *     without a hold would (R4: the listing rows are read FOR SHARE before any balance);
     *   - not cancelled: a stored per-unit result, nothing changes (not_cancelled, shipped, ...).
     * Either way the unit's verify recount key is retired (suffixed #id), so a later cancel to VERIFY
     * opens a fresh recount. Where an uncancel lowered availability and left a strict/stopped item
     * below zero: oversell_event `uncancel_short` (shortfall = min(those units, -available)), like a
     * commit without a hold; listed under `oversell` in the answer.
     *
     * @param list<string|int> $unitIds
     */
    public function uncancel(Caller $caller, string $orderRef, array $unitIds, string $idemKey): OpResult
    {
        return $this->unitOperation($caller, 'uncancel', $orderRef, $unitIds, [], $idemKey,
            function (string $orderRef, array $units, array $wanted, string $idemKey, array $ctx) use ($caller): array {
                /** @var array{id: int, code: string, mode: string, ttl: int, warehouse_id: int} $ch */
                $ch = $ctx['channel'];
                $resId = (int) $ctx['reservation']['id'];
                $verify = $this->stock->warehouseId('VERIFY');
                $cancelled = array_filter($units, static fn (array $u): bool => $u['state'] === 'cancelled');
                $unlinked = array_filter($cancelled, static fn (array $u): bool => $u['sku_id'] === null);
                $links = $this->linksNow(array_values(array_unique(array_map(static fn (array $u): int => $u['listing_id'], $unlinked))));
                $last = $this->lastCancels($ch['id'], $verify, array_values(array_map(static fn (array $u): string => $u['unit_id'],
                    array_filter($cancelled, static fn (array $u): bool => $u['sku_id'] !== null))));
                $pairs = [];
                foreach ($cancelled as $u) {
                    $sku = $u['sku_id'] ?? ($links[$u['listing_id']]['sku_id'] ?? null);
                    if ($sku === null) {
                        continue;
                    }
                    $pairs[] = [$u['warehouse_id'], $sku];
                    if ($last[strtolower($u['unit_id'])]['parked'] ?? false) {
                        $pairs[] = [$verify, $sku];
                    }
                }
                $this->stock->lock($pairs);
                $skus = $this->lockSkus(array_column($pairs, 1));
                // NR5 (the final review of f3a7ed0, M5): the latest count of each balance with written-off units, read ONCE under its lock
                // (from the earliest of their write-offs on), never once per unit; each unit is then judged against it
                $since = [];
                foreach ($cancelled as $u) {
                    $c = $last[strtolower($u['unit_id'])] ?? null;
                    if ($c !== null && $c['written_off'] && $u['sku_id'] !== null) {
                        $k = Stock::key($u['warehouse_id'], (int) $u['sku_id']);
                        $since[$k] = min($since[$k] ?? PHP_INT_MAX, (int) $c['written_id']);
                    }
                }
                $latestCount = [];
                foreach ($since as $k => $from) {
                    [$wh, $sku] = array_map('intval', explode(':', $k));
                    $id = $this->db->value("SELECT id FROM stock_ledger WHERE warehouse_id = ? AND sku_id = ? AND id > ? AND movement_type = 'count' "
                        . 'ORDER BY id DESC LIMIT 1', [$wh, $sku, $from]);
                    $latestCount[$k] = $id === null ? null : (int) $id;
                }
                $now = Clock::db($this->now());
                $fallen = []; // balance => central units allocated without coming back from VERIFY
                $out = [];
                foreach ($wanted as $id) {
                    $u = $units[$id] ?? null;
                    if ($u === null) {
                        $out[] = ['unit_id' => $id, 'result' => 'unknown_unit'];
                        continue;
                    }
                    if ($u['state'] !== 'cancelled') {
                        $out[] = ['unit_id' => $id, 'result' => $u['state'] === 'allocated' ? 'not_cancelled' : $u['state']];
                        continue;
                    }
                    $sku = $u['sku_id'];
                    $size = $u['u'];
                    $note = null;
                    if ($sku === null && isset($links[$u['listing_id']])) {
                        // Cancelled while unlinked, linked since: today's link, as a commit without a hold.
                        ['sku_id' => $sku, 'u' => $size] = $links[$u['listing_id']];
                        $note = 'adopted: listing ' . $u['listing_id'];
                        $this->db->exec('UPDATE reservation_unit SET sku_id = ?, units_per_item = ? WHERE channel_id = ? AND unit_id = ?',
                            [$sku, $size, $u['channel_id'], $id]);
                    }
                    $this->setUnitState($u['channel_id'], $id, 'allocated');
                    $result = 'uncancelled';
                    $outcome = null;
                    if ($sku !== null) {
                        $wh = $u['warehouse_id'];
                        $c = $last[strtolower($u['unit_id'])] ?? null;
                        $back = false;
                        if ($c !== null && $c['parked']) {
                            [$back, $result] = $this->uncancelFromVerify($caller, $orderRef, $u, $id, $c, $verify, $now, $idemKey);
                            $note = $back ? null : 'after_verify';
                        } elseif ($c !== null && $c['written_off']) {
                            [$back, $result, $outcome] = $this->uncancelFromWriteOff($caller, $orderRef, $u, $id, $c, $now, $idemKey,
                                $latestCount[Stock::key($wh, $sku)] ?? null);
                            $note = $back ? null : 'after_write_off';
                        }
                        $this->stock->apply($wh, $sku, 'allocated', $size, $this->move('uncancel', $caller, $orderRef, $id, $idemKey, $note));
                        if (!$back) {
                            $k = Stock::key($wh, $sku);
                            $fallen[$k] = ($fallen[$k] ?? 0) + $size;
                        }
                    }
                    $out[] = ['unit_id' => $id, 'result' => $result] + ($outcome === null ? [] : ['outcome' => $outcome]);
                }
                return ['units' => $out, 'oversell' => $this->flagUncancelShort($ch, $resId, $orderRef, $fallen, $skus, $idemKey)];
            });
    }

    /**
     * One parked unit of an uncancel (D46), under the locks of its balance and of its VERIFY balance:
     * moves it back from VERIFY when it is untouched there, else opens the count review. Returns
     * [moved back, per-unit result]. Retires the unit's recount key either way.
     *
     * @param array{channel_id: int, unit_id: string, listing_id: int, sku_id: ?int, u: int, warehouse_id: int, state: string, dispatched_at: ?string} $u
     * @param array{cancel_id: int, parked: bool, arrived_id: ?int} $c the unit's last cancel
     * @return array{0: bool, 1: string}
     */
    private function uncancelFromVerify(Caller $caller, string $orderRef, array $u, string $id, array $c, int $verify, string $now, string $idemKey): array
    {
        $sku = (int) $u['sku_id'];
        $review = $this->db->one('SELECT id, status, dedupe_key FROM count_review WHERE dedupe_key = ? FOR UPDATE',
            [mb_strcut("verify:{$u['channel_id']}:{$id}", 0, 191, 'UTF-8')]);
        $at = $this->stock->row($verify, $sku);
        // A count booked at VERIFY after the unit arrived (whatever its counted_at) replaced the figure
        // the unit was part of (D42, R13). Ledger ids of one balance follow its lock, so commit order.
        $countedAfter = $this->db->value(
            "SELECT id FROM stock_ledger WHERE warehouse_id = ? AND sku_id = ? AND id > ? AND movement_type = 'count' ORDER BY id LIMIT 1",
            [$verify, $sku, (int) $c['arrived_id']],
        );
        // Any other on_hand row at (VERIFY, item) since the unit arrived, except other parked units coming
        // in (cancel_not_restockable) and going back (uncancel_from_verify): a person settled VERIFY by hand
        // (D37: write_off, or transfer_out/transfer_in) without closing the recounts, and CW cannot tell whose
        // unit they moved, so it does not guess that this one is still there (D46, review fix).
        $movedAfter = $countedAfter !== null ? null : $this->db->value(
            "SELECT id FROM stock_ledger WHERE warehouse_id = ? AND sku_id = ? AND id > ? AND bucket = 'on_hand' AND movement_type <> 'count' "
            . "AND NOT (movement_type = 'transfer_in' AND note <=> 'cancel_not_restockable') "
            . "AND NOT (movement_type = 'transfer_out' AND note <=> 'uncancel_from_verify') ORDER BY id LIMIT 1",
            [$verify, $sku, (int) $c['arrived_id']],
        );
        $why = match (true) {
            $review === null || $review['status'] !== 'open' => 'recount_closed',
            $countedAfter !== null => 'verify_counted',
            $movedAfter !== null => 'verify_moved',
            $at['on_hand'] < $u['u'] => 'verify_short',
            default => null,
        };
        if ($review !== null) {
            // A later cancel to VERIFY must open a fresh recount, not find this one by its key (D17).
            $retired = mb_strcut((string) $review['dedupe_key'], 0, 160, 'UTF-8') . '#' . $review['id'];
            if ($why === null) {
                $this->db->exec("UPDATE count_review SET status = 'dismissed', resolution = 'uncancelled', resolved_at = ?, note = ?, dedupe_key = ? WHERE id = ?",
                    [$now, mb_strcut("unit {$id} of order {$orderRef} was un-cancelled and moved back from VERIFY (key {$idemKey})", 0, 500, 'UTF-8'),
                        $retired, (int) $review['id']]);
            } else {
                $this->db->exec('UPDATE count_review SET dedupe_key = ? WHERE id = ?', [$retired, (int) $review['id']]);
            }
        }
        if ($why === null) {
            $booked = ['effective_at' => $now]; // booking time (D45), as the cancel's move into VERIFY
            $this->stock->apply($verify, $sku, 'on_hand', -$u['u'],
                $this->move('transfer_out', $caller, $orderRef, $id, $idemKey, 'uncancel_from_verify') + $booked);
            $this->stock->apply($u['warehouse_id'], $sku, 'on_hand', $u['u'],
                $this->move('transfer_in', $caller, $orderRef, $id, $idemKey, 'uncancel_from_verify') + $booked);
            return [true, 'uncancelled_from_verify'];
        }
        $this->stock->openCountReview($u['warehouse_id'], $sku, 'uncancel_after_verify', null, "{$u['channel_id']}:{$orderRef}:{$id}",
            ['order_ref' => $orderRef, 'unit_id' => $id, 'units' => $u['u'], 'reason' => $why, 'verify_on_hand' => $at['on_hand'],
                'verify_count_ledger_id' => $countedAfter === null ? null : (int) $countedAfter,
                'verify_moved_ledger_id' => $movedAfter === null ? null : (int) $movedAfter, 'arrived_ledger_id' => $c['arrived_id'],
                'verify_review_id' => $review === null ? null : (int) $review['id'], 'verify_review_status' => $review['status'] ?? null],
            "uncancel_verify:{$u['channel_id']}:{$c['cancel_id']}");
        return [false, 'uncancelled_after_verify'];
    }

    /**
     * One written-off unit of an uncancel (CW-1180, NR4-NR5), under the lock of its balance: the exact inverse of its cancel's write-off
     * when nothing has replaced the figure since, else a count review. Returns [taken back, per-unit result, outcome] (NR10: a result the
     * shops' connectors know, the outcome an additive field beside it).
     *
     *  - taken back (result "uncancelled", outcome "write_off_taken_back"): on_hand +u at the unit's warehouse, a `write_off` row noted uncancel_from_write_off, at
     *    booking time (D45), WITHOUT a cost of its own: every average CW keeps (the stock value's, CostHints::average, CostEngine's start price)
     *    counts each on-hand rise that carries a cost as a purchase, and a write-off (a fall) is in none of them, so a take-back with a cost
     *    would move the average the cancel never moved. The unit comes back at the value it left at: on hand x the same average. The caller then
     *    books allocated +u: availability does not move (never an oversell);
     *  - not taken back (result "uncancelled_after_verify": the shops' "a person should look", outcome "after_write_off"): the item was counted at that warehouse after the write-off (a `count` row booked
     *    after it, whatever its counted_at: the count replaced the figure the write-off was part of, as D46's verify_counted), or the
     *    write-off is not the unit's own figure (another balance or size than its snapshot: never guessed at). CW leaves on_hand alone; the
     *    caller allocates +u (availability lower than the shelf until a person acts, never higher) and a count_review
     *    `uncancel_after_write_off` at the unit's warehouse asks a person to look (deduplicated per cancel).
     *
     * @param array{channel_id: int, unit_id: string, listing_id: int, sku_id: ?int, u: int, warehouse_id: int, state: string, dispatched_at: ?string} $u
     * @param array{cancel_id: int, written_id: ?int, written_wh: ?int, written_sku: ?int, written_qty: ?int, written_cost: ?string} $c the unit's last cancel
     * @param ?int $latestCount the id of the balance's latest count after the earliest write-off of this call (read once under the lock)
     * @return array{0: bool, 1: string, 2: string}
     */
    private function uncancelFromWriteOff(Caller $caller, string $orderRef, array $u, string $id, array $c, string $now, string $idemKey,
        ?int $latestCount): array
    {
        $sku = (int) $u['sku_id'];
        $wh = $u['warehouse_id'];
        $own = $c['written_wh'] === $wh && $c['written_sku'] === $sku && $c['written_qty'] === -$u['u'];
        // A count booked at the unit's warehouse after the write-off: ledger ids of one balance follow its lock, so commit order (as D46). The
        // balance's latest count is read once per call under its lock (M5); counted since = it comes after this unit's write-off.
        $counted = $own && $latestCount !== null && $latestCount > (int) $c['written_id'] ? $latestCount : null;
        if ($own && $counted === null) {
            $this->stock->apply($wh, $sku, 'on_hand', $u['u'],
                $this->move('write_off', $caller, $orderRef, $id, $idemKey, self::NOTE_WRITE_OFF_BACK) + ['effective_at' => $now]);
            return [true, 'uncancelled', self::OUTCOME_TAKEN_BACK];
        }
        $this->stock->openCountReview($wh, $sku, 'uncancel_after_write_off', null, "{$u['channel_id']}:{$orderRef}:{$id}",
            ['order_ref' => $orderRef, 'unit_id' => $id, 'units' => $u['u'], 'reason' => $own ? 'counted_since' : 'not_its_figure',
                'write_off_ledger_id' => $c['written_id'], 'write_off_cost' => $c['written_cost'], 'count_ledger_id' => $counted === null ? null : (int) $counted],
            "uncancel_write_off:{$u['channel_id']}:{$c['cancel_id']}");
        // the shops' "a person should look" answer (NR10: the intent is the one of uncancelled_after_verify), the precise outcome beside it
        return [false, 'uncancelled_after_verify', self::OUTCOME_AFTER_WRITE_OFF];
    }

    /**
     * The oversell flags of an uncancel (D46): per balance whose availability the uncancel lowered,
     * a strict/stopped item left below zero -> one oversell_event `uncancel_short`, shortfall =
     * min(units, -available), deduplicated per call. Stock::flush() leaves these to this method
     * ('uncancel' is UNFLAGGED there).
     *
     * @param array{id: int, code: string, mode: string, ttl: int, warehouse_id: int} $ch
     * @param array<string, int> $fallen balance key => central units
     * @param array<int, array{code: string, policy: string}> $skus
     * @return list<array{sku_code: string, kind: string, shortfall: int, available_after: int}>
     */
    private function flagUncancelShort(array $ch, int $resId, string $orderRef, array $fallen, array $skus, string $idemKey): array
    {
        $oversell = [];
        ksort($fallen, SORT_STRING);
        // CW-1279 (B2; PLAN s6.4): the shops' figure, here plus the bond the channel shows (read after the balance locks)
        $shown = $fallen === [] ? [] : $this->shownOnHand($ch, $ch['warehouse_id'], array_map(static fn (string $k): int => (int) explode(':', $k)[1], array_keys($fallen)));
        foreach ($fallen as $k => $units) {
            [$wh, $sku] = array_map('intval', explode(':', $k));
            $policy = $skus[$sku]['policy'];
            $avail = $this->stock->available($wh, $sku) + ($wh === $ch['warehouse_id'] ? ($shown[$sku] ?? 0) : 0);
            if (!in_array($policy, ['strict', 'stopped'], true) || $avail >= 0) {
                continue; // legacy: today's behaviour; backorder: below zero is intended
            }
            $shortfall = min($units, -$avail);
            $this->db->exec(
                'INSERT INTO oversell_event (warehouse_id, sku_id, channel_id, reservation_id, order_ref, kind, shortfall, available_after, detail, dedupe_key) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE id = id',
                [$wh, $sku, $ch['id'], $resId, $orderRef, 'uncancel_short', $shortfall, $avail,
                    Idempotency::json(['policy' => $policy, 'uncancelled_units' => $units, 'channel_mode' => $ch['mode']]),
                    mb_strcut("uncancel:{$ch['id']}:{$wh}:{$sku}:" . substr(hash('sha256', $idemKey), 0, 24) . ":{$orderRef}", 0, 191, 'UTF-8')],
            );
            $oversell[] = ['sku_code' => $skus[$sku]['code'], 'kind' => 'uncancel_short', 'shortfall' => $shortfall, 'available_after' => $avail];
        }
        return $oversell;
    }

    /**
     * Shared skeleton of the per-unit operations: lock the reservation, load its units, let $fn
     * lock balances and apply, flush the feed.
     *
     * $fn gets (order_ref, units, wanted ids, key, ['channel' => ..., 'reservation' => ...]) and returns
     * the per-unit results as a list, or ['units' => list, ...more body keys] (uncancel adds `oversell`).
     *
     * @param list<string|int> $unitIds
     * @param array<string, mixed> $extra request fields besides order_ref/unit_ids
     * @param callable(string, array<string, array<string, mixed>>, list<string>, string, array<string, mixed>): array<int|string, mixed> $fn
     */
    private function unitOperation(Caller $caller, string $op, string $orderRef, array $unitIds, array $extra, string $idemKey, callable $fn): OpResult
    {
        $ch = $this->channel($caller);
        if ($ch['kind'] === ChannelKind::ORDERS_ONLY && !in_array($op, ['cancel', 'ship', 'unship', 'return'], true)) {
            self::refuseOrdersOnly($ch, $op);
        }
        $orderRef = self::ref($orderRef);
        $wanted = self::unitIds($unitIds);
        return $this->idem->run(
            $caller, $idemKey, 'reservation.' . $op, '/v1/reservations/' . $orderRef . '/' . $op,
            ['order_ref' => $orderRef, 'unit_ids' => $wanted] + $extra, 'reservation', $orderRef,
            function (Db $db) use ($op, $ch, $orderRef, $wanted, $idemKey, $fn): OpResult {
                $ch = $this->lockedChannel($ch);
                $res = $this->lockReservation($ch['id'], $orderRef);
                if ($res === null) {
                    throw new CwException('unknown_order', 'CW has no reservation for this order yet', 404);
                }
                if ($op !== 'cancel' && $res['status'] !== 'committed') {
                    // ship / unship / return / uncancel concern paid units; the commit is still on its
                    // way (the site's outbox sends it first). Not stored, so the same key works later (D36).
                    throw new CwException('not_committed', 'order ' . $orderRef . ' is not paid yet (commit first)', 409);
                }
                $units = $this->unitsOf($res['id'], $wanted);
                $out = $fn($orderRef, $units, $wanted, $idemKey, ['channel' => $ch, 'reservation' => $res]);
                // CW-1193 (RV1): a unit of the order changed (its state, its item or its pack size): the hold's revision moves
                $shape = static fn (array $us): array => array_map(static fn (array $u): array => [$u['state'], $u['sku_id'], $u['u'], $u['dispatched_at']], $us);
                if ($shape($units) !== $shape($this->unitsOf($res['id'], $wanted))) {
                    $this->db->exec('UPDATE reservation SET revision = revision + 1 WHERE id = ?', [$res['id']]);
                }
                if ($ch['kind'] === ChannelKind::ORDERS_ONLY && in_array($op, ['cancel', 'unship'], true)) {
                    $this->closeCancelledOrderExceptions($ch['id'], $orderRef, $idemKey); // HY5: every unit of the order cancelled
                }
                $more = [];
                if (!array_is_list($out)) {
                    $more = $out;
                    $out = $more['units'];
                    unset($more['units']);
                }
                $this->stock->flush();
                return OpResult::of(200, ['order_ref' => $orderRef, 'status' => $res['status'], 'units' => $out] + $more);
            },
        );
    }

    // ==========================================================================================
    // opening orders (§8.1)
    // ==========================================================================================

    /**
     * Sends a site's paid-not-shipped units at T0 as committed reservations (origin=opening).
     * Accepted until a call with $final = true is accepted (large sites send several batches; the
     * connector sends the final one only after every earlier batch answered 200, R1). Orders
     * already committed are skipped. All balances are locked once, in order, before any is changed.
     *
     * $t0 = {at, last_order_id, last_stock_log_id|null} (§8.1 watermarks, R12): stored once, by
     * any batch; a later batch with other values gets 409 t0_mismatch; the final batch is refused
     * (409 t0_required, not stored) while no T0 is recorded.
     *
     * Locking (R1): after the idempotency claim, the channel's channel_opening row FOR UPDATE, so
     * opening calls of one site run one at a time and the marker is read and written under that
     * lock. The channel row itself is never locked here: every site transaction holds an S lock on
     * it (FK checks), so an X lock on it after other locks deadlocked with the site's own writes.
     *
     * @param list<array{order_ref: string|int, lines: list<array<string, mixed>>}> $orders
     * @param array<string, mixed>|null $t0
     */
    public function openingOrders(Caller $caller, array $orders, bool $final, string $idemKey, ?array $t0 = null): OpResult
    {
        $ch = $this->channel($caller);
        self::refuseOrdersOnly($ch, 'opening_orders');
        if ($orders === [] || !array_is_list($orders)) {
            throw new CwException('bad_orders', 'orders must be a non-empty list', 400);
        }
        $t0n = $t0 === null ? null : self::normaliseT0($t0);
        $norm = [];
        $units = 0;
        $seenUnits = [];
        foreach ($orders as $i => $o) {
            if (!is_array($o)) {
                throw new CwException('bad_orders', "orders[{$i}] must be an object", 400);
            }
            $ref = self::ref(is_int($o['order_ref'] ?? null) ? (string) $o['order_ref'] : (string) ($o['order_ref'] ?? ''));
            if (isset($norm[$ref])) {
                throw new CwException('bad_orders', "order {$ref} appears twice", 400);
            }
            $lines = self::normaliseLines($o['lines'] ?? null);
            foreach ($lines as $l) {
                foreach ($l['unit_ids'] as $u) {
                    if (isset($seenUnits[$u])) {
                        throw new CwException('duplicate_unit', "unit {$u} appears in two orders", 400);
                    }
                    $seenUnits[$u] = true;
                    $units++;
                }
            }
            $norm[$ref] = $lines;
        }
        if ($units > self::MAX_UNITS) {
            throw new CwException('too_many_units', 'send at most ' . self::MAX_UNITS . ' units per call (final=false for all but the last)', 413);
        }
        ksort($norm, SORT_STRING);
        $variants = [];
        foreach ($norm as $lines) {
            foreach ($lines as $l) {
                $variants[$l['variant_id']] = true;
            }
        }
        $this->ensureListings($ch['id'], array_map('strval', array_keys($variants)));

        $request = ['orders' => $norm, 'final' => $final] + ($t0n === null ? [] : ['t0' => $t0n]);
        return $this->idem->run(
            $caller, $idemKey, 'reservation.opening_orders', '/v1/opening_orders', $request,
            'channel', $ch['code'],
            function (Db $db) use ($caller, $ch, $norm, $final, $idemKey, $t0n): OpResult {
                // Lock order (R1): claim -> the channel's sellable row (CW-1279 BW60) -> channel_opening -> reservations -> balances -> skus -> feed clock.
                $ch = $this->lockedChannel($ch);
                $db->exec('INSERT INTO channel_opening (channel_id) VALUES (?) ON DUPLICATE KEY UPDATE channel_id = channel_id', [$ch['id']]);
                $opening = $db->one(
                    'SELECT t0_at, t0_last_order_id, t0_last_stock_log_id, opening_orders_at FROM channel_opening WHERE channel_id = ? FOR UPDATE',
                    [$ch['id']],
                );
                if ($opening === null) {
                    throw new \RuntimeException('channel_opening row could not be created');
                }
                if ($opening['opening_orders_at'] !== null) {
                    return OpResult::of(409, ['error' => 'opening_orders_done', 'message' => 'opening orders were already accepted',
                        'opening_orders_at' => Clock::iso((string) $opening['opening_orders_at'])]);
                }
                $stored = $opening['t0_at'] === null ? null : ['at' => (string) $opening['t0_at'],
                    'last_order_id' => (int) $opening['t0_last_order_id'],
                    'last_stock_log_id' => $opening['t0_last_stock_log_id'] === null ? null : (int) $opening['t0_last_stock_log_id']];
                if ($t0n !== null) {
                    Clock::checkWindow(Clock::fromDb($t0n['at']), 't0.at', $this->now(), self::EVENT_MAX_AGE_SEC);
                    if ($stored !== null && $stored !== $t0n) {
                        return OpResult::of(409, ['error' => 't0_mismatch', 'message' => 'T0 watermarks were already recorded with other values',
                            't0' => self::t0Body($stored)]);
                    }
                }
                if ($final && $stored === null && $t0n === null) {
                    throw new CwException('t0_required', 'the final opening batch needs t0 {at, last_order_id, last_stock_log_id} (none recorded yet)', 409);
                }

                // Lock order: every reservation row, then every balance (sorted), then skus.
                $reservations = [];
                foreach (array_keys($norm) as $ref) {
                    $reservations[$ref] = $this->lockReservation($ch['id'], (string) $ref);
                }
                $plans = [];
                $pairs = [];
                $skipped = 0;
                foreach ($norm as $ref => $lines) {
                    $res = $reservations[$ref];
                    if ($res !== null && $res['status'] === 'committed') {
                        $skipped++;
                        continue;
                    }
                    $plan = $this->planCommit($ch, $res, $lines);
                    if ($plan instanceof OpResult) {
                        return OpResult::of($plan->status, $plan->body + ['order_ref' => (string) $ref]);
                    }
                    $plans[$ref] = $plan;
                    array_push($pairs, ...$plan['pairs']);
                }
                $this->stock->lock($pairs);
                $skus = $this->lockSkus(array_column($pairs, 1));
                $oversell = 0;
                foreach ($plans as $ref => $plan) {
                    // One feed flush at the end: the feed clock is the last lock (D39), and each
                    // further order still inserts a reservation row (FK -> channel).
                    $r = $this->applyCommit($caller, $ch, (string) $ref, $reservations[$ref], $norm[$ref], 'opening', $plan, $skus, $idemKey, false);
                    $oversell += count($r->body['oversell']);
                }
                // The marker and T0 are written under the channel_opening lock and before the
                // flush, so the feed clock stays the last lock taken (D39).
                if ($t0n !== null && $stored === null) {
                    $db->exec('UPDATE channel_opening SET t0_at = ?, t0_last_order_id = ?, t0_last_stock_log_id = ? WHERE channel_id = ?',
                        [$t0n['at'], $t0n['last_order_id'], $t0n['last_stock_log_id'], $ch['id']]);
                    $stored = $t0n;
                }
                if ($final) {
                    $db->exec('UPDATE channel_opening SET opening_orders_at = ? WHERE channel_id = ?', [Clock::db($this->now()), $ch['id']]);
                }
                $this->stock->flush();
                return OpResult::of(200, ['result' => 'accepted', 'orders' => count($norm), 'committed' => count($plans),
                    'already_committed' => $skipped, 'oversell_events' => $oversell, 'final' => $final,
                    't0' => $stored === null ? null : self::t0Body($stored)]);
            },
        );
    }

    /**
     * @param array<string, mixed> $t0
     * @return array{at: string, last_order_id: int, last_stock_log_id: ?int} (at as a DB time)
     */
    private static function normaliseT0(array $t0): array
    {
        $id = static function (mixed $v, string $field, bool $nullable): ?int {
            if ($v === null && $nullable) {
                return null;
            }
            if (!is_int($v) || $v < 0) {
                throw new CwException('bad_t0', "t0.{$field} must be an integer >= 0" . ($nullable ? ' or null' : ''), 400, ['field' => "t0.{$field}"]);
            }
            return $v;
        };
        if (!array_key_exists('at', $t0) || !array_key_exists('last_order_id', $t0) || !array_key_exists('last_stock_log_id', $t0)) {
            throw new CwException('bad_t0', 't0 needs at, last_order_id and last_stock_log_id (null when the site has no ERP stock feed)', 400);
        }
        return ['at' => Clock::db(Clock::parse($t0['at'], 't0.at')), 'last_order_id' => $id($t0['last_order_id'], 'last_order_id', false),
            'last_stock_log_id' => $id($t0['last_stock_log_id'], 'last_stock_log_id', true)];
    }

    /** @param array{at: string, last_order_id: int, last_stock_log_id: ?int} $t0 @return array<string, mixed> */
    private static function t0Body(array $t0): array
    {
        return ['at' => Clock::iso($t0['at']), 'last_order_id' => $t0['last_order_id'], 'last_stock_log_id' => $t0['last_stock_log_id']];
    }

    // ==========================================================================================
    // a landing page in an order: a website bug (docs/decisions.md LP7)
    // ==========================================================================================

    /**
     * The lines of an order that name a LANDING PAGE (channel_listing.status landing: not a product, LP1) go to the website-bug list,
     * one landing_order row per order and landing page, in the caller's transaction. Nothing else changes: the line is an unlinked
     * line like any other (no bucket moves, no refusal, the same answer to the site). A later call of the same order adds what it
     * knows (the reservation, the units, that it was paid). A payment that comes after a person settled the row while the order was
     * not paid opens it again (`reopened` in the audit row): a paid order is the one that needs fixing.
     *
     * @param list<array{variant_id: string, qty: int, unit_ids: list<string>}> $lines
     */
    private function flagLandingLines(int $channelId, string $orderRef, ?int $resId, array $lines, string $seenIn): void
    {
        $units = [];
        foreach ($lines as $line) {
            $k = mb_strtolower((string) $line['variant_id']);
            $units[$k] = ($units[$k] ?? 0) + count($line['unit_ids']);
        }
        if ($units === []) {
            return;
        }
        $variants = array_values(array_unique(array_map(static fn (array $l): string => (string) $l['variant_id'], $lines)));
        $landing = $this->db->all("SELECT id, external_variant_id FROM channel_listing WHERE channel_id = ? AND status = 'landing' AND external_variant_id IN ("
            . implode(',', array_fill(0, count($variants), '?')) . ') ORDER BY id', [$channelId, ...$variants]);
        $paid = $seenIn === 'reserve' ? 0 : 1;
        foreach ($landing as $l) {
            $n = max(1, (int) ($units[mb_strtolower((string) $l['external_variant_id'])] ?? 1));
            $old = $this->db->one('SELECT id, status, paid, units FROM landing_order WHERE channel_id = ? AND order_ref = ? AND listing_id = ? FOR UPDATE',
                [$channelId, $orderRef, (int) $l['id']]);
            if ($old === null) {
                $id = $this->db->insert('INSERT INTO landing_order (channel_id, order_ref, listing_id, reservation_id, seen_in, units, paid) VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [$channelId, $orderRef, (int) $l['id'], $resId, $seenIn, $n, $paid]);
                Audit::write($this->db, Caller::system('reservations'), 'landing_order.flag', 'landing_order', (string) $id, null,
                    ['order_ref' => $orderRef, 'listing_id' => (int) $l['id'], 'variant_id' => (string) $l['external_variant_id'], 'units' => $n, 'seen_in' => $seenIn]);
                continue;
            }
            $reopen = $paid === 1 && (int) $old['paid'] === 0 && $old['status'] !== 'open';
            $this->db->exec('UPDATE landing_order SET reservation_id = COALESCE(reservation_id, ?), units = GREATEST(units, ?), paid = GREATEST(paid, ?)'
                . ($reopen ? ", status = 'open', resolution = NULL, resolved_by = NULL, resolved_at = NULL" : '') . ' WHERE id = ?', [$resId, $n, $paid, (int) $old['id']]);
            if ($reopen) {
                Audit::write($this->db, Caller::system('reservations'), 'landing_order.reopened', 'landing_order', (string) $old['id'], null,
                    ['order_ref' => $orderRef, 'was' => $old['status'], 'why' => 'paid after it was settled']);
            }
        }
    }

    /**
     * The OPEN orders of a website product that has just been marked a landing page (DecisionService `landing`, LP7; Codex review R1):
     * every reservation with a unit of it still held or allocated goes to the website-bug list, one row per order (the units it holds,
     * paid when committed), unless the order is there already. Nothing else changes: a unit sold while the product was linked keeps
     * the item it was sold under (I14) and a person sorts the order out from the list. In the caller's transaction.
     *
     * @return int the orders added to the list
     */
    public function flagOpenOrdersOf(int $listingId): int
    {
        $n = 0;
        foreach ($this->db->all("SELECT r.id, r.channel_id, r.order_ref, CAST(r.status AS CHAR) AS status, COUNT(*) AS units FROM reservation_unit u "
            . "JOIN reservation r ON r.id = u.reservation_id WHERE u.listing_id = ? AND u.state IN ('held', 'allocated') GROUP BY r.id, r.channel_id, r.order_ref, r.status "
            . 'ORDER BY r.id', [$listingId]) as $r) {
            if ($this->db->value('SELECT id FROM landing_order WHERE channel_id = ? AND order_ref = ? AND listing_id = ?', [(int) $r['channel_id'], (string) $r['order_ref'], $listingId]) !== null) {
                continue;
            }
            $paid = $r['status'] === 'committed';
            $id = $this->db->insert('INSERT INTO landing_order (channel_id, order_ref, listing_id, reservation_id, seen_in, units, paid) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [(int) $r['channel_id'], (string) $r['order_ref'], $listingId, (int) $r['id'], $paid ? 'commit' : 'reserve', max(1, (int) $r['units']), $paid ? 1 : 0]);
            Audit::write($this->db, Caller::system('reservations'), 'landing_order.flag', 'landing_order', (string) $id, null,
                ['order_ref' => (string) $r['order_ref'], 'listing_id' => $listingId, 'units' => (int) $r['units'], 'seen_in' => 'mark']);
            $n++;
        }
        return $n;
    }

    // ==========================================================================================
    // adopting units sold while their listing was unlinked (R4)
    // ==========================================================================================

    /**
     * Brings into the buckets the units a listing sold while it was unlinked, once it is linked.
     * Such units were recorded with sku NULL (§2.3 holding ledger) and would otherwise stay outside
     * the buckets for ever: their dispatch would never lower on_hand, their return never raise it.
     *
     * Runs INSIDE the transaction that links the listing (the DecisionService's, or any repair
     * sweep), after the channel_listing row was changed, and as its last stock step: it locks the
     * units' reservations (by order_ref, the order openingOrders uses), then the balances, sets
     * each held/allocated unit's sku and u to the link, books held/allocated +u (movement `adopt`,
     * per unit, so invariant 4 holds), flags a protected item pushed below zero (adopt_short, R6)
     * and writes the feed. The unit keeps the warehouse recorded at sale time (D13). Shipped,
     * returned, cancelled and released units are left alone (a count settles shipped ones).
     * Idempotent: a second call finds nothing to adopt.
     *
     * @return array{adopted: int, held: int, allocated: int, sku_code: ?string}
     */
    public function adoptUnlinkedUnits(Caller $caller, int $listingId): array
    {
        if (!$this->db->inTransaction()) {
            throw new \LogicException('adoptUnlinkedUnits runs inside the transaction that links the listing');
        }
        $none = ['adopted' => 0, 'held' => 0, 'allocated' => 0, 'sku_code' => null];
        $l = $this->db->one(
            'SELECT cl.channel_id, cl.sku_id, cl.units_per_item, cl.status, s.code FROM channel_listing cl '
            . 'LEFT JOIN sku s ON s.id = cl.sku_id WHERE cl.id = ?',
            [$listingId],
        );
        if ($l === null || $l['sku_id'] === null || !in_array($l['status'], ['mapped', 'quarantined'], true)) {
            return $none;
        }
        $channelId = (int) $l['channel_id'];
        $sku = (int) $l['sku_id'];
        $u = (int) $l['units_per_item'];
        $refs = array_map('strval', $this->db->column(
            "SELECT DISTINCT r.order_ref FROM reservation_unit ru JOIN reservation r ON r.id = ru.reservation_id "
            . "WHERE ru.listing_id = ? AND ru.sku_id IS NULL AND ru.state IN ('held', 'allocated')",
            [$listingId],
        ));
        if ($refs === []) {
            return $none + ['sku_code' => (string) $l['code']];
        }
        sort($refs, SORT_STRING);
        foreach ($refs as $ref) {
            $this->lockReservation($channelId, $ref);
        }
        // Re-read under the reservation locks: every unit change locks its reservation first.
        $units = $this->db->all(
            "SELECT ru.unit_id, ru.warehouse_id, ru.state, r.order_ref FROM reservation_unit ru JOIN reservation r ON r.id = ru.reservation_id "
            . "WHERE ru.listing_id = ? AND ru.sku_id IS NULL AND ru.state IN ('held', 'allocated') ORDER BY ru.channel_id, ru.unit_id",
            [$listingId],
        );
        $this->stock->lock(array_map(static fn (array $r): array => [(int) $r['warehouse_id'], $sku], $units));
        // CW-1193 (RV1): each order whose units are adopted is a changed hold: its revision moves (its row is locked above)
        foreach (array_values(array_unique(array_map(static fn (array $r): string => (string) $r['order_ref'], $units))) as $ref) {
            $this->db->exec('UPDATE reservation SET revision = revision + 1 WHERE channel_id = ? AND order_ref = ?', [$channelId, $ref]);
        }
        $count = ['held' => 0, 'allocated' => 0];
        foreach ($units as $r) {
            $state = (string) $r['state'];
            $this->db->exec('UPDATE reservation_unit SET sku_id = ?, units_per_item = ? WHERE channel_id = ? AND unit_id = ?',
                [$sku, $u, $channelId, (string) $r['unit_id']]);
            $this->stock->apply((int) $r['warehouse_id'], $sku, $state, $u, ['type' => 'adopt', 'actor' => $caller->actor,
                'channel_id' => $channelId, 'order_ref' => (string) $r['order_ref'], 'unit_id' => (string) $r['unit_id'],
                'idem_key' => null, 'note' => 'listing ' . $listingId]);
            $count[$state]++;
        }
        $this->stock->flush();
        Audit::write($this->db, $caller, 'listing.adopt_units', 'listing', (string) $listingId, null,
            $count + ['sku_id' => $sku, 'units_per_item' => $u, 'units' => array_map(static fn (array $r): string => (string) $r['unit_id'], $units)]);
        return ['adopted' => count($units)] + $count + ['sku_code' => (string) $l['code']];
    }

    // ==========================================================================================
    // helpers
    // ==========================================================================================

    /**
     * The calling channel; `kind` (0089, HY1): site or orders_only (c.*: a schema before 0089 reads a site, ChannelKind::fromRow).
     *
     * @return array{id: int, code: string, mode: string, ttl: int, warehouse_id: int, kind: string}
     */
    private function channel(Caller $caller): array
    {
        if ($caller->channelId === null) {
            throw new CwException('channel_required', 'reservations are made by a site', 403);
        }
        $row = $this->db->one(
            'SELECT c.*, cw.warehouse_id AS sell_warehouse_id FROM channel c '
            . 'LEFT JOIN channel_warehouse cw ON cw.channel_id = c.id AND cw.is_sellable = 1 WHERE c.id = ?',
            [$caller->channelId],
        );
        if ($row === null) {
            throw new CwException('unknown_channel', 'no such channel', 403);
        }
        if ($row['sell_warehouse_id'] === null) {
            throw new CwException('no_sellable_warehouse', 'the channel has no sellable warehouse assigned', 409);
        }
        return ['id' => (int) $row['id'], 'code' => (string) $row['code'], 'mode' => (string) $row['mode'],
            'ttl' => (int) $row['reserve_ttl_sec'], 'warehouse_id' => (int) $row['sell_warehouse_id'], 'kind' => ChannelKind::fromRow($row)];
    }

    /**
     * CW-1279 (B2; PLAN s6.3, s6.4, R3-8; docs/decisions.md BWS2): per item, the units the channel's websites see ON TOP of where it sells from:
     * the shown warehouses' on_hand + incoming - allocated - held (the bond's on hand while the switch is on; its other buckets are always 0),
     * read without a lock AFTER the caller locked these items' balances here (every bond record locks the item's balance here too, so the bond's
     * figure cannot move under the caller). [] when the channel shows nothing (one small read of its rows).
     *
     * Fix round 2 (#1, docs/decisions.md BW60): only for $warehouseId = the warehouse the channel sells from, as read under its lock in this
     * transaction (lockedChannel()): the bond is shown WITH that warehouse only (BI9: MAIN), never on top of another one a stale read named.
     *
     * @param array{id: int, warehouse_id: int} $ch the channel as lockedChannel() read it
     * @param list<int> $skuIds
     * @return array<int, int>
     */
    private function shownOnHand(array $ch, int $warehouseId, array $skuIds): array
    {
        $skuIds = array_values(array_unique(array_map('intval', $skuIds)));
        if ($skuIds === [] || $warehouseId !== (int) $ch['warehouse_id']) {
            return [];
        }
        $shown = Availability::shownWarehouses($this->db, (int) $ch['id']);
        if ($shown === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($skuIds, 1000) as $chunk) {
            foreach ($this->db->all('SELECT sku_id, SUM(on_hand + incoming - allocated - held) AS a FROM stock_balance WHERE warehouse_id IN ('
                . implode(',', array_fill(0, count($shown), '?')) . ') AND sku_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') GROUP BY sku_id',
                [...$shown, ...$chunk]) as $r) {
                $out[(int) $r['sku_id']] = (int) $r['a'];
            }
        }
        return $out;
    }

    /**
     * CW-1279 fix round 2 (#1, docs/decisions.md BW60): the channel's sellable warehouse read AGAIN inside the operation's transaction, its row
     * FOR SHARE (after the idempotency claim, before the reservation rows): a channel's move (Stock::assignSellableWarehouse) deletes and re-adds
     * that row, so a move in flight is waited for and none starts before this commits. channel() reads the channel before the transaction; a
     * move committed in between (and, with the switch on, the bond then shown with the new warehouse) never pairs the old warehouse with the
     * bond. Every warehouse the operation books at and judges the shown bond with is this one.
     *
     * @param array{id: int, warehouse_id: int} $ch
     * @return array{id: int, warehouse_id: int}
     */
    private function lockedChannel(array $ch): array
    {
        $wh = $this->db->value('SELECT warehouse_id FROM channel_warehouse WHERE sellable_channel_id = ? FOR SHARE', [(int) $ch['id']]);
        if ($wh === null) {
            throw new CwException('no_sellable_warehouse', 'the channel has no sellable warehouse assigned', 409);
        }
        $ch['warehouse_id'] = (int) $wh;
        return $ch;
    }

    /** @param array{ttl: int} $ch */
    private function expiry(array $ch): DateTimeImmutable
    {
        return $this->now()->modify('+' . $ch['ttl'] . ' seconds');
    }

    private function now(): DateTimeImmutable
    {
        return ($this->clock)()->setTimezone(Clock::utc());
    }

    /**
     * Each item's value-clock version (stock_value_clock.last_seq; 0 when it has no clock row yet): it moves with every on-hand change of the
     * item that takes a place in its value sequence (NR12: the write-off's cost is read before the locks and checked against it under them).
     *
     * @param list<int> $skuIds
     * @return array<int, int>
     */
    private function valueVersions(array $skuIds): array
    {
        $out = array_fill_keys($skuIds, 0);
        foreach (array_chunk($skuIds, 1000) as $chunk) {
            foreach ($this->db->all('SELECT sku_id, last_seq FROM stock_value_clock WHERE sku_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')', $chunk) as $r) {
                $out[(int) $r['sku_id']] = (int) $r['last_seq'];
            }
        }
        return $out;
    }

    /**
     * stock.cancel_not_restockable as it is now (CW-1180, NR1): `write_off` or `verify`, read on every call (a change on the Settings page
     * applies to the next cancel), without a lock (a plain read of a seed table; the cancel holds no lock on it). Missing (a release running a
     * moment before 0081) or anything else: `verify`, the way before.
     */
    public function notRestockableMode(): string
    {
        $raw = $this->db->value('SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = ?', [self::NOT_RESTOCKABLE_SETTING]);
        $v = is_string($raw) ? json_decode($raw, false, 2) : null;
        return is_string($v) && in_array($v, self::NOT_RESTOCKABLE_MODES, true) ? $v : self::NOT_RESTOCKABLE_FALLBACK;
    }

    /**
     * stock.cancel_reason_rule as it is now (the swap release, SW13): `on` or `off`, read on every call without a lock, as notRestockableMode().
     * Missing (a release running a moment before 0093) or anything else: `off`, the way before.
     */
    public function cancelReasonRule(): string
    {
        $raw = $this->db->value('SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = ?', [self::REASON_RULE_SETTING]);
        $v = is_string($raw) ? json_decode($raw, false, 2) : null;
        return is_string($v) && in_array($v, self::REASON_RULE_MODES, true) ? $v : self::REASON_RULE_FALLBACK;
    }

    /** The dedupe key of the ONE open Count today mark of a warehouse and item (SW15); a closed mark's key gets "#<its id>" (retired). */
    public static function notOnShelfKey(int $warehouseId, int $skuId): string
    {
        return 'not_on_shelf:' . $warehouseId . ':' . $skuId;
    }

    /**
     * SW15: one Count today mark of the warehouse and item, opened or added to (times reported, the last report: when, store, order, unit, and
     * what CW held then), under the balance lock the cancel holds (serialised per warehouse and item). Never moves stock, never changes the
     * item's rule or mode. Nothing personal: the order ref and the unit id are the shop's numbers.
     *
     * @param array{on_hand: int, incoming: int} $held the balance before this cancel
     */
    private function markNotOnShelf(int $warehouseId, int $skuId, int $channelId, string $orderRef, string $unitId, array $held): void
    {
        $key = self::notOnShelfKey($warehouseId, $skuId);
        $report = ['at' => Clock::db($this->now()), 'channel_id' => $channelId, 'order_ref' => $orderRef, 'unit_id' => $unitId,
            'on_hand' => (int) $held['on_hand'], 'incoming' => (int) $held['incoming']];
        $open = $this->db->one("SELECT id, CAST(detail AS CHAR) AS detail FROM count_review WHERE dedupe_key = ? AND status = 'open' FOR UPDATE", [$key]);
        if ($open === null) {
            $this->stock->openCountReview($warehouseId, $skuId, self::REVIEW_NOT_ON_SHELF, null, "{$channelId}:{$orderRef}:{$unitId}",
                ['times' => 1, 'first' => $report, 'last' => $report], $key);
            return;
        }
        $d = json_decode((string) $open['detail'], true);
        $d = is_array($d) ? $d : [];
        $d['times'] = (int) ($d['times'] ?? 1) + 1;
        $d['first'] ??= $report;
        $d['last'] = $report;
        $this->db->exec('UPDATE count_review SET detail = ?, ref = ? WHERE id = ?',
            [Idempotency::json($d), substr("{$channelId}:{$orderRef}:{$unitId}", 0, 191), (int) $open['id']]);
    }

    /** @return array{id: int, status: string, attempt: int, lines_hash: ?string, origin: string, is_tombstone: bool, expires_at: ?string}|null */
    /**
     * CW-1193 R2 (RV2): the hold's real expiry for an answer, UTC ISO: the reservation's expires_at while it is held, null otherwise.
     *
     * @param array{status: string, expires_at: ?string} $res
     */
    private static function holdExpiry(array $res): ?string
    {
        return $res['status'] === 'held' && $res['expires_at'] !== null ? Clock::iso($res['expires_at']) : null;
    }

    private function lockReservation(int $channelId, string $orderRef): ?array
    {
        $r = $this->db->one(
            'SELECT id, status, attempt, revision, lines_hash, origin, is_tombstone, expires_at FROM reservation '
            . 'WHERE channel_id = ? AND order_ref = ? FOR UPDATE',
            [$channelId, $orderRef],
        );
        if ($r === null) {
            return null;
        }
        return ['id' => (int) $r['id'], 'status' => (string) $r['status'], 'attempt' => (int) $r['attempt'], 'revision' => (int) $r['revision'],
            'lines_hash' => $r['lines_hash'] === null ? null : (string) $r['lines_hash'], 'origin' => (string) $r['origin'],
            'is_tombstone' => (int) $r['is_tombstone'] === 1, 'expires_at' => $r['expires_at'] === null ? null : (string) $r['expires_at']];
    }

    private function insertReservation(int $channelId, string $orderRef, string $status, int $attempt, ?string $hash, string $origin,
        ?string $expiresAt, ?string $committedAt, ?string $releasedAt = null, bool $tombstone = false): int
    {
        try {
            return $this->db->insert(
                'INSERT INTO reservation (channel_id, order_ref, status, attempt, lines_hash, origin, is_tombstone, expires_at, committed_at, released_at) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$channelId, $orderRef, $status, $attempt, $hash, $origin, $tombstone ? 1 : 0, $expiresAt, $committedAt, $releasedAt],
            );
        } catch (\PDOException $e) {
            if (Db::driverCode($e) === self::ER_DUP_ENTRY) {
                // Another call for this order_ref created it meanwhile: start over and follow the state machine.
                throw new RetryOperation('reservation created concurrently', 0, $e);
            }
            throw $e;
        }
    }

    /**
     * @param list<string>|null $only restrict to these unit ids
     * @return array<string, array{channel_id: int, unit_id: string, listing_id: int, sku_id: ?int, u: int, warehouse_id: int, state: string, dispatched_at: ?string}>
     */
    private function unitsOf(int $reservationId, ?array $only = null): array
    {
        $sql = 'SELECT channel_id, unit_id, listing_id, sku_id, units_per_item, warehouse_id, state, dispatched_at FROM reservation_unit WHERE reservation_id = ?';
        $params = [$reservationId];
        if ($only !== null) {
            if ($only === []) {
                return [];
            }
            $sql .= ' AND unit_id IN (' . implode(',', array_fill(0, count($only), '?')) . ')';
            array_push($params, ...$only);
        }
        $out = [];
        foreach ($this->db->all($sql . ' ORDER BY unit_id', $params) as $r) {
            $out[(string) $r['unit_id']] = ['channel_id' => (int) $r['channel_id'], 'unit_id' => (string) $r['unit_id'],
                'listing_id' => (int) $r['listing_id'], 'sku_id' => $r['sku_id'] === null ? null : (int) $r['sku_id'],
                'u' => (int) $r['units_per_item'], 'warehouse_id' => (int) $r['warehouse_id'], 'state' => (string) $r['state'],
                'dispatched_at' => $r['dispatched_at'] === null ? null : (string) $r['dispatched_at']];
        }
        return $out;
    }

    /**
     * The linked listings among $listingIds, as they are now, read FOR SHARE in id order (R4: a link
     * change and a use of its link serialise; taken after the reservation lock, before any balance).
     *
     * @param list<int> $listingIds
     * @return array<int, array{sku_id: int, u: int}>
     */
    private function linksNow(array $listingIds): array
    {
        sort($listingIds);
        $out = [];
        foreach (array_chunk($listingIds, 1000) as $chunk) {
            foreach ($this->db->all(
                'SELECT id, sku_id, units_per_item, status FROM channel_listing WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?'))
                . ') ORDER BY id FOR SHARE',
                $chunk,
            ) as $r) {
                if (in_array($r['status'], ['mapped', 'quarantined'], true) && $r['sku_id'] !== null) {
                    $out[(int) $r['id']] = ['sku_id' => (int) $r['sku_id'], 'u' => (int) $r['units_per_item']];
                }
            }
        }
        return $out;
    }

    /**
     * Each unit's last cancel, from the ledger (D46): the id of its newest `cancel` row and whether
     * that cancel parked it in VERIFY (restockable = false: a transfer_in to VERIFY noted
     * cancel_not_restockable after it), with the id of that arrival row; or wrote it off (CW-1180, NR4:
     * a `write_off` of on_hand down noted cancel_not_restockable after it), with that row's id, balance,
     * units and cost. Units without a cancel row (cancelled while unlinked) are absent. Keyed by the
     * lower-cased unit id (unit_id compares _ai_ci).
     *
     * @param list<string> $unitIds
     * @return array<string, array{cancel_id: int, parked: bool, arrived_id: ?int, written_off: bool, written_id: ?int, written_wh: ?int,
     *         written_sku: ?int, written_qty: ?int, written_cost: ?string}>
     */
    private function lastCancels(int $channelId, int $verifyId, array $unitIds): array
    {
        $out = [];
        foreach (array_chunk($unitIds, 1000) as $chunk) {
            $rows = $this->db->all(
                'SELECT id, unit_id, movement_type, warehouse_id, sku_id, qty_delta, CAST(unit_cost AS CHAR) AS unit_cost FROM stock_ledger '
                . 'WHERE channel_id = ? AND unit_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ") AND (movement_type = 'cancel' "
                . "OR (movement_type = 'transfer_in' AND warehouse_id = ? AND note = 'cancel_not_restockable') "
                . "OR (movement_type = 'write_off' AND bucket = 'on_hand' AND qty_delta < 0 AND note = 'cancel_not_restockable')) ORDER BY id",
                [$channelId, ...$chunk, $verifyId],
            );
            foreach ($rows as $r) {
                $k = strtolower((string) $r['unit_id']);
                if ($r['movement_type'] === 'cancel') {
                    $out[$k] = ['cancel_id' => (int) $r['id'], 'parked' => false, 'arrived_id' => null, 'written_off' => false, 'written_id' => null,
                        'written_wh' => null, 'written_sku' => null, 'written_qty' => null, 'written_cost' => null];
                } elseif (!isset($out[$k])) {
                    continue;
                } elseif ($r['movement_type'] === 'transfer_in') {
                    $out[$k]['parked'] = true;
                    $out[$k]['arrived_id'] = (int) $r['id'];
                } else {
                    $out[$k] = ['written_off' => true, 'written_id' => (int) $r['id'], 'written_wh' => (int) $r['warehouse_id'],
                        'written_sku' => (int) $r['sku_id'], 'written_qty' => (int) $r['qty_delta'], 'written_cost' => $r['unit_cost'] === null ? null : (string) $r['unit_cost']]
                        + $out[$k];
                }
            }
        }
        return $out;
    }

    /**
     * 422 when a unit id of the body already belongs to another order of this channel.
     *
     * @param list<array{unit_ids: list<string>}> $lines
     */
    private function unitConflicts(int $channelId, ?int $reservationId, array $lines): ?OpResult
    {
        $ids = array_merge(...array_column($lines, 'unit_ids'));
        $taken = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $rows = $this->db->all(
                'SELECT unit_id, reservation_id FROM reservation_unit WHERE channel_id = ? AND unit_id IN ('
                . implode(',', array_fill(0, count($chunk), '?')) . ')',
                [$channelId, ...$chunk],
            );
            foreach ($rows as $r) {
                if ($reservationId === null || (int) $r['reservation_id'] !== $reservationId) {
                    $taken[] = (string) $r['unit_id'];
                }
            }
        }
        if ($taken === []) {
            return null;
        }
        sort($taken, SORT_STRING);
        return OpResult::of(422, ['error' => 'unit_conflict', 'message' => 'unit ids already belong to another order', 'unit_ids' => $taken]);
    }

    /**
     * The link of each variant as it is now (the sale-time snapshot), read FOR SHARE (R4): a link
     * change (X on the listing row, then adoptUnlinkedUnits in the same transaction) and a sale of
     * that listing serialise. The sale either sees the old link, commits first and has its
     * unlinked units adopted by the link transaction, or waits and sees the new link.
     *
     * @param list<string> $variantIds
     * @return array<string, array{listing_id: int, sku_id: ?int, u: int, status: string}>
     */
    private function listings(int $channelId, array $variantIds): array
    {
        $variantIds = array_values(array_unique($variantIds));
        $out = [];
        for ($pass = 0; $pass < 2; $pass++) {
            foreach (array_chunk($variantIds, 1000) as $chunk) {
                $rows = $this->db->all(
                    'SELECT id, external_variant_id, sku_id, units_per_item, status FROM channel_listing WHERE channel_id = ? '
                    . 'AND external_variant_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') ORDER BY id FOR SHARE',
                    [$channelId, ...$chunk],
                );
                foreach ($rows as $r) {
                    $linked = in_array($r['status'], ['mapped', 'quarantined'], true);
                    $out[(string) $r['external_variant_id']] = ['listing_id' => (int) $r['id'],
                        'sku_id' => $linked ? (int) $r['sku_id'] : null, 'u' => (int) $r['units_per_item'], 'status' => (string) $r['status']];
                }
            }
            // A variant sent in another spelling than the stored one (the column is _ai_ci, so
            // 'ABC' is the row 'abc'): ask the database which row it is, as the unique key does.
            foreach ($variantIds as $v) {
                if (isset($out[$v])) {
                    continue;
                }
                $r = $this->db->one(
                    'SELECT id, sku_id, units_per_item, status FROM channel_listing WHERE channel_id = ? AND external_variant_id = ? FOR SHARE',
                    [$channelId, $v],
                );
                if ($r !== null) {
                    $linked = in_array($r['status'], ['mapped', 'quarantined'], true);
                    $out[$v] = ['listing_id' => (int) $r['id'],
                        'sku_id' => $linked ? (int) $r['sku_id'] : null, 'u' => (int) $r['units_per_item'], 'status' => (string) $r['status']];
                }
            }
            $missing = array_values(array_diff($variantIds, array_map('strval', array_keys($out))));
            if ($missing === []) {
                return $out;
            }
            $this->ensureListings($channelId, $missing);
        }
        throw new \RuntimeException('listing rows could not be created');
    }

    /**
     * Unknown variants get an `unmapped` listing row (D13) from the DecisionService's insert
     * helper, the one place that creates listing rows.
     *
     * @param list<string> $variantIds
     */
    private function ensureListings(int $channelId, array $variantIds): void
    {
        DecisionService::createUnmappedListings($this->db, $channelId, $variantIds);
    }

    /**
     * Reads (FOR SHARE, in id order: the last step of the lock order) the policy and code of skus.
     *
     * @param list<int> $skuIds
     * @return array<int, array{code: string, policy: string}>
     */
    private function lockSkus(array $skuIds): array
    {
        $skuIds = array_values(array_unique(array_map('intval', $skuIds)));
        if ($skuIds === []) {
            return [];
        }
        sort($skuIds);
        $out = [];
        foreach (array_chunk($skuIds, 1000) as $chunk) {
            $rows = $this->db->all(
                'SELECT id, code, sell_policy FROM sku WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') ORDER BY id FOR SHARE',
                $chunk,
            );
            foreach ($rows as $r) {
                $out[(int) $r['id']] = ['code' => (string) $r['code'], 'policy' => (string) $r['sell_policy']];
            }
        }
        return $out;
    }

    /** @param array{listing_id: int, sku_id: ?int, u: int, status: string} $l */
    private function writeUnit(int $channelId, string $unitId, int $resId, array $l, int $warehouseId, string $state, bool $exists): void
    {
        if ($exists) {
            $this->db->exec(
                'UPDATE reservation_unit SET reservation_id = ?, listing_id = ?, sku_id = ?, units_per_item = ?, warehouse_id = ?, '
                . 'state = ?, dispatched_at = NULL WHERE channel_id = ? AND unit_id = ?',
                [$resId, $l['listing_id'], $l['sku_id'], $l['u'], $warehouseId, $state, $channelId, $unitId],
            );
            return;
        }
        try {
            $this->db->exec(
                'INSERT INTO reservation_unit (channel_id, unit_id, reservation_id, listing_id, sku_id, units_per_item, warehouse_id, state) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$channelId, $unitId, $resId, $l['listing_id'], $l['sku_id'], $l['u'], $warehouseId, $state],
            );
        } catch (\PDOException $e) {
            if (Db::driverCode($e) === self::ER_DUP_ENTRY) {
                // Another order claimed this unit id concurrently: start over (-> 422 unit_conflict).
                throw new RetryOperation('unit ' . $unitId . ' claimed concurrently', 0, $e);
            }
            throw $e;
        }
    }

    private function setUnitState(int $channelId, string $unitId, string $state): void
    {
        $this->db->exec('UPDATE reservation_unit SET state = ? WHERE channel_id = ? AND unit_id = ?', [$state, $channelId, $unitId]);
    }

    /** @return array{type: string, actor: string, channel_id: ?int, order_ref: string, unit_id: ?string, idem_key: ?string, note: ?string} */
    private function move(string $type, Caller $caller, string $orderRef, ?string $unitId, ?string $idemKey, ?string $note = null): array
    {
        return ['type' => $type, 'actor' => $caller->actor, 'channel_id' => $caller->channelId, 'order_ref' => $orderRef,
            'unit_id' => $unitId, 'idem_key' => $idemKey, 'note' => $note];
    }

    /** floor(available / u): what the site shows (may be negative for backorder items). */
    public static function listingUnits(int $centralAvailable, int $u): int
    {
        return (int) floor($centralAvailable / max(1, $u));
    }

    /** HY2 in the service (the kernel refuses first): an orders_only channel never reserves, releases, uncancels or opens. @param array{kind: string} $ch */
    private static function refuseOrdersOnly(array $ch, string $what): void
    {
        if ($ch['kind'] === ChannelKind::ORDERS_ONLY) {
            throw new CwException('not_for_this_channel', "this shop's orders only hold and take stock in CW (orders_only): {$what} is not for it", 403);
        }
    }

    public static function ref(string $orderRef): string
    {
        if ($orderRef === '' || strlen($orderRef) > 64 || preg_match('/^[\x21-\x7e]+$/', $orderRef) !== 1) {
            throw new CwException('bad_order_ref', 'order_ref must be 1-64 printable characters', 400);
        }
        return $orderRef;
    }

    private static function checkOrigin(string $origin): void
    {
        if (!in_array($origin, self::ORIGINS, true)) {
            throw new CwException('bad_origin', 'origin must be one of ' . implode(', ', self::ORIGINS), 400);
        }
    }

    /**
     * Validates and canonicalises order lines: each {variant_id, qty, unit_ids} with
     * qty == count(unit_ids) (one unit id per listing unit sold, §2.2), unit ids unique across
     * the order, lines sorted by variant then first unit, unit ids sorted.
     *
     * @return list<array{variant_id: string, qty: int, unit_ids: list<string>}>
     */
    public static function normaliseLines(mixed $lines): array
    {
        if (!is_array($lines) || $lines === [] || !array_is_list($lines)) {
            throw new CwException('bad_lines', 'lines must be a non-empty list', 400);
        }
        if (count($lines) > self::MAX_LINES) {
            throw new CwException('bad_lines', 'too many lines', 413);
        }
        $seen = [];
        $out = [];
        foreach ($lines as $i => $line) {
            if (!is_array($line)) {
                throw new CwException('bad_lines', "lines[{$i}] must be an object", 400);
            }
            $variant = self::id($line['variant_id'] ?? null, "lines[{$i}].variant_id");
            $units = $line['unit_ids'] ?? null;
            if (!is_array($units) || $units === [] || !array_is_list($units)) {
                throw new CwException('bad_lines', "lines[{$i}].unit_ids must be a non-empty list", 400);
            }
            if (count($seen) + count($units) > self::MAX_ORDER_UNITS) {
                throw new CwException('too_many_units', 'an order may have at most ' . self::MAX_ORDER_UNITS . ' units', 413);
            }
            $ids = [];
            foreach ($units as $u) {
                $id = self::id($u, "lines[{$i}].unit_ids");
                if (isset($seen[$id])) {
                    throw new CwException('duplicate_unit', "unit {$id} appears twice", 400);
                }
                $seen[$id] = true;
                $ids[] = $id;
            }
            $qty = $line['qty'] ?? count($ids);
            if (!is_int($qty) || $qty !== count($ids)) {
                throw new CwException('bad_lines', "lines[{$i}].qty must equal the number of unit_ids", 400);
            }
            sort($ids, SORT_STRING);
            $out[] = ['variant_id' => $variant, 'qty' => $qty, 'unit_ids' => $ids];
        }
        usort($out, static fn (array $a, array $b): int => [$a['variant_id'], $a['unit_ids'][0]] <=> [$b['variant_id'], $b['unit_ids'][0]]);
        return $out;
    }

    /** @param list<array{variant_id: string, qty: int, unit_ids: list<string>}> $lines */
    public static function linesHash(array $lines): string
    {
        return hash('sha256', Idempotency::canonicalJson($lines));
    }

    /** @param list<string|int> $unitIds @return list<string> */
    private static function unitIds(mixed $unitIds): array
    {
        if (!is_array($unitIds) || $unitIds === [] || !array_is_list($unitIds)) {
            throw new CwException('bad_unit_ids', 'unit_ids must be a non-empty list', 400);
        }
        if (count($unitIds) > self::MAX_ORDER_UNITS) {
            throw new CwException('too_many_units', 'send at most ' . self::MAX_ORDER_UNITS . ' unit ids per call', 413);
        }
        $out = [];
        foreach ($unitIds as $u) {
            $out[self::id($u, 'unit_ids')] = true;
        }
        $ids = array_map('strval', array_keys($out));
        sort($ids, SORT_STRING);
        return $ids;
    }

    private static function id(mixed $v, string $field): string
    {
        if (is_int($v)) {
            $v = (string) $v;
        }
        if (!is_string($v) || $v === '' || strlen($v) > 64 || preg_match('/^[\x21-\x7e]+$/', $v) !== 1) {
            throw new CwException('bad_id', "{$field} must be 1-64 printable characters", 400, ['field' => $field]);
        }
        return $v;
    }
}
