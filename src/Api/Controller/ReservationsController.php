<?php

declare(strict_types=1);

namespace CW\Api\Controller;

use CW\Api\Context;
use CW\Api\Input;
use CW\Api\Response;
use CW\CwException;
use CW\Profit\SnapshotBody;
use CW\Reservations;

/**
 * POST /v1/reservations and /v1/reservations/{ref}/commit|release|cancel|uncancel|ship|unship|return
 * (plan §3, §4). The state machine is CW\Reservations; this only maps JSON to its calls.
 */
final class ReservationsController
{
    /** {order_ref, lines: [{variant_id, qty, unit_ids[]}]} */
    public function reserve(Context $c): Response
    {
        $b = $c->json();
        return Response::fromOpResult($this->res($c)->reserve(
            $c->caller(),
            Input::ref($b['order_ref'] ?? null),
            Input::list($b['lines'] ?? null, 'lines', 'bad_lines'),
            $c->idemKey(),
        ));
    }

    /** {lines, origin = reserved|unreserved|opening (default reserved)} */
    public function commit(Context $c): Response
    {
        $b = $c->json();
        return Response::fromOpResult($this->res($c)->commit(
            $c->caller(),
            $c->param('ref'),
            Input::list($b['lines'] ?? null, 'lines', 'bad_lines'),
            Input::optString($b['origin'] ?? null, 'origin') ?? 'reserved',
            $c->idemKey(),
        ));
    }

    /**
     * {attempt?, expected_revision?} (an empty body means attempt 1, R9: it can never drop a later attempt's hold). CW-1193 (RV3):
     * expected_revision, the reservation's revision of the latest reserve answer the shop saw, makes the release conditional: moved past it,
     * 409 reservation_changed and nothing released.
     */
    public function release(Context $c): Response
    {
        $b = $c->json(true);
        return Response::fromOpResult($this->res($c)->release(
            $c->caller(),
            $c->param('ref'),
            Input::optInt($b['attempt'] ?? null, 'attempt', 1, Reservations::MAX_ATTEMPT),
            $c->idemKey(),
            self::expectedRevision($b),
        ));
    }

    /**
     * CW-1193 R2 (Codex R2 #9): absent = null (a release as before); PRESENT, it must be an integer >= 1 - null, 0, a string, a float ...
     * are a 400, never a release as before.
     *
     * @param array<string, mixed> $b
     */
    private static function expectedRevision(array $b): ?int
    {
        if (!array_key_exists('expected_revision', $b)) {
            return null;
        }
        $v = $b['expected_revision'];
        if (!is_int($v) || $v < 1) {
            throw new CwException('bad_request', 'expected_revision must be an integer >= 1', 400, ['field' => 'expected_revision']);
        }
        return $v;
    }

    /**
     * {unit_ids, restockable, reason?} — restockable is required: the site sends its tick as it is. The swap release (docs/decisions.md SW13):
     * `reason` optional, one word (not_on_shelf | damaged | other; any other string is kept as other, a non-string is 400 naming it); absent: the
     * request exactly as before. An orders_only shop's reason is ignored and never part of its request (its cancels are untouched).
     */
    public function cancel(Context $c): Response
    {
        $b = $c->json();
        if (!array_key_exists('restockable', $b)) {
            throw new CwException('bad_request', 'restockable (true/false) is required', 400, ['field' => 'restockable']);
        }
        $reason = array_key_exists('reason', $b) && !$c->channel->ordersOnly() ? SnapshotBody::reason($b['reason'], 'reason', 'bad_request') : null;
        return Response::fromOpResult($this->res($c)->cancel(
            $c->caller(),
            $c->param('ref'),
            Input::list($b['unit_ids'] ?? null, 'unit_ids', 'bad_unit_ids'),
            Input::bool($b['restockable'], 'restockable'),
            $c->idemKey(),
            $reason,
        ));
    }

