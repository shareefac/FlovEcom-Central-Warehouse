<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Stock;

use CW\Caller;
use CW\Db;
use CW\Invariants;
use CW\OpResult;
use CW\Tests\Support\Documents\FixtureDocuments;
use CW\Tests\Support\StockTestCase;

/**
 * The swap release, the stock side (0093; docs/decisions.md SW13-SW20; DESIGN D3). The owner, 3 Dec 2026: "the item should not go to not
 * sellable" and "Yes, that way" to "never off sale by itself, and CW only puts the item on the count list when nothing is on its way".
 *
 * Only a paid unit cancelled NOT restockable with the reason not_on_shelf is judged, from CW's own figures at its warehouse BEFORE the cancel:
 *  - on its way (incoming > 0, or on hand 0 or below): only freed (allocated -u), no write-off, no VERIFY move, no mark; result cancelled,
 *    outcome on_its_way; an uncancel allocates it back as a restockable cancel's;
 *  - else: the cancel rule as before (write-off, or VERIFY) PLUS one Count today mark (one open per warehouse and item; a second report adds to
 *    it); the item stays on sale (no rule changed); a count booked after the mark closes it.
 * damaged / other / no reason / restockable / the rule off: as before (the reason only noted on the cancel's own row). Seen failing on 1ebf6492 on
 * its assertions (the base writes every not-restockable unit off and opens no mark).
 */
final class CancelReasonTest extends StockTestCase
{
    private const SETTING = 'stock.cancel_reason_rule';

    /** The core invariants: J1 / J4 (incoming without its invoice's arrival rows) are the invoices' to check, as IncomingStockTest leaves them. */
    protected function assertPostConditions(): void
    {
        self::assertSame([], array_values(array_filter(Invariants::check(self::$db), static fn (string $v): bool => !str_starts_with($v, 'J1 ')
            && !str_starts_with($v, 'J4 '))), 'invariants violated');
    }

    private function cancel(Caller $site, string $ref, array $units, bool $restockable, ?string $reason, ?string $key = null): OpResult
    {
        return $this->ok($this->res->cancel($site, $ref, $units, $restockable, $key ?? $this->key('cancel'), $reason));
    }

    /** @return array<string, string> unit => result|outcome */
    private static function results(OpResult $r): array
    {
        $out = [];
        foreach ($r->body['units'] as $u) {
            $out[$u['unit_id']] = $u['result'] . (isset($u['outcome']) ? '|' . $u['outcome'] : '');
        }
        return $out;
    }

    /** @return array<string, int> movement_type[/note] bucket => net units booked under $key */
    private function ledgerOf(string $key): array
    {
        $out = [];
        foreach (self::$db->all('SELECT movement_type, note, bucket, qty_delta FROM stock_ledger WHERE idem_key = ? ORDER BY id', [$key]) as $r) {
            $k = $r['movement_type'] . ($r['note'] === null ? '' : '/' . $r['note']) . ' ' . $r['bucket'];
            $out[$k] = ($out[$k] ?? 0) + (int) $r['qty_delta'];
        }
        return $out;
    }

    /** @return list<array<string, mixed>> the open Count today marks */
    private static function marks(): array
    {
        return array_map(static function (array $r): array {
            $d = json_decode((string) $r['detail'], true);
            return ['wh' => (int) $r['warehouse_id'], 'sku' => (int) $r['sku_id'], 'times' => (int) ($d['times'] ?? 0), 'first' => $d['first']['unit_id'] ?? null,
                'last' => $d['last']['unit_id'] ?? null, 'key' => $r['dedupe_key']];
        }, self::$db->all("SELECT warehouse_id, sku_id, CAST(detail AS CHAR) AS detail, dedupe_key FROM count_review WHERE source = 'not_on_shelf' AND status = 'open' ORDER BY id"));
    }

    private static function rule(string $v): void
    {
        self::$db->exec('UPDATE app_setting SET value_json = JSON_QUOTE(?) WHERE setting_key = ?', [$v, self::SETTING]);
    }

    /** $units on their way to MAIN (a final invoice's incoming). */
    private function incoming(int $sku, int $units): void
    {
        $number = FixtureDocuments::posted(self::$db, 9201, 'ADJ', 1);
        self::$db->transaction(fn (Db $db): array => $this->moves->bookForDocument(self::staff(), ['document_id' => 9201, 'doc_ref' => $number], 'doc:9201:post',
            [['type' => 'incoming', 'warehouse' => 'MAIN', 'lines' => [['document_line' => 1, 'sku_id' => $sku, 'qty' => $units]]]]));
    }

