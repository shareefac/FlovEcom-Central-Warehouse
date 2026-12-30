<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Counts;

use CW\Caller;

/**
 * CW-1327 (docs/decisions.md RW1, RW4): goods of a WooCommerce shop's sent order that came back, around real count sheets: a line booked under an
 * earlier line's time (CT3), a count that was put back (CT7: one line, or the whole sheet) and an accepted question whose item was taken apart again.
 */
final class OrdersOnlyReturnCountsTest extends CountsTestCase
{
    private const AT = '2026-09-26T17:00:00Z';
    private const EARLY = '2026-09-26T13:00:00Z';

    /** @return array{0: Caller, 1: int} the shop and the item of its order W700.1: 3 units sent at 12:00, 7 of 10 left */
    private function sent(string $policy = 'strict', int $had = 10): array
    {
        $site = $this->site('hayativapes', 'shadow');
        self::$db->exec("UPDATE channel SET kind = 'orders_only' WHERE id = ?", [$site->channelId]);
        $a = $this->item($policy, $had);
        $units = ['W700.1.1', 'W700.1.2', 'W700.1.3'];
        $this->ok($this->commit($site, 'W700.1', [self::line((string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$a]), ...$units)], 'unreserved'));
        $this->ok($this->ship($site, 'W700.1', $units));
        self::assertSame($had - 3, $this->onHand($a));
        return [$site, $a];
    }

    private function back(Caller $site, string $at = self::AT, string $early = self::EARLY): string
    {
        return (string) $this->ok($this->res->returnUnits($site, 'W700.1', ['W700.1.1'], $this->key('back'), $at, $early, 'wp:9'))->body['units'][0]['result'];
    }

    /** @return list<array{0: int, 1: string, 2: ?string, 3: ?string}> item, status, resolution, reason */
    private static function questions(): array
    {
        return array_map(static fn (array $r): array => [(int) $r['sku_id'], (string) $r['status'], $r['resolution'], $r['reason']], self::$db->all(
            "SELECT sku_id, status, resolution, JSON_UNQUOTE(JSON_EXTRACT(detail, '$.reason')) AS reason FROM count_review WHERE source = 'orders_only_back' ORDER BY id"));
    }

    /** A sheet of one item, counted and made final at $at. */
    private function counted(Caller $who, int $sku, int $qty, string $at): int
    {
        $this->now = new \DateTimeImmutable($at);
        $sheet = $this->sheet($who, [$sku]);
        $this->enter($who, $sheet, $sku, $qty);
        return $this->post($who, $sheet)->id;
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: int}> the item's own count time, what it found, the answer, on hand */
    public static function midnight(): array
    {
        return [
            'counted at 00:04 UK, booked under 23:58' => ['2026-09-26T23:04:00Z', 8, 'needs_count', 8],
            'counted at 23:59 UK, booked under 23:58' => ['2026-09-26T22:59:00Z', 7, 'returned', 8],
        ];
    }

    /** The day it came back starts at 00:00 UK (23:00 UTC in September), and a sheet may book a line up to ten minutes before its own time (CT3). */
    #[\PHPUnit\Framework\Attributes\DataProvider('midnight')]
    public function testALineBookedUnderAnEarlierLinesTimeIsJudgedByItsOwn(string $own, int $found, string $result, int $onHand): void
    {
        [$site, $a] = $this->sent();
        $first = $this->item('strict', 5);
        $sc = $this->staffUser('stock_controller');
        $this->now = new \DateTimeImmutable('2026-09-26T22:50:00Z');
        $sheet = $this->sheet($sc, [$first, $a]);
        $this->now = new \DateTimeImmutable('2026-09-26T22:58:00Z');
        $this->enter($sc, $sheet, $first, 5);
        $this->now = new \DateTimeImmutable($own);
        $this->enter($sc, $sheet, $a, $found);
        $this->post($sc, $sheet);
        self::assertSame('2026-09-26 22:58:00.000000', $this->countedAt($a), 'the item\'s count time is the other line\'s');

        $this->now = new \DateTimeImmutable('2026-09-27T08:01:00Z');
        self::assertSame($result, $this->back($site, '2026-09-27T08:00:00Z', '2026-09-26T23:00:00Z'));
        self::assertSame($onHand, $this->onHand($a));
    }

    public function testACountThatWasPutBackAnswersNothing(): void
    {
        [$site, $a] = $this->sent();
        $this->book('count', $a, 7, 'MAIN', '2026-09-26T14:00:00Z');
        self::assertSame('needs_count', $this->back($site));
        $sc = $this->staffUser('stock_controller');
        $sheet = $this->counted($sc, $a, 8, '2026-09-26T18:10:00Z');
        self::assertSame(8, $this->onHand($a));
        $this->reviews->rejectLine($sc, $sheet, 1, 'counted the wrong shelf');
        self::assertSame(7, $this->onHand($a), 'the figure of before, without the goods');

        self::assertSame('needs_count', $this->back($site));
        self::assertSame([[$a, 'open', null, 'count_between']], self::questions(), 'somebody still has to count');
        self::assertSame(7, $this->onHand($a));
        $this->counted($sc, $a, 8, '2026-09-26T18:30:00Z');
        self::assertSame('returned_pre_count', $this->back($site));
        self::assertSame([8, [[$a, 'resolved', 'counted', 'count_between']]], [$this->onHand($a), self::questions()]);
    }

    public function testASheetThatWasCancelledAnswersNothing(): void
    {
        [$site, $a] = $this->sent();
        $this->book('count', $a, 7, 'MAIN', '2026-09-26T14:00:00Z');
        self::assertSame('needs_count', $this->back($site));
        $sc = $this->staffUser('stock_controller');
        $sheet = $this->counted($sc, $a, 8, '2026-09-26T18:10:00Z');
        $this->later('5 minutes');
        $this->sheets->reverse($sc, $sheet, 'entered_in_error', 'the wrong warehouse'); // books a copy of the count, the other way round
        self::assertSame(7, $this->onHand($a));
        self::assertSame('needs_count', $this->back($site));
        self::assertSame([[$a, 'open', null, 'count_between']], self::questions());
        self::assertSame(7, $this->onHand($a));
    }

    /** The difference is below both limits: the line has no check of its own, only the sheet's paper says that it was taken back. */
    public function testACancelledSheetWhoseLineHadNoCheckAnswersNothing(): void
    {
        [$site, $a] = $this->sent('strict', 100);
        $this->book('count', $a, 97, 'MAIN', '2026-09-26T14:00:00Z');
        self::assertSame('needs_count', $this->back($site));
        $sc = $this->staffUser('stock_controller');
        $sheet = $this->counted($sc, $a, 98, '2026-09-26T18:10:00Z');
        self::assertSame(['none', null], [$this->sheetLine($sheet, $a)['review'], $this->sheetLine($sheet, $a)['reversal_document_id']]);
        $this->later('5 minutes');
        $this->sheets->reverse($sc, $sheet, 'entered_in_error', 'the wrong warehouse');
        self::assertSame(97, $this->onHand($a));
        self::assertSame('needs_count', $this->back($site));
        self::assertSame(97, $this->onHand($a));
    }

    public function testTheCountCwAskedForAnswersAlsoUnderAnEarlierLinesTime(): void
    {
        [$site, $a] = $this->sent();
        $this->book('count', $a, 7, 'MAIN', '2026-09-26T14:00:00Z');
        $first = $this->item('strict', 5);
        $sc = $this->staffUser('stock_controller');
        $this->now = new \DateTimeImmutable('2026-09-26T16:55:00Z');
        $sheet = $this->sheet($sc, [$first, $a]);
        $this->now = new \DateTimeImmutable('2026-09-26T16:58:00Z');
        $this->enter($sc, $sheet, $first, 5);
        $this->now = new \DateTimeImmutable('2026-09-26T17:01:00Z');
        self::assertSame('needs_count', $this->back($site));
        $this->now = new \DateTimeImmutable('2026-09-26T17:05:00Z');
        $this->enter($sc, $sheet, $a, 8);
        $this->now = new \DateTimeImmutable('2026-09-26T17:06:00Z');
        $this->post($sc, $sheet);
        self::assertSame('2026-09-26 16:58:00.000000', $this->countedAt($a), 'booked under the first line\'s time');
        $this->now = new \DateTimeImmutable('2026-09-26T18:01:00Z');
        self::assertSame('returned_pre_count', $this->back($site), 'this is the count CW asked for');
        self::assertSame(8, $this->onHand($a));
    }

    /** The label cancel asks the same question (HY10): a count that was put back does not answer it either. */
    public function testACountThatWasPutBackDoesNotAnswerALabelCancel(): void
    {
        [$site, $a] = $this->sent();
        $this->book('count', $a, 7, 'MAIN', '2026-09-26T14:00:00Z');
        $cancel = fn (): string => $this->cancel($site);
        self::assertSame('needs_count', $cancel());
        $sc = $this->staffUser('stock_controller');
        $sheet = $this->counted($sc, $a, 8, '2026-09-26T18:10:00Z');
        $this->reviews->rejectLine($sc, $sheet, 1, 'counted the wrong shelf');
        self::assertSame('needs_count', $cancel());
        self::assertSame(7, $this->onHand($a));
        $this->counted($sc, $a, 8, '2026-09-26T18:30:00Z');
        self::assertSame('unshipped_pre_count', $cancel());
        self::assertSame(8, $this->onHand($a));
    }

    public function testALaterCountThatWasPutBackIsNotTheOneThatHasTheGoods(): void
    {
        [$site, $a] = $this->sent();
        $sc = $this->staffUser('stock_controller');
        $sheet = $this->counted($sc, $a, 8, '2026-09-26T18:10:00Z'); // more than ten minutes after the goods were said to be back
        $this->reviews->rejectLine($sc, $sheet, 1, 'counted the wrong shelf');
        self::assertSame(7, $this->onHand($a), 'as if nobody had counted');
        self::assertSame('returned', $this->back($site), 'the figure is that of before the count: it has not got the goods');
        self::assertSame([8, []], [$this->onHand($a), self::questions()]);
    }

    /** The figure 8 has the goods (counted 13:05, booked under 12:56); a later sheet with an older look (12:58) set 7 and was put back: 8 stands again. */
    private function anOlderLookPutBack(int $a): void
    {
        $this->countedUnder($a, 8, '2026-09-26T12:56:00Z', '2026-09-26T13:05:00Z');
        $sc = $this->staffUser('stock_controller');
        $sheet = $this->counted($sc, $a, 7, '2026-09-26T12:58:00Z');
        self::assertSame(7, $this->onHand($a));
        $this->now = new \DateTimeImmutable('2026-09-26T13:12:00Z');
        $this->reviews->rejectLine($sc, $sheet, 1, 'an old look');
        self::assertSame(8, $this->onHand($a));
        $this->now = new \DateTimeImmutable('2026-09-26T17:01:00Z');
    }

    public function testTheCountBeforeTheOnePutBackIsJudged(): void
    {
        [$site, $a] = $this->sent();
        $this->anOlderLookPutBack($a);
        self::assertSame('needs_count', $this->back($site), 'the count of 13:05 may have the goods (it has)');
        self::assertSame([8, [[$a, 'open', null, 'count_between']]], [$this->onHand($a), self::questions()]);
        $this->counted($this->staffUser('stock_controller'), $a, 8, '2026-09-26T18:30:00Z');
        self::assertSame(['returned_pre_count', 8], [$this->back($site), $this->onHand($a)]);
    }

    public function testTheCountBeforeTheOnePutBackIsJudgedForALabelCancelToo(): void
    {
        [$site, $a] = $this->sent();
        $this->anOlderLookPutBack($a);
        self::assertSame(['needs_count', 8], [$this->cancel($site), $this->onHand($a)]);
        $this->counted($this->staffUser('stock_controller'), $a, 8, '2026-09-26T18:30:00Z');
        self::assertSame(['unshipped_pre_count', 8], [$this->cancel($site), $this->onHand($a)]);
    }

    /** CW asked because of a count between the two times; that count is put back: no count is needed any more, so nobody is asked for one. */
    public function testALabelCancelThatNeedsNoCountAfterAllLeavesNoQuestion(): void
    {
        [$site, $a] = $this->sent();
        $sc = $this->staffUser('stock_controller');
        $sheet = $this->counted($sc, $a, 8, '2026-09-26T16:55:00Z');
        $open = fn (): array => self::$db->all("SELECT status, resolution FROM count_review WHERE source = 'orders_only_return'");
        self::assertSame(['needs_count', [['status' => 'open', 'resolution' => null]]], [$this->cancel($site), $open()]);
        $this->reviews->rejectLine($sc, $sheet, 1, 'counted the wrong shelf');
        self::assertSame(['unshipped', 8], [$this->cancel($site), $this->onHand($a)]);
        self::assertSame([['status' => 'resolved', 'resolution' => 'unshipped']], $open());
    }

    /** "The figure already has them" was said of a figure of 8; then the count that made it 8 is put back. */
    public function testAnAcceptedAnswerEndsWithTheCountItWasSaidOf(): void
    {
        [$site, $a] = $this->sent();
        $sc = $this->staffUser('stock_controller');
        $sheet = $this->counted($sc, $a, 8, '2026-09-26T17:05:00Z');
        self::assertSame('needs_count', $this->back($site), 'counted within ten minutes');
        $this->reviews->acceptEngine($sc, $this->reviews->open()['engine'][0]['id'], 'the 8 have it');
        $this->reviews->rejectLine($sc, $sheet, 1, 'counted the wrong shelf');
        self::assertSame(7, $this->onHand($a));
        self::assertSame('returned', $this->back($site), 'no count left that could have it');
        self::assertSame([8, [[$a, 'resolved', 'accepted', 'count_between']]], [$this->onHand($a), self::questions()]);
    }

    /** The same with a count of before that may have them: CW asks again, with a question of its own. */
    public function testAnAcceptedAnswerThatEndedIsAskedAgain(): void
    {
        [$site, $a] = $this->sent();
        $sc = $this->staffUser('stock_controller');
        $this->counted($sc, $a, 7, '2026-09-26T14:00:00Z');
        $sheet = $this->counted($sc, $a, 8, '2026-09-26T17:05:00Z');
        self::assertSame('needs_count', $this->back($site));
        $first = (int) $this->reviews->open()['engine'][0]['id'];
        $this->reviews->acceptEngine($sc, $first, 'the 8 have it');
        $this->reviews->rejectLine($sc, $sheet, 1, 'counted the wrong shelf');
        self::assertSame(['needs_count', 7], [$this->back($site), $this->onHand($a)]);
        self::assertSame([[$a, 'resolved', 'accepted', 'count_between'], [$a, 'open', null, 'count_between']], self::questions());
        $this->counted($sc, $a, 8, '2026-09-26T18:30:00Z');
        self::assertSame(['returned_pre_count', 8], [$this->back($site), $this->onHand($a)]);
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM count_review WHERE source = 'orders_only_back' AND status = 'open'"));
    }

    private function cancel(Caller $site, string $early = self::EARLY): string
    {
        return (string) $this->ok($this->res->unship($site, 'W700.1', ['W700.1.1'], self::AT, $this->key('unship'), $early))->body['units'][0]['result'];
    }

    public function testAnAcceptedQuestionIsAskedAgainWhenTheMergeIsUndone(): void
    {
        [$site, $a] = $this->sent('legacy');
        $b = $this->item('legacy', 20);
        $vpg = $this->site('vapeandgo', 'shadow');
        [$la] = [$this->listing($vpg, '1', $a), $this->listing($vpg, '2', $b)];
        $this->decideAt('2026-09-26T17:10:00Z', 'merge_skus', $la, ['sku_id' => $b, 'merge_from_sku_id' => $a]);
        self::assertSame('needs_count', $this->back($site));
        $sc = $this->staffUser('stock_controller');
        $this->reviews->acceptEngine($sc, $this->reviews->open()['engine'][0]['id'], 'the 27 have them already');
        self::assertSame([[$b, 'resolved', 'accepted', 'item_merged']], self::questions());
        $this->decideAt('2026-09-26T17:40:00Z', 'split', $la);

        self::assertSame('needs_count', $this->back($site), 'that answer was about the other item\'s figure');
        self::assertSame([[$b, 'resolved', 'accepted', 'item_merged'], [$a, 'open', null, 'item_merged']], self::questions());
        self::assertContains($a, array_column($this->reviews->open()['engine'], 'sku_id'), 'and staff see it on the list');
        self::assertSame([7, 'shipped'], [$this->onHand($a), $this->unitState($site, 'W700.1.1')]);
        $this->book('count', $a, 8, 'MAIN', '2026-09-26T17:59:00Z');
        self::assertSame('returned_pre_count', $this->back($site));
        self::assertSame([8, [[$b, 'resolved', 'accepted', 'item_merged'], [$a, 'resolved', 'counted', 'item_merged']]], [$this->onHand($a), self::questions()]);
    }

    /** Two people have the question of one item on their screens; the item is merged and asked about again. The old screen cannot answer for the new item. */
    public function testAnOldScreenCannotAcceptTheQuestionOfAnotherItem(): void
    {
        [$site, $a] = $this->sent('legacy');
        $b = $this->item('legacy', 20);
        $vpg = $this->site('vapeandgo', 'shadow');
        [$la] = [$this->listing($vpg, '1', $a), $this->listing($vpg, '2', $b)];
        $this->book('count', $a, 7, 'MAIN', '2026-09-26T14:00:00Z');
        self::assertSame('needs_count', $this->back($site));
        $old = (int) $this->reviews->open()['engine'][0]['id'];
        $this->decideAt('2026-09-26T17:30:00Z', 'merge_skus', $la, ['sku_id' => $b, 'merge_from_sku_id' => $a]);
        self::assertSame('needs_count', $this->back($site));
        try {
            $this->reviews->acceptEngine($this->staffUser('stock_controller'), $old, 'the 7 have it already');
            self::fail('accepted');
        } catch (\CW\CwException $e) {
            self::assertSame('not_open', $e->errorCode);
        }
        self::assertSame('needs_count', $this->back($site));
        self::assertSame(27, $this->onHand($b));
    }

    /** One sheet, a first line at $first and the item itself at $own: the item's count time is the first line's (CT3). */
    private function countedUnder(int $a, int $qty, string $first, string $own): void
    {
        $other = $this->item('strict', 5);
        $sc = $this->staffUser('stock_controller');
        $this->now = new \DateTimeImmutable($first);
        $sheet = $this->sheet($sc, [$other, $a]);
        $this->enter($sc, $sheet, $other, 5);
        $this->now = new \DateTimeImmutable($own);
        $this->enter($sc, $sheet, $a, $qty);
        $this->post($sc, $sheet);
        self::assertSame(\CW\Clock::db(new \DateTimeImmutable($first)), $this->countedAt($a));
    }

    public function testACountTakenWellAfterTheGoodsWereBackHasThemAlsoUnderAnEarlierTime(): void
    {
        [$site, $a] = $this->sent();
        $this->countedUnder($a, 8, '2026-09-26T17:05:00Z', '2026-09-26T17:12:00Z'); // back at 17:00
        $this->now = new \DateTimeImmutable('2026-09-26T18:00:00Z');
        self::assertSame('returned_pre_count', $this->back($site), 'nobody has to count again');
        self::assertSame([8, []], [$this->onHand($a), self::questions()]);
    }

    public function testACountThatAnotherOneReplacedDoesNotAnswer(): void
    {
        [$site, $a] = $this->sent();
        $this->book('count', $a, 7, 'MAIN', '2026-09-26T14:00:00Z');
        $this->now = new \DateTimeImmutable('2026-09-26T17:01:00Z');
        self::assertSame('needs_count', $this->back($site));
        $this->countedUnder($a, 8, '2026-09-26T16:58:00Z', '2026-09-26T17:05:00Z');
        $this->book('count', $a, 7, 'MAIN', '2026-09-26T16:59:00Z'); // another sheet's, from before the goods were back, made final last
        self::assertSame(7, $this->onHand($a), 'the figure stands on the older look now');
        self::assertSame('needs_count', $this->back($site));
        self::assertSame(7, $this->onHand($a));
        $this->counted($this->staffUser('stock_controller'), $a, 8, '2026-09-26T18:30:00Z');
        self::assertSame('returned_pre_count', $this->back($site));
        self::assertSame(8, $this->onHand($a));
    }

    /** A label cancelled at 17:00 (begun 16:59), the item counted at 17:05 with the unit on the shelf and booked under 16:58. */
    public function testALabelCancelIsNotAddedToACountThatHasTheUnit(): void
    {
        [$site, $a] = $this->sent();
        $this->countedUnder($a, 8, '2026-09-26T16:58:00Z', '2026-09-26T17:05:00Z');
        self::assertSame(['unshipped_pre_count', 8], [$this->cancel($site, '2026-09-26T16:59:00Z'), $this->onHand($a)], 'counted after the cancel: only the hold returns');
    }

    /** Order W701.1: one unit that left at 12:00 and is only told of later (CW was away, or the shop's run was late); 5 on the shelf before. */
    private function late(callable $meanwhile): array
    {
        $site = $this->site('hayativapes', 'shadow');
        self::$db->exec("UPDATE channel SET kind = 'orders_only' WHERE id = ?", [$site->channelId]);
        $a = $this->item('strict', 5);
        $this->ok($this->commit($site, 'W701.1', [self::line((string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$a]), 'W701.1.1')], 'unreserved'));
        $undo = $meanwhile($a);
        $this->ok($this->res->ship($site, 'W701.1', ['W701.1.1'], '2026-09-26T12:00:00Z', $this->key('ship'), 'wp:9'));
        return [$site, $a, $undo];
    }

    private function lateBack(Caller $site): string
    {
        return (string) $this->ok($this->res->returnUnits($site, 'W701.1', ['W701.1.1'], $this->key('back'), self::AT, self::EARLY, 'wp:9'))->body['units'][0]['result'];
    }

    private function lateCancel(Caller $site, string $at, string $early): string
    {
        return (string) $this->ok($this->res->unship($site, 'W701.1', ['W701.1.1'], $at, $this->key('unship'), $early))->body['units'][0]['result'];
    }

    /** The count of 4 had the parcel out already, so telling of it took nothing off; then that count is put back: 5, and one of them is not there. */
    public function testADispatchWhoseCountWasPutBackIsNotAddedOnTop(): void
    {
        $sc = $this->staffUser('stock_controller');
        foreach (['back', 'cancel'] as $way) {
            [$site, $a, $sheet] = $this->late(fn (int $a): int => $this->counted($sc, $a, 4, '2026-09-26T12:30:00Z'));
            self::assertSame(4, $this->onHand($a));
            $this->reviews->rejectLine($sc, $sheet, 1, 'counted the wrong shelf');
            self::assertSame(5, $this->onHand($a));
            $again = fn (): string => $way === 'back' ? $this->lateBack($site) : $this->lateCancel($site, self::AT, self::EARLY);
            $this->now = new \DateTimeImmutable('2026-09-26T17:01:00Z');
            self::assertSame(['needs_count', 5], [$again(), $this->onHand($a)], "{$way}: 6 would be one too many");
            $this->counted($sc, $a, 5, '2026-09-26T18:00:00Z');
            self::assertSame([$way === 'back' ? 'returned_pre_count' : 'unshipped_pre_count', 5], [$again(), $this->onHand($a)], $way);
            $this->tearDown();
            $this->setUp();
            $sc = $this->staffUser('stock_controller');
        }
    }

    /** Sent 12:00, its label cancelled 12:02, counted 12:04 with the unit on the shelf (booked under 11:58); all of it told to CW afterwards. */
    public function testALateDispatchAndItsCancelRoundACountUnderAnEarlierTime(): void
    {
        [$site, $a] = $this->late(function (int $a): void {
            $this->countedUnder($a, 5, '2026-09-26T11:58:00Z', '2026-09-26T12:04:00Z');
        });
        self::assertSame(4, $this->onHand($a), 'the dispatch is judged by the booked time, as ever');
        self::assertSame(['needs_count', 4], [$this->lateCancel($site, '2026-09-26T12:02:00Z', '2026-09-26T12:01:00Z'), $this->onHand($a)], '5 are there, so 4 may not stay unseen');
        $this->counted($this->staffUser('stock_controller'), $a, 5, '2026-09-26T13:00:00Z');
        self::assertSame(['unshipped_pre_count', 5], [$this->lateCancel($site, '2026-09-26T12:02:00Z', '2026-09-26T12:01:00Z'), $this->onHand($a)]);
    }

    /** The same with goods marked back: out 12:00, back 12:02, counted 12:14 with them (booked under 11:58: a sheet of many times may reach further back), the dispatch told last. */
    public function testALateDispatchIsAskedAboutAlsoWhenTheCountIsWellAfterTheGoods(): void
    {
        [$site, $a] = $this->late(function (int $a): void {
            $this->countedUnder($a, 5, '2026-09-26T11:58:00Z', '2026-09-26T12:04:00Z');
            self::assertSame(1, self::$db->exec("UPDATE count_sheet_line SET counted_at = '2026-09-26 12:14:00.000000' WHERE sku_id = ?", [$a]));
        });
        $back = fn (): string => (string) $this->ok($this->res->returnUnits($site, 'W701.1', ['W701.1.1'], $this->key('back'), '2026-09-26T12:02:00Z', '2026-09-26T12:00:00Z', 'wp:9'))->body['units'][0]['result'];
        self::assertSame(['needs_count', 4], [$back(), $this->onHand($a)], '5 are there');
        $this->counted($this->staffUser('stock_controller'), $a, 5, '2026-09-26T13:00:00Z');
        self::assertSame(['returned_pre_count', 5], [$back(), $this->onHand($a)]);
    }

    /** Two sheets say the same time for the item: the answer is about the one CW asked about, not about its time. */
    public function testAnAnswerAboutACountThatWasPutBackIsRefusedAlsoAtTheSameTime(): void
    {
        [$site, $a] = $this->sent();
        $sc = $this->staffUser('stock_controller');
        $this->counted($sc, $a, 7, '2026-09-26T14:05:00Z');
        $sheet = $this->counted($sc, $a, 8, '2026-09-26T14:05:00Z');
        $this->now = new \DateTimeImmutable('2026-09-26T17:01:00Z');
        self::assertSame(['needs_count', 8], [$this->back($site), $this->onHand($a)]);
        $open = (int) $this->reviews->open()['engine'][0]['id'];
        $this->reviews->rejectLine($sc, $sheet, 1, 'counted the wrong shelf');
        self::refusedWith('count_put_back', fn () => $this->reviews->acceptEngine($sc, $open, 'the 8 have it'));
        self::assertSame(7, $this->onHand($a));
    }

    /** A person has the question of a figure of 8 open; somebody else puts that count back. "It already has them" is refused: nobody said it of 7. */
    public function testAnAnswerAboutACountThatWasPutBackIsRefused(): void
    {
        [$site, $a] = $this->sent();
        $sc = $this->staffUser('stock_controller');
        $this->counted($sc, $a, 7, '2026-09-26T14:00:00Z');
        $sheet = $this->counted($sc, $a, 8, '2026-09-26T17:05:00Z');
        self::assertSame('needs_count', $this->back($site));
        $open = (int) $this->reviews->open()['engine'][0]['id'];
        $this->reviews->rejectLine($sc, $sheet, 1, 'counted the wrong shelf');
        self::refusedWith('count_put_back', fn () => $this->reviews->acceptEngine($sc, $open, 'the 8 have it'));
        self::assertSame(['needs_count', 7], [$this->back($site), $this->onHand($a)]);
        $this->counted($sc, $a, 8, '2026-09-26T18:30:00Z');
        self::assertSame(['returned_pre_count', 8], [$this->back($site), $this->onHand($a)]);
    }
}
