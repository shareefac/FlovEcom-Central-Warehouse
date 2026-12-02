<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Stock;

use CW\Tests\Support\StockTestCase;

/**
 * CW-1193 (0091; docs/decisions.md RV1-RV6; the lead's design decision on Codex R1 #1, #3, #5): a CONDITIONAL release. Every reservation
 * carries a `revision` that moves on every change of the hold (a new hold or attempt, an extension, a commit, a release, an expiry); every
 * reserve answer and every release answer says it. A release that names `expected_revision` changes NOTHING when the reservation is no
 * longer at that revision (an extension reached CW after the shop decided to release): 409 `reservation_changed` with the current
 * revision, status and attempt. Without the field a release is what it always was (older connectors). The §14 invariants after every test.
 */
final class ReleaseRevisionTest extends StockTestCase
{
    public function testEveryReserveAndReleaseAnswerSaysTheRevisionAndItMovesOnEveryChangeOfTheHold(): void
    {
        $site = $this->site();
        $sku = $this->item('strict', 10);
        $this->listing($site, 'V1', $sku);
        $this->listing($site, 'V2', $sku);
        $rev = fn (): int => (int) $this->reservation($site, '7001')['revision'];

        $r = $this->reserve($site, '7001', [self::line('V1', '1')]);
        self::assertSame([201, 'held', 1], [$r->status, $r->body['result'], $r->body['revision']]);
        $r = $this->reserve($site, '7001', [self::line('V1', '1')]);
        self::assertSame([200, 'extended', 2], [$r->status, $r->body['result'], $r->body['revision']], 'an extension moves it');
        $r = $this->reserve($site, '7001', [self::line('V1', '1')]);
        self::assertSame([200, 'extended', 3], [$r->status, $r->body['result'], $r->body['revision']]);
        $r = $this->reserve($site, '7001', [self::line('V1', '1'), self::line('V2', '2')]);
        self::assertSame([422, 'lines_changed', 3], [$r->status, $r->body['error'], $r->body['revision']], 'a refused reserve changes nothing');
        $r = $this->release($site, '7001', 1);
        self::assertSame(['released', 4], [$r->body['result'], $r->body['revision']]);
        $r = $this->release($site, '7001', 1);
        self::assertSame(['already_released', 4], [$r->body['result'], $r->body['revision']]);
        $r = $this->reserve($site, '7001', [self::line('V1', '1')]);
        self::assertSame([201, 2, 5], [$r->status, $r->body['attempt'], $r->body['revision']], 'a new attempt moves it');
        $r = $this->release($site, '7001', 1);
        self::assertSame(['stale_attempt', 5], [$r->body['result'], $r->body['revision']]);
        $this->commit($site, '7001', [self::line('V1', '1')]);
        self::assertSame(6, $rev(), 'a commit moves it');
        $r = $this->reserve($site, '7001', [self::line('V1', '1')]);
        self::assertSame(['already_paid', 6], [$r->body['result'], $r->body['revision']]);
        $r = $this->release($site, '7001', 2);
        self::assertSame([409, 'use_cancel', 6], [$r->status, $r->body['error'], $r->body['revision']]);
        // a release of an unknown order (a tombstone, R9) and the reserve that finds it
        $r = $this->release($site, '7002', 1);
        self::assertSame(['tombstoned', 1], [$r->body['result'], $r->body['revision']]);
        $r = $this->reserve($site, '7002', [self::line('V1', '3')]);
        self::assertSame([409, 'released', 1], [$r->status, $r->body['error'], $r->body['revision']]);
    }

    /** THE race (Codex R1 #1): the shop decided to release revision 1; the shopper's retry extended it (revision 2) and reached CW first. */
    public function testAReleaseWithAnOldRevisionAfterAnExtensionReleasesNothing(): void
    {
        $site = $this->site();
        $sku = $this->item('strict', 10);
        $this->listing($site, 'V1', $sku);
        $this->reserve($site, '7101', [self::line('V1', '1', '2')]);
        $this->reserve($site, '7101', [self::line('V1', '1', '2')]); // the retry's extension: revision 2
        $ledger = $this->ledgerCount();
        $before = $this->reservation($site, '7101');

        $r = $this->res->release($site, '7101', 1, $this->key('rel'), 1);
        self::assertSame(409, $r->status);
        self::assertSame(['order_ref' => '7101', 'error' => 'reservation_changed', 'status' => 'held', 'attempt' => 1, 'revision' => 2,
            'expires_at' => '2026-09-26T18:40:00.000000Z', 'expected_revision' => 1,
            'message' => 'the reservation changed after that revision (an extension, a new attempt, a commit or an expiry): nothing was released'], $r->body);
        $this->assertBal(10, 0, 2, $sku);
        self::assertSame($ledger, $this->ledgerCount(), 'nothing booked');
        self::assertSame($before, $this->reservation($site, '7101'), 'the reservation as it was');
        self::assertSame('held', $this->unitState($site, '1'));

        // with the current revision: released
        $r = $this->res->release($site, '7101', 1, $this->key('rel'), 2);
        self::assertSame([200, 'released', 'released', 3], [$r->status, $r->body['result'], $r->body['status'], $r->body['revision']]);
        $this->assertBal(10, 0, 0, $sku);
        // a release with the old revision afterwards: refused, nothing changes (already released either way)
        $r = $this->res->release($site, '7101', 1, $this->key('rel'), 2);
        self::assertSame([409, 'reservation_changed', 'released', 3], [$r->status, $r->body['error'], $r->body['status'], $r->body['revision']]);
    }

