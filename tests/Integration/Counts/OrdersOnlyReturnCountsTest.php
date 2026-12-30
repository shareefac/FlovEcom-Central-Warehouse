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
    private function sent(string $policy = 'strict'): array
    {
        $site = $this->site('hayativapes', 'shadow');
        self::$db->exec("UPDATE channel SET kind = 'orders_only' WHERE id = ?", [$site->channelId]);
        $a = $this->item($policy, 10);
        $units = ['W700.1.1', 'W700.1.2', 'W700.1.3'];
        $this->ok($this->commit($site, 'W700.1', [self::line((string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$a]), ...$units)], 'unreserved'));
        $this->ok($this->ship($site, 'W700.1', $units));
        self::assertSame(7, $this->onHand($a));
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

    public function testALaterCountThatWasPutBackIsNotTheOneThatHasTheGoods(): void
    {
        [$site, $a] = $this->sent();
        $sc = $this->staffUser('stock_controller');
        $sheet = $this->counted($sc, $a, 8, '2026-09-26T18:10:00Z'); // more than ten minutes after the goods were said to be back
        $this->reviews->rejectLine($sc, $sheet, 1, 'counted the wrong shelf');
        self::assertSame('needs_count', $this->back($site), 'nobody asked yet, and the only count is taken back');
        self::assertSame(7, $this->onHand($a));
        $this->counted($sc, $a, 8, '2026-09-26T18:30:00Z');
        self::assertSame('returned_pre_count', $this->back($site));
        self::assertSame(8, $this->onHand($a));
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
        self::assertSame([[$a, 'open', null, 'item_merged']], self::questions());
        self::assertContains($a, array_column($this->reviews->open()['engine'], 'sku_id'), 'and staff see it on the list');
        self::assertNull(self::$db->value("SELECT note FROM count_review WHERE source = 'orders_only_back'"), 'without the words of the old answer (the audit has them)');
        self::assertSame([7, 'shipped'], [$this->onHand($a), $this->unitState($site, 'W700.1.1')]);
        $this->book('count', $a, 8, 'MAIN', '2026-09-26T17:59:00Z');
        self::assertSame('returned_pre_count', $this->back($site));
        self::assertSame([8, [[$a, 'resolved', 'counted', 'item_merged']]], [$this->onHand($a), self::questions()]);
    }
}
