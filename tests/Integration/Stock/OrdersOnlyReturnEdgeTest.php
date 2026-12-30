<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Stock;

use CW\Caller;
use CW\Tests\Support\MappingTestCase;
use CW\Tests\Support\OpWorkers;

/**
 * CW-1327 (docs/decisions.md RW1, RW4), mostly the independent tester's cases: the edges of the count rule, a question that is over because the
 * label was cancelled or a later try needs no count, and items really merged (and the merge undone) by Mapping\DecisionService around it.
 */
final class OrdersOnlyReturnEdgeTest extends MappingTestCase
{
    use OpWorkers;

    private const AT = '2026-09-26T17:00:00Z';
    private const EARLY = '2026-09-26T13:00:00Z';

    protected function tearDown(): void
    {
        $this->stopWorkers();
        parent::tearDown();
    }

    private function shop(string $code = 'hayativapes'): Caller
    {
        $site = $this->site($code, 'shadow');
        self::$db->exec("UPDATE channel SET kind = 'orders_only' WHERE id = ?", [$site->channelId]);
        return $site;
    }

    private static function code(int $sku): string
    {
        return (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$sku]);
    }

    /** @return array{0: Caller, 1: int} the shop and the item of its order W700.1: 3 units sent at 12:00, 7 of 10 left */
    private function sent(string $policy = 'strict'): array
    {
        $site = $this->shop();
        $a = $this->item($policy, 10);
        $units = ['W700.1.1', 'W700.1.2', 'W700.1.3'];
        $this->ok($this->commit($site, 'W700.1', [self::line(self::code($a), ...$units)], 'unreserved'));
        $this->ok($this->ship($site, 'W700.1', $units));
        $this->assertBal(7, 0, 0, $a);
        return [$site, $a];
    }

    private function back(Caller $site, string $at = self::AT, ?string $early = self::EARLY, string $unit = 'W700.1.1'): string
    {
        return (string) $this->ok($this->res->returnUnits($site, 'W700.1', [$unit], $this->key('back'), $at, $early, 'wp:9'))->body['units'][0]['result'];
    }

    /** The label of the unit's parcel is cancelled. */
    private function unlabel(Caller $site, string $at, string $early): string
    {
        return (string) $this->ok($this->res->unship($site, 'W700.1', ['W700.1.1'], $at, $this->key('unship'), $early))->body['units'][0]['result'];
    }

    /** @return list<array{0: int, 1: string, 2: ?string, 3: ?string}> item, status, resolution, reason */
    private static function questions(string $source = 'orders_only_back'): array
    {
        return array_map(static fn (array $r): array => [(int) $r['sku_id'], (string) $r['status'], $r['resolution'], $r['reason']], self::$db->all(
            "SELECT sku_id, status, resolution, JSON_UNQUOTE(JSON_EXTRACT(detail, '$.reason')) AS reason FROM count_review WHERE source = ? ORDER BY id", [$source]));
    }

    // ---- the count rule ---------------------------------------------------------------------------------------------------------------

    /** @return array<string, array{0: string, 1: int, 2: ?string, 3: string, 4: int}> the count's time, what it found, `earliest`, the answer, on hand */
    public static function edges(): array
    {
        return [
            'a microsecond before the earliest time' => ['2026-09-26T12:59:59.999999Z', 7, self::EARLY, 'returned', 8],
            'at the earliest time' => ['2026-09-26T13:00:00Z', 7, self::EARLY, 'needs_count', 7],
            'at the press' => [self::AT, 7, self::EARLY, 'needs_count', 7],
            'ten minutes after it' => ['2026-09-26T17:10:00Z', 8, self::EARLY, 'needs_count', 8],
            'a microsecond later' => ['2026-09-26T17:10:00.000001Z', 8, self::EARLY, 'returned_pre_count', 8],
            'no earliest time: at the dispatch' => ['2026-09-26T12:00:00Z', 7, null, 'needs_count', 7],
            'no earliest time: a second before the dispatch' => ['2026-09-26T11:59:59Z', 10, null, 'returned', 8],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('edges')]
    public function testTheEdgesOfTheCountRule(string $counted, int $qty, ?string $early, string $result, int $onHand): void
    {
        [$site, $a] = $this->sent();
        $this->book('count', $a, $qty, 'MAIN', $counted);
        self::assertSame($result, $this->back($site, self::AT, $early));
        $this->assertBal($onHand, 0, 0, $a);
    }

    public function testACountBegunBeforeThePressAndMadeFinalAfterItStandsAndAPersonIsTold(): void
    {
        [$site, $a] = $this->sent();
        self::assertSame('returned', $this->back($site));
        $this->book('count', $a, 8, 'MAIN', '2026-09-26T16:00:00Z'); // the goods were on the shelf
        $this->assertBal(8, 0, 0, $a);
        self::assertSame(['open'], array_column(self::questions('count_after_movements'), 1));
    }

    public function testOneCountAnswersEveryUnitOfTheItem(): void
    {
        [$site, $a] = $this->sent();
        $this->book('count', $a, 9, 'MAIN', '2026-09-26T14:00:00Z');
        $both = fn (): array => array_column($this->ok($this->res->returnUnits($site, 'W700.1', ['W700.1.2', 'W700.1.1'], $this->key('b'), self::AT, self::EARLY))->body['units'],
            'result', 'unit_id');
        self::assertSame(['W700.1.1' => 'needs_count', 'W700.1.2' => 'needs_count'], $both());
        $this->book('count', $a, 9, 'MAIN', '2026-09-26T17:59:00Z');
        self::assertSame(['W700.1.1' => 'returned_pre_count', 'W700.1.2' => 'returned_pre_count'], $both());
        $this->assertBal(9, 0, 0, $a);
    }

    public function testAUnitWhoseOnHandWasNeverTakenOffComesBackOnce(): void
    {
        $site = $this->shop();
        $a = $this->item('strict', 10);
        $this->ok($this->commit($site, 'W700.1', [self::line(self::code($a), 'W700.1.1')], 'unreserved'));
        $this->book('count', $a, 9, 'MAIN', '2026-09-26T12:30:00Z'); // the parcel left at 12:00 and is reported now
        self::assertSame('shipped_pre_count', $this->ok($this->ship($site, 'W700.1', ['W700.1.1']))->body['units'][0]['result']);
        self::assertSame('returned', $this->back($site));
        $this->assertBal(10, 0, 0, $a);
    }

    public function testASecondDispatchIsJudgedOnItsOwn(): void
    {
        [$site, $a] = $this->sent();
        self::assertSame('unshipped', $this->unlabel($site, '2026-09-26T12:30:00Z', '2026-09-26T12:20:00Z'));
        $this->ok($this->ship($site, 'W700.1', ['W700.1.1'], '2026-09-26T16:00:00Z'));
        self::assertSame('needs_count', $this->back($site, '2026-09-26T15:00:00Z'), 'said to be back before it was sent again');
        self::assertSame([[$a, 'open', null, 'time_unclear']], self::questions());
        $this->assertBal(7, 0, 0, $a);
    }

    public function testAReturnOfAnotherParcelThanTheOneTheUnitWasLastSentInChangesNothing(): void
    {
        $site = $this->shop();
        $a = $this->item('strict', 10);
        $units = ['W700.1.1', 'W700.1.2', 'W700.1.3'];
        $this->ok($this->commit($site, 'W700.1', [self::line(self::code($a), ...$units)], 'unreserved'));
        $send = fn (array $u, string $at, ?string $note): \CW\OpResult => $this->ok($this->res->ship($site, 'W700.1', $u, $at, $this->key('ship'), $note));
        $back = fn (string $unit, ?string $note): string => (string) $this->ok($this->res->returnUnits($site, 'W700.1', [$unit], $this->key('back'), self::AT, self::EARLY, $note))
            ->body['units'][0]['result'];
        $send(['W700.1.1', 'W700.1.2'], '2026-09-26T12:00:00Z', 'wp:10');
        $send(['W700.1.3'], '2026-09-26T12:00:00Z', null);
        self::assertSame('unshipped', $this->unlabel($site, '2026-09-26T12:30:00Z', '2026-09-26T12:20:00Z'));
        $send(['W700.1.1'], '2026-09-26T16:00:00Z', 'wp:20');
        $this->assertBal(7, 0, 0, $a);

        self::assertSame('not_shipped', $back('W700.1.1', 'wp:10'), 'the goods of parcel 10 never left; the customer has parcel 20');
        self::assertSame(['shipped', []], [$this->unitState($site, 'W700.1.1'), self::questions()], 'a person looks: nothing is asked or changed');
        $this->assertBal(7, 0, 0, $a);
        self::assertSame('returned', $back('W700.1.1', 'wp:20'));
        self::assertSame('returned', $back('W700.1.2', null), 'a return that names no parcel is judged as before');
        self::assertSame('returned', $back('W700.1.3', 'wp:30'), 'so is a dispatch that CW has no parcel of');
        $this->assertBal(10, 0, 0, $a);
    }

    public function testAnotherShopCannotTouchTheUnit(): void
    {
        [, $a] = $this->sent();
        $elux = $this->shop('eluxsalt');
        self::refused(404, 'unknown_order', fn () => $this->res->returnUnits($elux, 'W700.1', ['W700.1.1'], $this->key('x'), self::AT, self::EARLY));
        $this->assertBal(7, 0, 0, $a);
    }

    public function testAKeyIsForOneBodyOnly(): void
    {
        [$site, $a] = $this->sent();
        $call = fn (string $unit, string $at, ?string $early, ?string $note): array => (static fn ($r): array => [$r->status, $r->body['error'] ?? $r->body['units'][0]['result']])(
            $this->res->returnUnits($site, 'W700.1', [$unit], 'K1', $at, $early, $note));
        self::assertSame([200, 'returned'], $call('W700.1.1', self::AT, self::EARLY, 'wp:9'));
        self::assertSame([200, 'returned'], $call('W700.1.1', self::AT, self::EARLY, 'wp:9'), 'the stored answer');
        foreach ([['W700.1.2', self::AT, self::EARLY, 'wp:9'], ['W700.1.1', '2026-09-26T17:00:01Z', self::EARLY, 'wp:9'], ['W700.1.1', self::AT, null, 'wp:9'],
            ['W700.1.1', self::AT, self::EARLY, null], ['W700.1.1', self::AT, self::EARLY, 'wp:10']] as $other) {
            self::assertSame([422, 'idempotency_key_reused'], $call(...$other), json_encode($other));
        }
        $this->assertBal(8, 0, 0, $a);
    }

    // ---- a question that is over ------------------------------------------------------------------------------------------------------

    public function testALabelCancelledAfterCwAskedLeavesNoQuestionOpen(): void
    {
        [$site, $a] = $this->sent();
        $this->book('count', $a, 7, 'MAIN', '2026-09-26T14:00:00Z');
        self::assertSame('needs_count', $this->back($site));
        self::assertSame('needs_count', $this->unlabel($site, '2026-09-26T14:30:00Z', self::EARLY), 'a cancel that waits for a count itself');
        self::assertSame([[$a, 'open', null, 'count_between']], self::questions(), 'closes nothing');
        $this->book('count', $a, 8, 'MAIN', '2026-09-26T17:59:00Z');
        self::assertSame('unshipped_pre_count', $this->unlabel($site, '2026-09-26T14:30:00Z', self::EARLY));
        self::assertSame([[$a, 'resolved', 'unshipped', 'count_between']], self::questions(), 'nobody counts for goods that will never be marked back');
        self::assertSame('not_shipped', $this->back($site));
        $this->assertBal(8, 1, 0, $a);
    }

    public function testGoodsMarkedBackLeaveNoQuestionAboutTheirLabelOpen(): void
    {
        [$site, $a] = $this->sent();
        $this->book('count', $a, 7, 'MAIN', '2026-09-26T14:00:00Z');
        self::assertSame('needs_count', $this->unlabel($site, '2026-09-26T15:00:00Z', self::EARLY));
        self::assertSame(['open'], array_column(self::questions('orders_only_return'), 1));
        self::assertSame('returned', $this->back($site, self::AT, '2026-09-26T16:00:00Z'));
        self::assertSame([[$a, 'resolved', 'returned', 'count_between']], self::questions('orders_only_return'));
        $this->assertBal(8, 0, 0, $a);
    }

    public function testAQuestionThatALaterTryNeedsNoCountForSaysSo(): void
    {
        [$site, $a] = $this->sent();
        $at = '2026-09-26T18:06:00Z'; // the shop's clock is 6 minutes ahead
        self::assertSame('needs_count', $this->back($site, $at));
        $this->now = $this->now->modify('+60 minutes');
        self::assertSame('returned', $this->back($site, $at));
        $this->assertBal(8, 0, 0, $a);
        self::assertSame([[$a, 'resolved', 'returned', 'time_unclear']], self::questions());
        self::assertStringNotContainsString('counted', (string) self::$db->value('SELECT note FROM count_review'), 'nobody counted, and 1 was added');
    }

    // ---- items merged, for real -------------------------------------------------------------------------------------------------------

    /** @return array{0: Caller, 1: int, 2: int, 3: int, 4: int} sent() of an item that can be merged; a second item, 20 on hand; a website's listing of each */
    private function two(): array
    {
        [$site, $a] = $this->sent('legacy');
        $b = $this->item('legacy', 20);
        $vpg = $this->site('vapeandgo', 'shadow');
        return [$site, $a, $b, $this->listing($vpg, '1', $a), $this->listing($vpg, '2', $b)];
    }

    public function testMergedThenBack(): void
    {
        [$site, $a, $b, $la] = $this->two();
        $this->decideAt('2026-09-26T12:30:00Z', 'merge_skus', $la, ['sku_id' => $b, 'merge_from_sku_id' => $a]);
        $this->assertBal(27, 0, 0, $b);
        self::assertSame('needs_count', $this->back($site), 'also when it was merged before the goods were back');
        self::assertSame([[$b, 'open', null, 'item_merged']], self::questions());
        $this->book('count', $b, 28, 'MAIN', '2026-09-26T17:59:00Z');
        self::assertSame('returned_pre_count', $this->back($site));
        $this->assertBal(28, 0, 0, $b);
        $this->assertBal(0, 0, 0, $a);
    }

    public function testTheKeptItemCountedAfterTheMergeAnswersWhatWasAskedBeforeIt(): void
    {
        [$site, $a, $b, $la] = $this->two();
        $this->book('count', $a, 7, 'MAIN', '2026-09-26T14:00:00Z');
        self::assertSame('needs_count', $this->back($site));
        $this->book('count', $b, 20, 'MAIN', '2026-09-26T17:20:00Z'); // after CW asked, but the two were two items then
        $this->decideAt('2026-09-26T17:30:00Z', 'merge_skus', $la, ['sku_id' => $b, 'merge_from_sku_id' => $a]);
        $this->book('count', $b, 28, 'MAIN', '2026-09-26T17:59:00Z'); // the count CW asked for, on the only item left
        self::assertSame('returned_pre_count', $this->back($site), 'one count is enough');
        $this->assertBal(28, 0, 0, $b);
        self::assertSame(['resolved', 'counted'], array_slice(self::questions()[0], 1, 2));
    }

    public function testTheKeptItemCountedBeforeTheMergeDoesNotAnswer(): void
    {
        [$site, $a, $b, $la] = $this->two();
        $this->book('count', $a, 7, 'MAIN', '2026-09-26T14:00:00Z');
        self::assertSame('needs_count', $this->back($site));
        $this->book('count', $b, 20, 'MAIN', '2026-09-26T17:20:00Z');
        $this->decideAt('2026-09-26T17:30:00Z', 'merge_skus', $la, ['sku_id' => $b, 'merge_from_sku_id' => $a]);
        self::assertSame('needs_count', $this->back($site));
        self::assertSame([[$a, 'resolved', 'moved', 'count_between'], [$b, 'open', null, 'item_merged']], self::questions());
        $this->assertBal(27, 0, 0, $b);
    }

    public function testACountOfTheKeptItemFromBeforeTheMergeDoesNotAnswerAQuestionAskedAfterIt(): void
    {
        [$site, $a, $b, $la] = $this->two();
        $this->decideAt('2026-09-26T17:20:00Z', 'merge_skus', $la, ['sku_id' => $b, 'merge_from_sku_id' => $a]); // the goods are back since 17:00
        self::assertSame('needs_count', $this->back($site));
        self::assertSame([[$b, 'open', null, 'item_merged']], self::questions());
        $this->book('count', $b, 20, 'MAIN', '2026-09-26T17:10:00Z'); // counted when the two were two items, made final after CW asked
        self::assertSame('needs_count', $this->back($site), 'that count cannot have the other item\'s goods');
        self::assertSame([[$b, 'open', null, 'item_merged']], self::questions());
        $this->book('count', $b, 28, 'MAIN', '2026-09-26T17:59:00Z');
        self::assertSame('returned_pre_count', $this->back($site));
        $this->assertBal(28, 0, 0, $b);
    }

    /** Asked and counted, then another item's stock came onto it before the next try: whose count has the goods? One more count says it. */
    public function testACountOfTheSameItemFromBeforeAMergeIntoItDoesNotAnswer(): void
    {
        [$site, $a, $b, , $lb] = $this->two();
        $this->book('count', $a, 7, 'MAIN', '2026-09-26T14:00:00Z');
        self::assertSame('needs_count', $this->back($site));
        $this->book('count', $a, 7, 'MAIN', '2026-09-26T17:20:00Z'); // the goods were not found here
        $this->decideAt('2026-09-26T17:30:00Z', 'merge_skus', $lb, ['sku_id' => $a, 'merge_from_sku_id' => $b]);
        $this->assertBal(27, 0, 0, $a);
        self::assertSame('needs_count', $this->back($site));
        self::assertSame([[$a, 'resolved', 'moved', 'count_between'], [$a, 'open', null, 'count_between']], self::questions(), 'another figure, another question');
        $this->book('count', $a, 28, 'MAIN', '2026-09-26T17:59:00Z');
        self::assertSame('returned_pre_count', $this->back($site));
        $this->assertBal(28, 0, 0, $a);
    }

    public function testAMergeUndoneAfterTheCountThatWasAskedForIsNeverAddedTo(): void
    {
        [$site, $a, $b, $la] = $this->two();
        $this->decideAt('2026-09-26T17:10:00Z', 'merge_skus', $la, ['sku_id' => $b, 'merge_from_sku_id' => $a]);
        self::assertSame('needs_count', $this->back($site));
        $this->book('count', $b, 28, 'MAIN', '2026-09-26T17:30:00Z'); // 27 and the one that came back
        $this->decideAt('2026-09-26T17:40:00Z', 'split', $la);
        $this->assertBal(7, 0, 0, $a);
        self::assertSame('needs_count', $this->back($site), '28 are in the building and 28 are on hand');
        self::assertSame(28, $this->bal($a)['on_hand'] + $this->bal($b)['on_hand']);
        self::assertSame([[$b, 'resolved', 'moved', 'item_merged'], [$a, 'open', null, 'item_merged']], self::questions(), 'the question stands on the item that lives again');
        $this->book('count', $a, 8, 'MAIN', '2026-09-26T17:59:00Z');
        self::assertSame('returned_pre_count', $this->back($site));
        $this->assertBal(8, 0, 0, $a);
    }

    public function testAMergeCountedAndUndoneBeforeTheFirstTryIsNeverAddedTo(): void
    {
        [$site, $a, $b, $la] = $this->two();
        $this->decideAt('2026-09-26T17:10:00Z', 'merge_skus', $la, ['sku_id' => $b, 'merge_from_sku_id' => $a]);
        $this->book('count', $b, 28, 'MAIN', '2026-09-26T17:30:00Z');
        $this->decideAt('2026-09-26T17:40:00Z', 'split', $la);
        self::assertSame('needs_count', $this->back($site));
        self::assertSame(28, $this->bal($a)['on_hand'] + $this->bal($b)['on_hand']);
    }

    public function testAnItemMergedIntoTheOneThatWasSentMayBringTheGoodsInItsCount(): void
    {
        [$site, $a, $b, , $lb] = $this->two();
        $this->book('count', $b, 21, 'MAIN', '2026-09-26T16:00:00Z'); // the goods that came back were put with the second item
        $this->decideAt('2026-09-26T17:30:00Z', 'merge_skus', $lb, ['sku_id' => $a, 'merge_from_sku_id' => $b]);
        $this->assertBal(28, 0, 0, $a);
        self::assertSame('needs_count', $this->back($site), '28 are in the building');
        $this->assertBal(28, 0, 0, $a);
        self::assertSame([[$a, 'open', null, 'item_merged']], self::questions());
        self::assertSame('returned', $this->back($site, '2026-09-26T17:50:00Z', '2026-09-26T17:40:00Z', 'W700.1.2'),
            'a unit that came back after the merge: no count of the second item can have it');
        $this->assertBal(29, 0, 0, $a);
        $this->book('count', $a, 29, 'MAIN', '2026-09-26T17:59:00Z');
        self::assertSame('returned_pre_count', $this->back($site));
        $this->assertBal(29, 0, 0, $a);
    }

    // ---- races ------------------------------------------------------------------------------------------------------------------------

    private function waiting(string $table, int $n): void
    {
        for ($i = 0; $i < 5000 && $this->locks($table, 'WAITING') < $n; $i++) {
            usleep(4_000);
        }
        self::assertGreaterThanOrEqual($n, $this->locks($table, 'WAITING'), "{$n} waiting on {$table}");
    }

    public function testTheGoodsAndTheirLabelCancelAtTheSameMomentComeBackOnce(): void
    {
        [$site, $a] = $this->sent();
        $hold = self::session();
        $hold->one("SELECT id FROM reservation WHERE order_ref = 'W700.1' FOR UPDATE");
        $w = [];
        foreach (['return', 'unship', 'return'] as $i => $op) {
            $w[] = $this->spawn([self::op($site, $op, ['order_ref' => 'W700.1', 'unit_ids' => ['W700.1.1'], 'key' => "r-{$i}", 'at' => self::AT, 'earliest' => self::EARLY])]);
            $this->waiting('reservation', $i + 1);
        }
        $hold->pdo()->commit();
        $got = array_map(fn (int $i): string => (string) $this->collect($i)['results'][0]['body']['units'][0]['result'], $w);
        $back = $this->unitState($site, 'W700.1.1') === 'returned';
        self::assertSame($back ? 1 : 0, count(array_keys([$got[0], $got[2]], 'returned', true)), json_encode($got));
        self::assertSame($back ? 'returned' : 'unshipped', $got[1], json_encode($got));
        $this->assertBal(8, $back ? 0 : 1, 0, $a);
    }

    public function testSixQuestionsAtTheSameMomentAreAllAsked(): void
    {
        $site = $this->shop();
        $hold = self::session();
        $items = [];
        for ($i = 0; $i < 6; $i++) {
            $items[] = $a = $this->item('strict', 10);
            $this->ok($this->commit($site, "W71{$i}.1", [self::line(self::code($a), "W71{$i}.1.1")], 'unreserved'));
            $this->ok($this->ship($site, "W71{$i}.1", ["W71{$i}.1.1"]));
            $this->book('count', $a, 9, 'MAIN', '2026-09-26T14:00:00Z');
        }
        $hold->all('SELECT sku_id FROM stock_balance WHERE warehouse_id = ? AND sku_id IN (' . implode(',', $items) . ') FOR UPDATE', [self::warehouseId('MAIN')]);
        $w = [];
        for ($i = 0; $i < 6; $i++) {
            $w[] = $this->spawn([self::op($site, 'return', ['order_ref' => "W71{$i}.1", 'unit_ids' => ["W71{$i}.1.1"], 'key' => "q-{$i}", 'at' => self::AT, 'earliest' => self::EARLY])]);
        }
        $this->waiting('stock_balance', 6);
        $hold->pdo()->commit();
        foreach ($w as $i) {
            $r = $this->collect($i);
            self::assertSame('needs_count', $r['results'][0]['body']['units'][0]['result'] ?? null, json_encode($r));
        }
        self::assertCount(6, self::questions());
    }

    public function testAReturnBeforeAMergeOfTheSameMomentGoesAlongWithTheStock(): void
    {
        [$site, $a, $b, $la] = $this->two();
        $hold = self::session();
        $hold->one('SELECT on_hand FROM stock_balance WHERE warehouse_id = ? AND sku_id = ? FOR UPDATE', [self::warehouseId('MAIN'), $a]);
        $back = $this->spawn([self::op($site, 'return', ['order_ref' => 'W700.1', 'unit_ids' => ['W700.1.1'], 'key' => 'm-1', 'at' => self::AT, 'earliest' => self::EARLY])]);
        $this->waiting('stock_balance', 1);
        $merge = $this->spawn([['op' => 'decide', 'staff_id' => $this->staffUser('mapping_lead')->staffUserId, 'request' => ['action' => 'merge_skus', 'listing_id' => $la,
            'expected_map_version' => $this->version($la), 'sku_id' => $b, 'merge_from_sku_id' => $a]]]);
        $this->waiting('sku', 1);
        $hold->pdo()->commit();
        self::assertSame('returned', $this->collect($back)['results'][0]['body']['units'][0]['result'] ?? null);
        self::assertSame('applied', $this->collect($merge)['results'][0]['result'] ?? null);
        $this->assertBal(0, 0, 0, $a);
        $this->assertBal(28, 0, 0, $b);
    }
}