    public function testAReleaseWithoutTheFieldIsWhatItAlwaysWas(): void
    {
        $site = $this->site();
        $sku = $this->item('strict', 10);
        $this->listing($site, 'V1', $sku);
        $this->reserve($site, '7201', [self::line('V1', '1')]);
        $this->reserve($site, '7201', [self::line('V1', '1')]);
        $r = $this->release($site, '7201', 1);
        self::assertSame([200, 'released', 3], [$r->status, $r->body['result'], $r->body['revision']], 'an older connector: released as today');
        $this->assertBal(10, 0, 0, $sku);
        // an unknown order without the field: tombstoned as today; with it: refused, no tombstone (the shop believed a hold existed)
        $r = $this->res->release($site, '7202', 1, $this->key('rel'), 4);
        self::assertSame(['order_ref' => '7202', 'error' => 'reservation_changed', 'status' => 'none', 'attempt' => null, 'revision' => null, 'expires_at' => null,
            'expected_revision' => 4,
            'message' => 'the reservation changed after that revision (an extension, a new attempt, a commit or an expiry): nothing was released'], $r->body);
        self::assertNull($this->reservation($site, '7202'), 'no tombstone');
    }

    /**
     * CW-1193 R2 (Codex R2 #8, for the connector's stock counts): every reserve and release answer, the 409s included, says the hold's REAL
     * expiry (`expires_at`, UTC; null when nothing is held): extended, refused, cancelled or none.
     */
    public function testEveryReserveAndReleaseAnswerSaysTheHoldsRealExpiry(): void
    {
        $site = $this->site();
        $sku = $this->item('strict', 3);
        $this->listing($site, 'V1', $sku);
        $this->listing($site, 'V2', $sku);
        $exp = static fn (?\CW\OpResult $r): mixed => $r === null ? 'none' : (array_key_exists('expires_at', $r->body) ? $r->body['expires_at'] : 'missing');
        $r = $this->reserve($site, '7401', [self::line('V1', '1')]);
        self::assertSame('2026-09-26T18:40:00.000000Z', $exp($r));
        $this->now = $this->now->modify('+10 minutes');
        self::assertSame('2026-09-26T18:50:00.000000Z', $exp($this->reserve($site, '7401', [self::line('V1', '1')])), 'extended: the new expiry');
        self::assertSame('2026-09-26T18:50:00.000000Z', $exp($this->reserve($site, '7401', [self::line('V1', '1'), self::line('V2', '2')])), 'lines_changed: the hold as it is');
        self::assertSame('2026-09-26T18:50:00.000000Z', $exp($this->res->release($site, '7401', 1, $this->key('rel'), 1)), 'reservation_changed: the hold as it is');
        // a unit of the hold cancelled: the revision moves, the expiry does not (the hold was not extended)
        $this->ok($this->res->cancel($site, '7401', ['1'], true, $this->key('cancel')));
        self::assertSame(['2026-09-26 18:50:00.000000', 3], [$this->reservation($site, '7401')['expires_at'], (int) $this->reservation($site, '7401')['revision']]);
        self::assertNull($exp($this->res->release($site, '7401', 1, $this->key('rel'), 3)), 'released: nothing held');
        self::assertNull($exp($this->release($site, '7401', 1)), 'already_released');
        // a new attempt; the first attempt's late release: stale, the new hold's expiry
        self::assertSame('2026-09-26T18:50:00.000000Z', $exp($this->reserve($site, '7401', [self::line('V1', '1')])));
        self::assertSame('2026-09-26T18:50:00.000000Z', $exp($this->release($site, '7401', 1)), 'stale_attempt: the hold that stays');
        $this->commit($site, '7401', [self::line('V1', '1')]);
        self::assertNull($exp($this->reserve($site, '7401', [self::line('V1', '1')])), 'already_paid');
        self::assertNull($exp($this->release($site, '7401', 2)), 'use_cancel');
        self::assertNull($exp($this->res->release($site, '7401', 2, $this->key('rel'), 1)), 'reservation_changed of a paid order');
        self::assertNull($exp($this->release($site, '7402', 1)), 'tombstoned');
        self::assertNull($exp($this->reserve($site, '7402', [self::line('V1', '5')])), 'the tombstone\'s 409');
        self::assertNull($exp($this->res->release($site, '7403', 1, $this->key('rel'), 1)), 'reservation_changed of none');
        $r = $this->reserve($site, '7404', [self::line('V1', 'x1', 'x2', 'x3', 'x4')]);
        self::assertSame([409, 'refused', null], [$r->status, $r->body['error'], $exp($r)], 'refused: nothing held');
    }