    /** {unit_ids} — cancelled units back to allocated (D46): the site took a line cancel back. */
    public function uncancel(Context $c): Response
    {
        $b = $c->json();
        return Response::fromOpResult($this->res($c)->uncancel(
            $c->caller(),
            $c->param('ref'),
            Input::list($b['unit_ids'] ?? null, 'unit_ids', 'bad_unit_ids'),
            $c->idemKey(),
        ));
    }

    /** {unit_ids, dispatched_at} (+ `note`, an orders_only shop's only: what its dispatch is tied to, the parcel; HY10) */
    public function ship(Context $c): Response
    {
        $b = $c->json();
        return Response::fromOpResult($this->res($c)->ship(
            $c->caller(),
            $c->param('ref'),
            Input::list($b['unit_ids'] ?? null, 'unit_ids', 'bad_unit_ids'),
            $b['dispatched_at'] ?? null,
            $c->idemKey(),
            Input::optString($b['note'] ?? null, 'note'),
        ));
    }

    /**
     * {unit_ids, at} — `at` is when the dispatch was reset (D35), required (R10). `dispatched_at`
     * is refused here: on ship it is the dispatch time, and a connector that reverses a ship with
     * the ship's own payload would book a reset after a count as one before it.
     */
    public function unship(Context $c): Response
    {
        $b = $c->json();
        if (array_key_exists('dispatched_at', $b)) {
            throw new CwException('bad_request', 'unship takes `at`, the time of the dispatch reset; dispatched_at belongs to ship', 400,
                ['field' => 'dispatched_at']);
        }
        if ($c->channel->ordersOnly()) {
            // CW-1145 (HY10): {unit_ids, at, earliest?, undo?}: a missing or impossible `at` is CW's to judge per unit (needs_count), not a 400
            return Response::fromOpResult($this->res($c)->unship(
                $c->caller(),
                $c->param('ref'),
                Input::list($b['unit_ids'] ?? null, 'unit_ids', 'bad_unit_ids'),
                $b['at'] ?? null,
                $c->idemKey(),
                $b['earliest'] ?? null,
                array_key_exists('undo', $b) ? Input::bool($b['undo'], 'undo') : false,
            ));
        }
        if (array_key_exists('earliest', $b) || array_key_exists('undo', $b)) {
            throw new CwException('bad_request', 'earliest and undo are for a shop whose orders only hold and take stock in CW (orders_only)', 400,
                ['field' => array_key_exists('undo', $b) ? 'undo' : 'earliest']);
        }
        if (($b['at'] ?? null) === null) {
            throw new CwException('at_required', 'unship needs `at`, the time the dispatch was reset', 400, ['field' => 'at']);
        }
        return Response::fromOpResult($this->res($c)->unship(
            $c->caller(),
            $c->param('ref'),
            Input::list($b['unit_ids'] ?? null, 'unit_ids', 'bad_unit_ids'),
            $b['at'],
            $c->idemKey(),
        ));
    }

    /** CW-1145 (HY6): GET /v1/reservations/{ref}/units, an orders_only shop's units with their dispatch rows and the item's counts since. */
    public function units(Context $c): Response
    {
        return Response::ok($this->res($c)->units($c->caller(), $c->param('ref')));
    }

    /** {unit_ids}; an orders_only shop's (CW-1327, RW1) also {at, earliest?, note?}: its times are CW's to judge per unit (needs_count), not a 400 */
    public function returnUnits(Context $c): Response
    {
        $b = $c->json();
        $oo = $c->channel->ordersOnly();
        return Response::fromOpResult($this->res($c)->returnUnits(
            $c->caller(),
            $c->param('ref'),
            Input::list($b['unit_ids'] ?? null, 'unit_ids', 'bad_unit_ids'),
            $c->idemKey(),
            $oo ? $b['at'] ?? null : null,
            $oo ? $b['earliest'] ?? null : null,
            $oo ? Input::optString($b['note'] ?? null, 'note') : null,
        ));
    }

    private function res(Context $c): Reservations
    {
        return new Reservations($c->db);
    }
}
