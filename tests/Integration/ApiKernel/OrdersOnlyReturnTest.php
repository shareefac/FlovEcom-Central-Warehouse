<?php

declare(strict_types=1);

namespace CW\Tests\Integration\ApiKernel;

use CW\Api\Response;
use CW\Caller;
use CW\Clock;
use CW\Tests\Support\ApiKernelTestCase;

/**
 * CW-1327 (docs/decisions.md RW1, RW4): goods of a sent order of a WooCommerce shop (an orders_only channel) are back, POST
 * /v1/reservations/{ref}/return through the real /v1 kernel: per unit on hand +1, or nothing added because the item's count has them
 * already, or nothing changed and a count asked for (needs_count) - decided under the item's balance lock, never a guess; an item merged
 * since is always counted first; and a website's return stays as it is, its stored request included. Literals only, so the file runs on
 * the base and fails there on its assertions (red first).
 *
 * The kernel's Reservations reads the REAL clock, so the stock tests' clock is moved to now and every reported time is relative to it.
 */
final class OrdersOnlyReturnTest extends ApiKernelTestCase
{
    private const SENT = 7200; // seconds ago: when the parcel left
    private const EARLIEST = 3600; // from when the goods may have been back
    private const AT = 1800; // the press of "back in stock"

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = Clock::now(); // Movements (the counts) and the API agree on "now"
    }

    private static function ago(int $seconds): string
    {
        return (new \DateTimeImmutable('@' . (time() - $seconds)))->format('Y-m-d\TH:i:s\Z');
    }

    private static function code(int $sku): string
    {
        return (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$sku]);
    }

    /** @param array<string, mixed> $body */
    private function post(string $key, string $ref, string $op, array $body, ?string $idem = null): Response
    {
        return $this->call('POST', "/v1/reservations/{$ref}/{$op}", $key, $body, $idem);
    }

    /** @return array<string, string> unit id => result */
    private static function results(Response $r): array
    {
        return array_column(self::data($r)['units'], 'result', 'unit_id');
    }

    /**
     * An order of 3 units of one item (10 on hand) of an orders_only shop, all sent SENT seconds ago.
     *
     * @return array{0: Caller, 1: string, 2: int} the shop, its key, the item
     */
    private function sent(string $shop = 'hayativapes', string $letter = 'W'): array
    {
        [$site, $key] = $this->apiSite($shop, 'shadow');
        self::$db->exec("UPDATE channel SET kind = 'orders_only' WHERE id = ?", [$site->channelId]);
        $a = $this->item('strict', 10);
        $units = ["{$letter}700.1.1", "{$letter}700.1.2", "{$letter}700.1.3"];
        self::data($this->post($key, "{$letter}700.1", 'commit', ['lines' => [self::line(self::code($a), ...$units)], 'origin' => 'unreserved']));
        self::assertSame(array_fill_keys($units, 'shipped'), self::results($this->post($key, "{$letter}700.1", 'ship',
            ['unit_ids' => $units, 'dispatched_at' => self::ago(self::SENT), 'note' => 'wpa:7'])));
        $this->assertBal(7, 0, 0, $a);
        return [$site, $key, $a];
    }

    /** What the shop's link sends. @return array<string, mixed> */
    private static function back(array $units = ['W700.1.1'], array $over = []): array
    {
        return array_filter($over + ['unit_ids' => $units, 'at' => self::ago(self::AT), 'earliest' => self::ago(self::EARLIEST), 'note' => 'wp:31'],
            static fn (mixed $v): bool => $v !== null);
    }

    private static function review(Caller $site, string $unit = 'W700.1.1'): ?array
    {
        $r = self::$db->one("SELECT sku_id, status, resolution, JSON_UNQUOTE(JSON_EXTRACT(detail, '$.reason')) AS reason FROM count_review WHERE source = 'orders_only_back' "
            . 'AND ref = ?', ["{$site->channelId}:W700.1:{$unit}"]);
        return $r === null ? null : [(int) $r['sku_id'], (string) $r['status'], $r['resolution'], $r['reason']];
    }

    // ---- the normal case --------------------------------------------------------------------------------------------------------------

    /** @return array<string, array{0: string, 1: string}> */
    public static function shops(): array
    {
        return ['Hayati Vapes' => ['hayativapes', 'W'], 'Elux Salt' => ['eluxsalt', 'E']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('shops')]
    public function testAUnitThatCameBackIsOnTheShelfAgainOnceWhateverTheKey(string $shop, string $letter): void
    {
        [$site, $key, $a] = $this->sent($shop, $letter);
        $revision = (int) $this->reservation($site, "{$letter}700.1")['revision'];
        $body = self::back(["{$letter}700.1.1"]);
        $idem = $this->key('back');
        $first = $this->post($key, "{$letter}700.1", 'return', $body, $idem);
        self::assertSame(["{$letter}700.1.1" => 'returned'], self::results($first));
        $this->assertBal(8, 0, 0, $a);
        self::assertSame('returned', $this->unitState($site, "{$letter}700.1.1"));
        self::assertSame('shipped', $this->unitState($site, "{$letter}700.1.2"));
        self::assertSame([['on_hand', 1, Clock::db(new \DateTimeImmutable($body['at'])), 'wp:31', null]], array_map(static fn (array $l): array => [(string) $l['bucket'],
            (int) $l['qty_delta'], (string) $l['effective_at'], $l['doc_ref'], $l['note']], self::$db->all(
            "SELECT bucket, qty_delta, effective_at, doc_ref, note FROM stock_ledger WHERE channel_id = ? AND movement_type = 'return'", [$site->channelId])));
        self::assertSame($revision + 1, (int) $this->reservation($site, "{$letter}700.1")['revision']);
        self::assertNotNull(self::$db->value("SELECT 1 FROM stock_change WHERE sku_id = ? AND reason = 'return' LIMIT 1", [$a]), 'the feed hears of it');
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM count_review'));

        $rows = $this->ledgerCount();
        self::assertSame(self::data($first), self::data($this->post($key, "{$letter}700.1", 'return', $body, $idem)), 'the same call again: the stored answer');
        self::assertSame(["{$letter}700.1.1" => 'already_returned'], self::results($this->post($key, "{$letter}700.1", 'return', $body)), 'under a new key: nothing twice');
        self::envelope($this->post($key, "{$letter}700.1", 'return', ['note' => 'wp:32'] + $body, $idem), 422, 'idempotency_key_reused');
        self::assertSame($rows, $this->ledgerCount());
        $this->assertBal(8, 0, 0, $a);

        // back is back: a later label cancel or order cancel moves nothing
        self::assertSame(["{$letter}700.1.1" => 'returned'], self::results($this->post($key, "{$letter}700.1", 'unship', ['unit_ids' => ["{$letter}700.1.1"], 'at' => self::ago(60)])));
        self::assertSame(["{$letter}700.1.1" => 'returned'], self::results($this->post($key, "{$letter}700.1", 'cancel', ['unit_ids' => ["{$letter}700.1.1"], 'restockable' => true])));
        $this->assertBal(8, 0, 0, $a);
    }

    public function testAUnitThatWasNotSentStaysAsItIs(): void
    {
        [$site, $key, $a] = $this->sent();
        self::data($this->post($key, 'W701.1', 'commit', ['lines' => [self::line(self::code($a), 'W701.1.1', 'W701.1.2')], 'origin' => 'unreserved']));
        self::data($this->post($key, 'W701.1', 'cancel', ['unit_ids' => ['W701.1.2'], 'restockable' => true]));
        $rows = $this->ledgerCount();
        self::assertSame(['W701.1.1' => 'not_shipped', 'W701.1.2' => 'not_shipped', 'W701.1.9' => 'unknown_unit'], self::results($this->post($key, 'W701.1', 'return',
            self::back(['W701.1.1', 'W701.1.2', 'W701.1.9']))));
        self::assertSame('allocated', $this->unitState($site, 'W701.1.1'));
        self::assertSame($rows, $this->ledgerCount());

        // the refusals are not stored: the same call works later
        $stored = (int) self::$db->value('SELECT COUNT(*) FROM idempotency');
        self::envelope($this->post($key, 'W999.1', 'return', self::back(['W999.1.1'])), 404, 'unknown_order');
        self::$db->exec("UPDATE reservation SET status = 'expired' WHERE order_ref = 'W701.1'");
        self::envelope($this->post($key, 'W701.1', 'return', self::back(['W701.1.1'])), 409, 'not_committed');
        self::$db->exec("UPDATE reservation SET status = 'committed' WHERE order_ref = 'W701.1'");
        foreach (['', 'two words', str_repeat('x', 65), 7] as $note) {
            self::envelope($this->post($key, 'W700.1', 'return', ['note' => $note] + self::back()), 400, 'bad_request');
        }
        $bond = (int) self::$db->value("SELECT id FROM warehouse WHERE code = 'BOND'");
        self::assertGreaterThan(0, $bond);
        self::$db->exec("UPDATE reservation_unit SET warehouse_id = ? WHERE unit_id = 'W700.1.1'", [$bond]);
        self::envelope($this->post($key, 'W700.1', 'return', self::back()), 409, 'bond_warehouse');
        self::$db->exec("UPDATE reservation_unit SET warehouse_id = ? WHERE unit_id = 'W700.1.1'", [self::warehouseId('MAIN')]);
        self::assertSame($stored, (int) self::$db->value('SELECT COUNT(*) FROM idempotency'));
        $this->assertBal(7, 1, 0, $a);
    }

    // ---- against the item's counts ----------------------------------------------------------------------------------------------------

    /** @return array<string, array{0: int, 1: string, 2: int, 3?: array<string, mixed>}> the count (seconds ago), the answer, on hand after a count of 7 */
    public static function counts(): array
    {
        $min = 60;
        return [
            'before the goods can have been back' => [self::EARLIEST + 5 * $min, 'returned', 8],
            'between the earliest time and the press' => [self::EARLIEST - 5 * $min, 'needs_count', 7],
            '9 minutes after the press' => [self::AT - 9 * $min, 'needs_count', 7],
            '11 minutes after the press' => [self::AT - 11 * $min, 'returned_pre_count', 7],
            'no earliest time: any count since it was sent' => [self::EARLIEST + 5 * $min, 'needs_count', 7, ['earliest' => null]],
            'an earliest time before it was sent, a count before it was sent' => [self::SENT + 5 * $min, 'returned', 5, ['earliest' => self::SENT + 10 * $min]],
            'an earliest time before it was sent, a count after' => [self::SENT - 5 * $min, 'needs_count', 7, ['earliest' => self::SENT + 10 * $min]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('counts')]
    public function testACountDecidesWhetherTheGoodsAreAdded(int $counted, string $result, int $onHand, array $over = []): void
    {
        [$site, $key, $a] = $this->sent();
        $this->book('count', $a, 7, 'MAIN', self::ago($counted)); // (taken before the parcel left: 7 less the 3 sent since)
        if (is_int($over['earliest'] ?? null)) {
            $over['earliest'] = self::ago($over['earliest']);
        }
        self::assertSame(['W700.1.1' => $result], self::results($this->post($key, 'W700.1', 'return', self::back(['W700.1.1'], $over))));
        $this->assertBal($onHand, 0, 0, $a);
        self::assertSame($result === 'needs_count' ? 'shipped' : 'returned', $this->unitState($site, 'W700.1.1'));
        self::assertSame($result === 'needs_count' ? [$a, 'open', null, 'count_between'] : null, self::review($site));
        self::assertSame($result === 'returned_pre_count' ? [0, 'pre_count'] : ($result === 'returned' ? [1, null] : null), self::returnRow());
    }

    /** @return array{0: int, 1: ?string}|null the one return row: its quantity and note */
    private static function returnRow(): ?array
    {
        $r = self::$db->all("SELECT qty_delta, note FROM stock_ledger WHERE movement_type = 'return'");
        self::assertLessThanOrEqual(1, count($r));
        return $r === [] ? null : [(int) $r[0]['qty_delta'], $r[0]['note']];
    }

    public function testAfterTheCountThatWasAskedForTheUnitIsBackAndNothingIsAdded(): void
    {
        [$site, $key, $a] = $this->sent();
        $this->book('count', $a, 7, 'MAIN', self::ago(self::EARLIEST - 600));
        $body = self::back();
        self::assertSame(['W700.1.1' => 'needs_count'], self::results($this->post($key, 'W700.1', 'return', $body)));
        self::assertSame(['W700.1.1' => 'needs_count'], self::results($this->post($key, 'W700.1', 'return', $body)), 'asked again: the same answer');
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM count_review WHERE source = 'orders_only_back'"), 'and one question');
        // a count taken BEFORE the press but made final only now may not have the goods: the question stays
        $this->book('count', $a, 7, 'MAIN', self::ago(self::AT + 60));
        self::assertSame(['W700.1.1' => 'needs_count'], self::results($this->post($key, 'W700.1', 'return', $body)));
        self::assertSame([$a, 'open', null, 'count_between'], self::review($site));

        $this->book('count', $a, 8, 'MAIN', self::ago(120));
        self::assertSame(['W700.1.1' => 'returned_pre_count'], self::results($this->post($key, 'W700.1', 'return', $body)));
        $this->assertBal(8, 0, 0, $a);
        self::assertSame('returned', $this->unitState($site, 'W700.1.1'));
        self::assertSame([$a, 'resolved', 'counted', 'count_between'], self::review($site));
        self::assertSame([0, 'pre_count'], self::returnRow(), 'the unit\'s history shows it came back');
        $this->book('count', $a, 8, 'MAIN', self::ago(110));
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM count_review WHERE source = 'count_after_movements'"), 'it is no stock moved after a count');
        self::assertSame(['W700.1.1' => 'already_returned'], self::results($this->post($key, 'W700.1', 'return', $body)));
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function badTimes(): array
    {
        return [
            'none' => [['at' => null]],
            'not a time' => [['at' => 'yesterday']],
            'not text' => [['at' => ['2026']]],
            'in the future' => [['at' => -900]],
            'before it was sent' => [['at' => self::SENT + 60, 'earliest' => null]],
            'older than 90 days' => [['at' => 91 * 86400, 'earliest' => null]],
            'the earliest after it' => [['earliest' => self::AT - 60]],
            'the earliest not a time' => [['earliest' => 'soon']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badTimes')]
    public function testATimeThatCannotBeRightIsACountNeverAGuess(array $over): void
    {
        [$site, $key, $a] = $this->sent();
        $body = self::back(['W700.1.1'], array_map(static fn (mixed $v): mixed => is_int($v) ? self::ago($v) : $v, $over));
        self::assertSame(['W700.1.1' => 'needs_count'], self::results($this->post($key, 'W700.1', 'return', $body)));
        $this->assertBal(7, 0, 0, $a);
        self::assertSame([$a, 'open', null, 'time_unclear'], self::review($site));
        $this->now = Clock::now()->modify('+2 minutes'); // the item is counted after CW asked
        $this->book('count', $a, 8, 'MAIN', $this->now->format('Y-m-d\TH:i:s.u\Z'));
        self::assertSame(['W700.1.1' => 'returned_pre_count'], self::results($this->post($key, 'W700.1', 'return', $body)));
        $this->assertBal(8, 0, 0, $a);
    }

    // ---- an item merged since (F10) ---------------------------------------------------------------------------------------------------

    /** $from is folded into $into: its stock goes along (as Mapping\DecisionService books it). */
    private function merge(int $from, int $into): void
    {
        $q = $this->bal($from)['on_hand'];
        $this->book('adjustment', $from, -$q);
        $this->book('adjustment', $into, $q);
        self::$db->exec('UPDATE sku SET merged_into_sku_id = ? WHERE id = ?', [$into, $from]);
    }

    public function testAnItemMergedSinceIsNeverAddedByItself(): void
    {
        [$site, $key, $a] = $this->sent();
        $b = $this->item('strict', 20);
        // the goods came back, the OLD item was counted with them on the shelf, then it was merged: the new item has them, its own count is older
        $this->book('count', $a, 8, 'MAIN', self::ago(self::AT - 900));
        $this->merge($a, $b);
        $body = self::back();
        self::assertSame(['W700.1.1' => 'needs_count'], self::results($this->post($key, 'W700.1', 'return', $body)));
        $this->assertBal(0, 0, 0, $a);
        $this->assertBal(28, 0, 0, $b);
        self::assertSame([$b, 'open', null, 'item_merged'], self::review($site), 'the count is asked for on the item that is sold now');
        $this->book('count', $b, 28, 'MAIN', self::ago(120));
        self::assertSame(['W700.1.1' => 'returned_pre_count'], self::results($this->post($key, 'W700.1', 'return', $body)));
        $this->assertBal(28, 0, 0, $b);
        $this->assertBal(0, 0, 0, $a);
        self::assertSame([$b, 0], array_values(array_map('intval', (array) self::$db->one("SELECT sku_id, qty_delta FROM stock_ledger WHERE movement_type = 'return'"))));
        self::assertSame([$b, 'resolved', 'counted', 'item_merged'], self::review($site));
    }

    public function testAQuestionStillOpenMovesToTheItemItWasMergedInto(): void
    {
        [$site, $key, $a] = $this->sent();
        [$b, $c] = [$this->item('strict', 20), $this->item('strict', 0)];
        $this->book('count', $a, 7, 'MAIN', self::ago(self::EARLIEST - 600));
        $body = self::back();
        self::assertSame(['W700.1.1' => 'needs_count'], self::results($this->post($key, 'W700.1', 'return', $body)));
        self::assertSame([$a, 'open', null, 'count_between'], self::review($site));
        $this->book('count', $a, 8, 'MAIN', self::ago(300)); // what was asked for, but the merge comes before the next try
        $this->merge($a, $b);
        $this->merge($b, $c);
        self::assertSame(['W700.1.1' => 'needs_count'], self::results($this->post($key, 'W700.1', 'return', $body)));
        self::assertSame([$c, 'open', null, 'item_merged'], self::review($site));
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM count_review WHERE source = 'orders_only_back'"), 'no question left on an item nobody can count');
        $this->assertBal(28, 0, 0, $c);
        $this->book('count', $c, 27, 'MAIN', self::ago(60));
        self::assertSame(['W700.1.1' => 'returned_pre_count'], self::results($this->post($key, 'W700.1', 'return', $body)));
        $this->assertBal(27, 0, 0, $c);
    }

    // ---- a website --------------------------------------------------------------------------------------------------------------------

    public function testAWebsitesReturnIsAsItWas(): void
    {
        [$site, $key] = $this->apiSite('vpg', 'live');
        $a = $this->item('strict', 10);
        $this->listing($site, 'V1', $a);
        $this->ok($this->commit($site, 'O1', [self::line('V1', 'u1', 'u2')], 'unreserved'));
        self::data($this->post($key, 'O1', 'ship', ['unit_ids' => ['u1', 'u2'], 'dispatched_at' => self::ago(self::SENT)]));
        $this->book('count', $a, 8, 'MAIN', self::ago(self::EARLIEST - 600));
        $before = Clock::db(Clock::now());
        $idem = $this->key('web');
        $r = $this->post($key, 'O1', 'return', ['unit_ids' => ['u1', 'u9'], 'at' => 'x', 'earliest' => self::ago(self::EARLIEST), 'note' => 'two words'], $idem);
        self::assertEquals(['order_ref' => 'O1', 'status' => 'committed', 'units' => [['unit_id' => 'u1', 'result' => 'returned'], ['unit_id' => 'u9', 'result' => 'unknown_unit']]],
            self::data($r));
        $this->assertBal(9, 0, 0, $a);
        $row = (array) self::$db->one("SELECT effective_at, doc_ref, note FROM stock_ledger WHERE movement_type = 'return'");
        self::assertGreaterThanOrEqual($before, $row['effective_at'], 'booked when it was asked, whatever the call says');
        self::assertSame([null, null], [$row['doc_ref'], $row['note']]);
        self::assertSame(hash('sha256', "reservation.return\n/v1/reservations/O1/return\n" . '{"order_ref":"O1","unit_ids":["u1","u9"]}'),
            self::$db->value('SELECT request_hash FROM idempotency WHERE idem_key = ?', [$idem]), 'the stored request of a website is the one live makes');
        self::assertSame(['u1' => 'returned', 'u9' => 'unknown_unit'], self::results($this->post($key, 'O1', 'return', ['unit_ids' => ['u1', 'u9']], $idem)));
    }
}