    /**
     * CW-1193 final review #15: a refused reserve (stock) and a unit conflict also say the reservation's `revision` and `expires_at` when the
     * order has a reservation (a released or expired one: its revision, no hold), explicit null when it has none.
     */
    public function testARefusedReserveAndAUnitConflictSayTheRevisionOfTheOrdersReservation(): void
    {
        $site = $this->site();
        $sku = $this->item('strict', 2);
        $this->listing($site, 'V1', $sku);
        $fields = static fn (\CW\OpResult $r): array => [$r->status, $r->body['error'] ?? null,
            array_key_exists('revision', $r->body) ? $r->body['revision'] : 'missing', array_key_exists('expires_at', $r->body) ? $r->body['expires_at'] : 'missing'];
        // a new order refused: explicit nulls
        self::assertSame([409, 'refused', null, null], $fields($this->reserve($site, '7501', [self::line('V1', 'a1', 'a2', 'a3')])));
        // an expired reservation (revision 2), its fresh attempt refused: the row's revision, no hold
        $this->reserve($site, '7502', [self::line('V1', 'b1')]);
        $this->now = $this->now->modify('+2 days');
        self::assertSame(1, $this->res->expireDue());
        self::assertSame([409, 'refused', 2, null], $fields($this->reserve($site, '7502', [self::line('V1', 'b1', 'b2', 'b3')])));
        // a unit id of another order: on a new order explicit nulls, on the expired one its revision
        $this->reserve($site, '7503', [self::line('V1', 'c1')]);
        self::assertSame([422, 'unit_conflict', null, null], $fields($this->reserve($site, '7504', [self::line('V1', 'c1')])));
        self::assertSame([422, 'unit_conflict', 2, null], $fields($this->reserve($site, '7502', [self::line('V1', 'c1')])));
        self::assertSame(['expired', 2], [$this->reservation($site, '7502')['status'], (int) $this->reservation($site, '7502')['revision']], 'nothing changed');
    }

    public function testAnExpiryMovesTheRevisionAndTheKeyReplaysOnlyTheSameRequest(): void
    {
        $site = $this->site();
        $sku = $this->item('strict', 10);
        $this->listing($site, 'V1', $sku);
        $this->reserve($site, '7301', [self::line('V1', '1')]);
        $this->now = $this->now->modify('+2 days');
        self::assertSame(1, $this->res->expireDue());
        self::assertSame(['expired', 2], [$this->reservation($site, '7301')['status'], (int) $this->reservation($site, '7301')['revision']]);
        $r = $this->res->release($site, '7301', 1, $this->key('rel'), 1);
        self::assertSame([409, 'reservation_changed', 'expired', 2], [$r->status, $r->body['error'], $r->body['status'], $r->body['revision']]);
        $r = $this->res->release($site, '7301', 1, $this->key('rel'), 2);
        self::assertSame([200, 'already_released', 'expired', 2], [$r->status, $r->body['result'], $r->body['status'], $r->body['revision']]);
        // one key, one request: the same request replays; another expected_revision under the same key is refused
        $key = $this->key('rel');
        $this->reserve($site, '7302', [self::line('V1', '2')]);
        $first = $this->res->release($site, '7302', 1, $key, 1);
        self::assertSame('released', $first->body['result']);
        $again = $this->res->release($site, '7302', 1, $key, 1);
        self::assertTrue($again->replayed);
        self::assertEquals($first->body, $again->body); // a stored answer comes back with its keys in canonical order
        $other = $this->res->release($site, '7302', 1, $key, 7);
        self::assertSame([422, 'idempotency_key_reused'], [$other->status, $other->body['error'] ?? null]);
        // a key used WITHOUT the field before this release replays as it did (the request it stored had no expected_revision)
        $old = $this->key('rel');
        $this->reserve($site, '7303', [self::line('V1', '3')]);
        self::assertSame('released', $this->release($site, '7303', 1, $old)->body['result']);
        self::assertTrue($this->release($site, '7303', 1, $old)->replayed);
    }
}