    public function testTheRuleIsSeededOnWithItsBaseline(): void
    {
        $r = self::$db->one("SELECT value_type, CAST(value_json AS CHAR) AS v, provisional, decision FROM app_setting WHERE setting_key = '" . self::SETTING . "'");
        self::assertSame(['string', '"on"', 1, 'SW13'], [$r['value_type'] ?? null, $r['v'] ?? null, (int) ($r['provisional'] ?? -1), $r['decision'] ?? null]);
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM config_change WHERE subject_type = 'setting' AND subject_key = ? AND version = 1 AND action = 'baseline'",
            [self::SETTING]));
    }

    public function testOnItsWayTheUnitIsOnlyFreedNoWriteOffNoMark(): void
    {
        $site = $this->site();
        $sku = $this->item('strict', 3);
        $this->incoming($sku, 4);
        $this->listing($site, 'V1', $sku);
        $this->commit($site, '1', [self::line('V1', 'a')]);
        $avail = $this->view($site, 'V1')['available'];
        $r = $this->cancel($site, '1', ['a'], false, 'not_on_shelf', 'c-way');
        self::assertSame(['a' => 'cancelled|on_its_way'], self::results($r), 'a result the connectors know, the outcome beside it');
        $this->assertBal(3, 0, 0, $sku);
        self::assertSame(['cancel/not_on_shelf_on_its_way allocated' => -1], $this->ledgerOf('c-way'), 'only freed, exactly a restockable cancel\'s movement');
        self::assertSame($avail + 1, $this->view($site, 'V1')['available'], 'never off sale: freed back to the shop');
        self::assertSame([], self::marks());
        // uncancelled: allocated back as a restockable-cancelled unit (no write-off to take back)
        $u = $this->ok($this->res->uncancel($site, '1', ['a'], 'u-way'));
        self::assertSame(['a' => 'uncancelled'], self::results($u));
        self::assertSame(['uncancel allocated' => 1], $this->ledgerOf('u-way'));
        $this->assertBal(3, 1, 0, $sku);
    }

    public function testNothingOnTheShelfByCwsFiguresTheUnitIsOnlyFreed(): void
    {
        $site = $this->site();
        $sku = $this->item('backorder', 0); // CW holds none on the shelf (a backorder sale)
        $this->listing($site, 'V1', $sku);
        $this->commit($site, '1', [self::line('V1', 'a')]);
        self::assertSame(['a' => 'cancelled|on_its_way'], self::results($this->cancel($site, '1', ['a'], false, 'not_on_shelf', 'c-zero')));
        self::assertSame(['cancel/not_on_shelf_on_its_way allocated' => -1], $this->ledgerOf('c-zero'));
        $this->assertBal(0, 0, 0, $sku);
        self::assertSame([], self::marks());
    }

    public function testOnTheShelfByCwsFiguresTheRuleAsBeforePlusOneCountMarkAndTheItemStaysOnSale(): void
    {
        $site = $this->site();
        $sku = $this->item('strict', 5);
        $this->listing($site, 'V1', $sku);
        $this->listing($site, 'V6', $sku, 6);
        $this->commit($site, '1', [self::line('V1', 'a', 'b')]);
        $avail = $this->view($site, 'V1')['available'];
        $policy = self::$db->value('SELECT sell_policy FROM sku WHERE id = ?', [$sku]);
        $r = $this->cancel($site, '1', ['a'], false, 'not_on_shelf', 'c-shelf');
        self::assertSame(['a' => 'cancelled|written_off'], self::results($r), 'the cancel rule as before (written off at once)');
        self::assertSame(['cancel/not_on_shelf_count allocated' => -1, 'write_off/cancel_not_restockable on_hand' => -1], $this->ledgerOf('c-shelf'));
        $this->assertBal(4, 1, 0, $sku);
        self::assertSame($avail, $this->view($site, 'V1')['available'], 'availability does not move: never an oversell, never off sale');
        self::assertSame($policy, self::$db->value('SELECT sell_policy FROM sku WHERE id = ?', [$sku]), 'the item\'s rule never changes');
        self::assertSame([['wh' => self::warehouseId('MAIN'), 'sku' => $sku, 'times' => 1, 'first' => 'a', 'last' => 'a', 'key' => 'not_on_shelf:' . self::warehouseId('MAIN') . ':' . $sku]],
            self::marks());
        // a second report of the same item (another order): the same mark, times 2, its last report
        $this->commit($site, '2', [self::line('V6', 'p')]);
        self::assertSame(['p' => 'cancelled|written_off'], self::results($this->cancel($site, '2', ['p'], false, 'not_on_shelf')));
        $m = self::marks();
        self::assertCount(1, $m, 'one open mark per warehouse and item');
        self::assertSame([2, 'a', 'p'], [$m[0]['times'], $m[0]['first'], $m[0]['last']]);
        // the written-off unit taken back: as before (the write-off taken back exactly)
        $u = $this->ok($this->res->uncancel($site, '1', ['a'], 'u-shelf'));
        self::assertSame(['a' => 'uncancelled|write_off_taken_back'], self::results($u));
    }

    /**
     * The final review (F5, SW47): two units of one item in ONE cancel are judged on a RUNNING figure: the first sees the 1 on the shelf (written
     * off, one mark), the second what that write-off left (0: only freed) - as two cancels sent one by one; the shelf never goes below 0 by it.
     */
    public function testTwoUnitsOfOneItemInOneCancelAreJudgedAsTwoCancelsWouldBe(): void
    {
        $site = $this->site();
        $sku = $this->item('strict', 1); // one on the shelf before the cancel
        $this->listing($site, 'V1', $sku);
        $this->commit($site, '1', [self::line('V1', 'a', 'b')]);
        self::assertSame(['a' => 'cancelled|written_off', 'b' => 'cancelled|on_its_way'], self::results($this->cancel($site, '1', ['a', 'b'], false, 'not_on_shelf')));
        self::assertSame(1, self::marks()[0]['times'] ?? null, 'one report: the unit judged on the shelf');
        $this->assertBal(0, 0, 0, $sku);
    }

    public function testInVerifyModeTheShelfCaseParksInVerifyAndMarks(): void
    {
        self::notRestockable('verify');
        $site = $this->site();
        $sku = $this->item('strict', 5);
        $this->listing($site, 'V1', $sku);
        $this->commit($site, '1', [self::line('V1', 'a')]);
        self::assertSame(['a' => 'cancelled_to_verify'], self::results($this->cancel($site, '1', ['a'], false, 'not_on_shelf')));
        self::assertCount(1, self::marks());
        $this->assertBal(1, 0, 0, $sku, 'VERIFY');
    }

    /** @return array<string, array{0: ?string, 1: bool, 2: string, 3: array<string, int>}> */
    public static function asBefore(): array
    {
        return [
            'damaged' => ['damaged', false, 'cancelled|written_off', ['cancel/reason_damaged allocated' => -1, 'write_off/cancel_not_restockable on_hand' => -1]],
            'other' => ['other', false, 'cancelled|written_off', ['cancel/reason_other allocated' => -1, 'write_off/cancel_not_restockable on_hand' => -1]],
            'no reason' => [null, false, 'cancelled|written_off', ['cancel allocated' => -1, 'write_off/cancel_not_restockable on_hand' => -1]],
            'restockable' => ['not_on_shelf', true, 'cancelled', ['cancel/reason_not_on_shelf allocated' => -1]],
        ];
    }

    /**
     * @param array<string, int> $ledger
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('asBefore')]
    public function testEveryOtherCancelIsAsBeforeWithTheReasonOnlyNoted(?string $reason, bool $restockable, string $result, array $ledger): void
    {
        $site = $this->site();
        $sku = $this->item('strict', 5);
        $this->incoming($sku, 2); // on its way too: it changes nothing here
        $this->listing($site, 'V1', $sku);
        $this->commit($site, '1', [self::line('V1', 'a')]);
        self::assertSame(['a' => $result], self::results($this->cancel($site, '1', ['a'], $restockable, $reason, 'c-before')));
        self::assertSame($ledger, $this->ledgerOf('c-before'));
        self::assertSame([], self::marks());
    }

    public function testTheRuleOffNotesTheReasonAndChangesNothingElse(): void
    {
        self::rule('off');
        $site = $this->site();
        $sku = $this->item('strict', 5);
        $this->incoming($sku, 2);
        $this->listing($site, 'V1', $sku);
        $this->commit($site, '1', [self::line('V1', 'a')]);
        self::assertSame(['a' => 'cancelled|written_off'], self::results($this->cancel($site, '1', ['a'], false, 'not_on_shelf', 'c-off')));
        self::assertSame(['cancel/reason_not_on_shelf allocated' => -1, 'write_off/cancel_not_restockable on_hand' => -1], $this->ledgerOf('c-off'));
        self::assertSame([], self::marks());
        // a value the rule does not know is read as off (only by hand in the database): the way before
        self::rule('maybe');
        self::assertSame('off', $this->res->cancelReasonRule());
    }

    public function testAHeldUnitIsOnlyFreedAsBefore(): void
    {
        $site = $this->site();
        $sku = $this->item('strict', 5);
        $this->listing($site, 'V1', $sku);
        $this->ok($this->reserve($site, '1', [self::line('V1', 'a')]));
        self::assertSame(['a' => 'cancelled'], self::results($this->cancel($site, '1', ['a'], false, 'not_on_shelf', 'c-held')));
        self::assertSame(['cancel/reason_not_on_shelf held' => -1], $this->ledgerOf('c-held'));
        self::assertSame([], self::marks());
    }

    public function testACountBookedAfterTheMarkClosesItAndTheNextReportOpensANewOne(): void
    {
        $site = $this->site();
        $sku = $this->item('strict', 5);
        $this->listing($site, 'V1', $sku);
        $this->commit($site, '1', [self::line('V1', 'a', 'b')]);
        $this->cancel($site, '1', ['a'], false, 'not_on_shelf');
        $id = (int) self::$db->value("SELECT id FROM count_review WHERE source = 'not_on_shelf'");
        // a count of another item, or of this item at another warehouse, closes nothing
        $other = $this->item('strict', 2);
        $this->book('count', $other, 2, 'MAIN', '2026-09-26T17:00:00Z');
        self::assertCount(1, self::marks());
        // the item counted at MAIN: the mark closes in the count's own transaction
        $this->book('count', $sku, 3, 'MAIN', '2026-09-26T17:30:00Z');
        self::assertSame([], self::marks());
        self::assertSame(['resolved', 'counted', 'not_on_shelf:' . self::warehouseId('MAIN') . ':' . $sku . '#' . $id], array_values(array_map('strval', (array) self::$db->one(
            'SELECT CAST(status AS CHAR), resolution, dedupe_key FROM count_review WHERE id = ?', [$id]))));
        // reported again later: a new mark
        $this->cancel($site, '1', ['b'], false, 'not_on_shelf');
        self::assertSame([1], array_column(self::marks(), 'times'));
    }

    /**
     * The final review (5, SW41): `reason` is never part of the cancel's identity. A reasonless cancel (as the release before sends and hashes it)
     * whose answer was lost, retried with its reason under the same key: the stored answer, whenever it was stored (no clock, no 0093 date);
     * nothing booked twice.
     */
    public function testAReasonlessCancelRetriedWithItsReasonIsTheStoredAnswer(): void
    {
        $site = $this->site();
        $sku = $this->item('strict', 5);
        $this->listing($site, 'V1', $sku);
        $this->commit($site, '1', [self::line('V1', 'a')]);
        $this->incoming($sku, 1);
        $old = $this->cancel($site, '1', ['a'], false, null, 'c-old');
        $retry = $this->res->cancel($site, '1', ['a'], false, 'c-old', 'not_on_shelf');
        self::assertSame([200, true], [$retry->status, $retry->replayed], (string) json_encode($retry->body));
        self::assertEquals($old->body, $retry->body, 'the stored answer (the cancel happened)');
        self::assertSame(['cancel allocated' => -1, 'write_off/cancel_not_restockable on_hand' => -1], $this->ledgerOf('c-old'), 'booked once');
    }

    /**
     * The final review (5, SW41): a cancel with a reason, retried under the same key with the same reason, another reason or none: the stored answer
     * each time (as the release before would replay it); another unit list or restockable under that key: another request (422).
     */
    public function testTheSameKeyReplaysWhateverTheReasonAndAnotherUnitListOrRestockableIsAnotherRequest(): void
    {
        $site = $this->site();
        $sku = $this->item('strict', 0);
        $this->incoming($sku, 1);
        $this->listing($site, 'V1', $sku);
        $this->commit($site, '1', [self::line('V1', 'a', 'b')]);
        $first = $this->cancel($site, '1', ['a'], false, 'not_on_shelf', 'c-rep');
        foreach (['not_on_shelf', 'damaged', null] as $reason) {
            $again = $this->res->cancel($site, '1', ['a'], false, 'c-rep', $reason);
            self::assertSame([200, true], [$again->status, $again->replayed], 'reason ' . ($reason ?? 'none') . ': ' . json_encode($again->body));
            self::assertEquals($first->body, $again->body);
        }
        $units = $this->res->cancel($site, '1', ['a', 'b'], false, 'c-rep', 'not_on_shelf');
        self::assertSame([422, 'idempotency_key_reused'], [$units->status, $units->body['error'] ?? null], 'another unit list');
        $restock = $this->res->cancel($site, '1', ['a'], true, 'c-rep', 'not_on_shelf');
        self::assertSame([422, 'idempotency_key_reused'], [$restock->status, $restock->body['error'] ?? null], 'restockable');
        self::assertSame(['cancel/not_on_shelf_on_its_way allocated' => -1], $this->ledgerOf('c-rep'), 'booked once');
    }
}
