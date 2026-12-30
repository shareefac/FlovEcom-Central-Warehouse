<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Caller;
use CW\Clock;
use CW\Profit\MoneyReturns;
use CW\Profit\OrderSnapshots;
use CW\Profit\ProfitDays;
use CW\Profit\Replacements;
use CW\Profit\ReturnsSweep;
use CW\Tests\Support\StockTestCase;
use CW\Tests\Support\TestDb;
use CW\Tests\Unit\MoneySnapshotBodyTest;

/**
 * CW-1327 (docs/decisions.md RW2, RW3): goods of a WooCommerce shop's sent order that came back cost nothing any more. CW marks them from its own
 * units, by COUNT per shop order line (the unit's number is not the money row's), the highest row first; never more than the line has besides
 * what is still allocated or shipped; whichever of the snapshot and the return comes first; decided by state, so a busy order is done by the
 * next run. And (a check, no code of its own) the free 0.00 replacement of such a shop. Made-up rows only.
 */
final class MoneyReturnsTest extends StockTestCase
{
    /** @var array<string, ?string> setting key => value_json to put back (null: the row was not there) */
    private array $restore = [];

    protected function tearDown(): void
    {
        foreach ($this->restore as $key => $json) {
            if ($json === null) {
                self::$db->exec('DELETE FROM app_setting WHERE setting_key = ?', [$key]);
            } else {
                self::$db->exec('UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = ?', [$json, $key]);
            }
        }
        $this->restore = [];
        parent::tearDown();
    }

    private function moneyFrom(string $code, string $day): void
    {
        $key = 'profit.money_from_' . $code;
        $old = self::$db->value('SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = ?', [$key]);
        $this->restore[$key] = $old === null ? null : (string) $old;
        self::$db->exec("INSERT INTO app_setting (setting_key, value_type, value_json, provisional, decision, description) VALUES (?, 'string', JSON_QUOTE(?), 0, 'T', 'test') "
            . 'ON DUPLICATE KEY UPDATE value_json = JSON_QUOTE(?)', [$key, $day, $day]);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function shops(): array
    {
        return ['Hayati Vapes' => ['hayativapes', 'W'], 'Elux Salt' => ['eluxsalt', 'E']];
    }

    /** @return array{0: Caller, 1: array<string, string>} a money channel; its two items' codes, each with its buying price (2.10, 1.50) */
    private function shop(string $code = 'hayativapes', bool $money = true): array
    {
        $site = $this->site($code, 'shadow');
        self::$db->exec("UPDATE channel SET kind = 'orders_only' WHERE id = ?", [$site->channelId]);
        if ($money) {
            $this->moneyFrom($code, '2026-11-01');
        }
        $codes = [];
        foreach (['CW-000101' => 21000, 'CW-000102' => 15000] as $as => $e4) {
            $sku = $this->item('strict', 50);
            self::$db->exec("INSERT INTO item_cost (sku_id, unit_cost_e4, start_source, started_at, updated_at) VALUES (?, ?, 'erp_bin', '2026-10-01', '2026-10-01')", [$sku, $e4]);
            self::$db->exec("INSERT INTO item_cost_event (sku_id, at, source_at, kind, source_key, new_cost_e4) VALUES (?, '2026-10-01', '2026-10-01', 'start', ?, ?)",
                [$sku, 'start:' . $sku, $e4]);
            $codes[$as] = (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$sku]);
        }
        self::$db->exec("INSERT INTO profit_job (job, mark_at) VALUES ('item_cost', '2030-01-01') AS n ON DUPLICATE KEY UPDATE mark_at = n.mark_at");
        return [$site, $codes];
    }

    /** Units of one line of an order, paid (reservation $ref) and, unless said not, sent. */
    private function send(Caller $site, string $ref, string $code, array $units, bool $sent = true): void
    {
        $this->ok($this->commit($site, $ref, [self::line($code, ...$units)], 'unreserved'));
        if ($sent) {
            $this->ok($this->ship($site, $ref, $units));
        }
    }

    private function back(Caller $site, string $ref, string ...$units): void
    {
        $r = $this->ok($this->res->returnUnits($site, $ref, $units, $this->key('back'), '2026-09-26T17:00:00Z', '2026-09-26T13:00:00Z', 'wp:9'));
        self::assertSame(array_fill(0, count($units), 'returned'), array_column($r->body['units'], 'result'), json_encode($r->body));
    }

    /** The money body of order $ref: 3 units of the first item (line 101, one refunded), 2 of the second (line 102). @param array<string, string> $codes */
    private static function body(array $codes, array $over = []): array
    {
        $body = MoneySnapshotBodyTest::hayatiBody($over);
        foreach ($body['lines'] as $i => $l) {
            $body['lines'][$i]['variant_id'] = $codes[$l['variant_id']] ?? $l['variant_id'];
        }
        return $body;
    }

    private static function store(Caller $site, array $body, string $ref = '5001'): array
    {
        return (new OrderSnapshots(self::$db))->store((int) $site->channelId, $ref, $body, 'api');
    }

    /** @return list<string> the order's money rows shown as back in stock */
    private static function marked(Caller $site, string $ref = '5001'): array
    {
        return array_map('strval', self::$db->column('SELECT line_id FROM sale_line WHERE channel_id = ? AND order_ref = ? AND restocked = 1 ORDER BY line_id', [$site->channelId, $ref]));
    }

    private static function cost(Caller $site, string $ref = '5001'): int
    {
        return (int) self::$db->value('SELECT cost FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$site->channelId, $ref]);
    }

    /** One run of the cost job's sweep. @return array{0: int, 1: int} the orders worked out again, the ones that failed */
    private static function sweep(): array
    {
        $r = (new ReturnsSweep(self::$db, static fn (): \DateTimeImmutable => Clock::now()->modify('+3 hours')))->run();
        return [$r['orders'], $r['failed']];
    }

    private static function assertRebuilds(Caller $site, string $day = '2026-11-09'): void
    {
        self::assertSame([], array_values(array_filter(ProfitDays::differences(self::$db, (int) $site->channelId, $day), static fn (string $l): bool => !str_contains($l, 'row of zeros'))));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('shops')]
    public function testAReturnAfterTheSnapshotTakesItsCostOffAtTheNextRun(string $shop, string $letter): void
    {
        [$site, $codes] = $this->shop($shop);
        $this->send($site, "{$letter}5001.1", $codes['CW-000101'], ["{$letter}5001.101.1", "{$letter}5001.101.2", "{$letter}5001.101.3"]);
        $this->send($site, "{$letter}5001.2", $codes['CW-000102'], ["{$letter}5001.102.1", "{$letter}5001.102.2"]);
        self::store($site, self::body($codes));
        self::assertSame([[], 3 * 210 + 2 * 150], [self::marked($site), self::cost($site)]);
        self::assertSame([0, 0], self::sweep(), 'nothing came back: nothing to do');

        $this->back($site, "{$letter}5001.1", "{$letter}5001.101.1");
        $sale = (int) self::$db->value('SELECT sale_ex FROM sale_order WHERE channel_id = ?', [$site->channelId]);
        self::assertSame([1, 0], self::sweep());
        self::assertSame(['101003'], self::marked($site), 'the last row of the line: the shop puts a refund there');
        self::assertSame(2 * 210 + 2 * 150, self::cost($site));
        self::assertSame($sale, (int) self::$db->value('SELECT sale_ex FROM sale_order WHERE channel_id = ?', [$site->channelId]), 'the customer\'s money is the refund\'s matter');
        self::assertSame(2 * 210 + 2 * 150, (int) self::$db->value("SELECT cost FROM profit_day WHERE channel_id = ? AND day = '2026-11-09'", [$site->channelId]));
        self::assertRebuilds($site);
        self::assertSame([0, 0], self::sweep(), 'once');

        // the rest of the line, and one unit of the other line that was never refunded
        $this->back($site, "{$letter}5001.1", "{$letter}5001.101.2", "{$letter}5001.101.3");
        $this->back($site, "{$letter}5001.2", "{$letter}5001.102.1");
        self::assertSame([1, 0], self::sweep());
        self::assertSame(['101001', '101002', '101003', '102002'], self::marked($site));
        self::assertSame(150, self::cost($site));
        self::assertRebuilds($site);
    }

    /** RW2: more was given back than the row was sold for (its share of a multibuy not taken back): the money kept is the same before and after. */
    public function testTheSaleDoesNotMoveWhenARowWasRefundedAboveWhatItWasSoldFor(): void
    {
        [$site, $codes] = $this->shop();
        $this->send($site, 'W5001.1', $codes['CW-000101'], ['W5001.101.1']);
        $row = ['line_id' => '101001', 'variant_id' => 'CW-000101', 'qty' => 1, 'price_inc' => 1000, 'discount_inc' => 100, 'cancelled' => false, 'refund_inc' => 1000, 'free' => false];
        self::store($site, self::body($codes, ['lines' => [$row, ['line_id' => '102001', 'variant_id' => 'CW-000102', 'refund_inc' => 0] + $row], 'grand_inc' => 1800,
            'delivery' => ['method_id' => null, 'method' => 'Royal Mail Tracked 48', 'charged_inc' => 0, 'refund_inc' => 0]]));
        $sale = static fn (): array => [array_map('intval', self::$db->column('SELECT sale_inc FROM sale_line WHERE channel_id = ? ORDER BY line_id', [$site->channelId])),
            (int) self::$db->value('SELECT sale_ex FROM sale_order WHERE channel_id = ?', [$site->channelId]),
            (int) self::$db->value("SELECT sale_ex FROM profit_day WHERE channel_id = ? AND day = '2026-11-09'", [$site->channelId])];
        $before = $sale();
        self::assertSame([-100, 900], $before[0], 'paid 18.00, 10.00 given back: 8.00 kept');
        $this->back($site, 'W5001.1', 'W5001.101.1');
        self::assertSame([1, 0], self::sweep());
        self::assertSame(['101001'], self::marked($site));
        self::assertSame($before, $sale());
        self::assertSame(150, self::cost($site));
        self::assertRebuilds($site);
    }

    public function testAReturnBeforeTheSnapshotIsReadWhenItComesAndOnlyOnItsOwnOrder(): void
    {
        [$site, $codes] = $this->shop();
        $this->send($site, 'W5001.1', $codes['CW-000101'], ['W5001.101.1', 'W5001.101.2', 'W5001.101.3']);
        $this->send($site, 'W500.1', $codes['CW-000101'], ['W500.101.1']); // (another order whose number starts the same)
        $this->back($site, 'W5001.1', 'W5001.101.2');
        self::assertSame([0, 0], self::sweep(), 'no money row yet: nothing to do, nothing failed');
        self::store($site, self::body($codes));
        self::assertSame(['101003'], self::marked($site));
        self::assertSame(2 * 210 + 2 * 150, self::cost($site));
        $other = self::body($codes, ['order_no' => '500']);
        $other['lines'] = array_map(static fn (array $l): array => ['line_id' => (string) ((int) $l['line_id'] + 100_000)] + $l, $other['lines']);
        self::store($site, $other, '500');
        self::assertSame([], self::marked($site, '500'));
        self::assertSame([0, 0], self::sweep());
        self::assertRebuilds($site);
        // a newer snapshot keeps it
        self::store($site, ['version' => 2, 'status' => 'refunded'] + self::body($codes));
        self::assertSame(['101003'], self::marked($site));
    }

    public function testTheNumberOfTheUnitIsNeverTheRow(): void
    {
        // unit 3 was cancelled before it was sent and paid again as unit 4: its number is above the line's 3 rows
        [$site, $codes] = $this->shop();
        $this->send($site, 'W5001.1', $codes['CW-000101'], ['W5001.101.1', 'W5001.101.2', 'W5001.101.3'], false);
        $this->ok($this->res->cancel($site, 'W5001.1', ['W5001.101.3'], true, $this->key('cancel')));
        $this->ok($this->ship($site, 'W5001.1', ['W5001.101.1', 'W5001.101.2']));
        $this->send($site, 'W5001.2', $codes['CW-000101'], ['W5001.101.4']);
        self::store($site, self::body($codes));
        $this->back($site, 'W5001.2', 'W5001.101.4');
        self::assertSame([1, 0], self::sweep());
        self::assertSame(['101003'], self::marked($site));
        self::assertSame(2 * 210 + 2 * 150, self::cost($site));
    }

    public function testALineThatWasPackedAgainKeepsTheCostOfWhatTheCustomerHas(): void
    {
        [$site, $codes] = $this->shop();
        $this->send($site, 'W5001.1', $codes['CW-000102'], ['W5001.102.1', 'W5001.102.2']);
        self::store($site, self::body($codes));
        $this->back($site, 'W5001.1', 'W5001.102.1');
        self::assertSame([1, 0], self::sweep());
        self::assertSame(['102002'], self::marked($site));
        // the returned one is packed again: first only allocated, then sent (F11)
        $this->send($site, 'W5001.2', $codes['CW-000102'], ['W5001.102.3'], false);
        self::assertSame([1, 0], self::sweep());
        self::assertSame([], self::marked($site));
        $this->ok($this->ship($site, 'W5001.2', ['W5001.102.3']));
        self::assertSame([0, 0], self::sweep());
        self::assertSame(3 * 210 + 2 * 150, self::cost($site), 'two of the item are with the customer');
        self::assertRebuilds($site);
        self::store($site, ['version' => 2] + self::body($codes));
        self::assertSame([], self::marked($site), 'a newer snapshot says the same');
        // and that one comes back too
        $this->back($site, 'W5001.2', 'W5001.102.3');
        self::assertSame([1, 0], self::sweep());
        self::assertSame(['102002'], self::marked($site));
    }

    public function testMoreBackThanTheLineHasIsNoLoopAndACancelledRowIsNeverMarked(): void
    {
        [$site, $codes] = $this->shop();
        $this->send($site, 'W5001.1', $codes['CW-000102'], ['W5001.102.1', 'W5001.102.2']);
        $body = self::body($codes);
        $body['lines'][4]['cancelled'] = true;
        self::store($site, $body);
        $this->back($site, 'W5001.1', 'W5001.102.1', 'W5001.102.2');
        self::assertSame([1, 0], self::sweep());
        self::assertSame(['102001'], self::marked($site));
        self::assertSame([0, 0], self::sweep());
        self::assertRebuilds($site);
    }

    /** An order's units are read by their ids, whatever the shop's letter is: what came back of OTHER orders is not read for it. */
    public function testASnapshotDoesNotReadWhatCameBackOfOtherOrders(): void
    {
        [$site, $codes] = $this->shop();
        $many = array_map(static fn (int $n): string => "W6001.101.{$n}", range(1, 45));
        $this->send($site, 'W6001.1', $codes['CW-000101'], $many);
        $this->back($site, 'W6001.1', ...$many);
        $this->send($site, 'q5001.1', $codes['CW-000101'], ['q5001.101.1', 'q5001.101.2', 'q5001.101.3']); // a shop of a letter nobody told CW about
        $this->back($site, 'q5001.1', 'q5001.101.2');
        $rows = array_map(static fn (string $id): array => ['line_id' => $id, 'cancelled' => false], ['101001', '101002', '101003']);
        $read = static fn (): int => (int) self::$db->one("SHOW SESSION STATUS LIKE 'Handler_read_next'")['Value'];
        $before = $read();
        self::assertSame(['101003'], array_map('strval', array_keys(MoneyReturns::lines(self::$db, (int) $site->channelId, '5001', $rows))));
        self::assertSame([], MoneyReturns::lines(self::$db, (int) $site->channelId, '500', $rows), 'order 500 is not order 5001');
        self::assertLessThan(45, $read() - $before, 'index rows read');
    }

    public function testTheSweepStopsAtItsLimitAndTheNextRunGoesOn(): void
    {
        [$site, $codes] = $this->shop();
        $rows = array_slice(self::body($codes)['lines'], 3);
        foreach (['5001' => 111, '5002' => 112, '5003' => 113] as $no => $line) {
            $this->send($site, "W{$no}.1", $codes['CW-000102'], ["W{$no}.{$line}.1", "W{$no}.{$line}.2"]);
            self::store($site, self::body($codes, ['order_no' => (string) $no, 'lines' => [['line_id' => "{$line}001"] + $rows[0], ['line_id' => "{$line}002"] + $rows[1]]]), (string) $no);
            $this->back($site, "W{$no}.1", "W{$no}.{$line}.1");
        }
        $run = static fn (): int => (new ReturnsSweep(self::$db, static fn (): \DateTimeImmutable => Clock::now()->modify('+3 hours')))->run(2)['orders'];
        self::assertSame([2, 1, 0], [$run(), $run(), $run()]);
        self::assertSame([['111002'], ['112002'], ['113002']], array_map(static fn (string $no): array => self::marked($site, $no), ['5001', '5002', '5003']));
    }

    public function testAUnitThatWaitsForACountKeepsItsCostUntilItIsBack(): void
    {
        [$site, $codes] = $this->shop();
        $this->send($site, 'W5001.1', $codes['CW-000102'], ['W5001.102.1', 'W5001.102.2']);
        self::store($site, self::body($codes));
        $sku = (int) self::$db->value('SELECT id FROM sku WHERE code = ?', [$codes['CW-000102']]);
        $this->book('count', $sku, 48, 'MAIN', '2026-09-26T14:00:00Z');
        $try = fn (): string => (string) $this->ok($this->res->returnUnits($site, 'W5001.1', ['W5001.102.1'], $this->key('back'), '2026-09-26T17:00:00Z', '2026-09-26T13:00:00Z'))
            ->body['units'][0]['result'];
        self::assertSame('needs_count', $try());
        self::assertSame([0, 0], self::sweep());
        self::assertSame([], self::marked($site));
        $this->book('count', $sku, 49, 'MAIN', '2026-09-26T17:59:00Z');
        self::assertSame('returned_pre_count', $try());
        self::assertSame([1, 0], self::sweep());
        self::assertSame(['102002'], self::marked($site));
    }

    public function testABusyOrderIsDoneByTheNextRunAndAShopWithItsMoneyOffIsLeftAlone(): void
    {
        [$site, $codes] = $this->shop();
        $this->send($site, 'W5001.1', $codes['CW-000102'], ['W5001.102.1', 'W5001.102.2']);
        self::store($site, self::body($codes));
        $this->back($site, 'W5001.1', 'W5001.102.1');
        $other = TestDb::connect();
        self::assertSame(1, (int) $other->value('SELECT GET_LOCK(?, 0)', [OrderSnapshots::lockName((int) $site->channelId, '5001')]));
        try {
            self::assertSame([0, 1], self::sweep(), 'busy: counted and named');
        } finally {
            $other->value('SELECT RELEASE_ALL_LOCKS()');
        }
        self::assertSame([], self::marked($site));
        self::$db->exec("UPDATE app_setting SET value_json = JSON_QUOTE('') WHERE setting_key = 'profit.money_from_hayativapes'");
        self::assertSame([0, 0], self::sweep(), 'its money switched off: nothing of it is worked out');
        self::$db->exec("UPDATE app_setting SET value_json = JSON_QUOTE('2026-11-01') WHERE setting_key = 'profit.money_from_hayativapes'");
        self::assertSame([1, 0], self::sweep());
        self::assertSame(['102002'], self::marked($site));
    }

    /** The 0.00 order a shop sends for a lost or damaged parcel (parent_ref + replacement, no payment method): no code of its own (MC3, RPL2). */
    public function testTheFreeReplacementCostsTheFirstOrderAndCanComeBackItself(): void
    {
        [$site, $codes] = $this->shop();
        $ch = (int) $site->channelId;
        self::store($site, self::body($codes));
        $free = ['line_id' => '201001', 'variant_id' => $codes['CW-000101'], 'qty' => 1, 'price_inc' => 0, 'discount_inc' => 0, 'cancelled' => false, 'refund_inc' => 0, 'free' => true];
        $body = self::body($codes, ['order_no' => '5002', 'gateway' => '', 'parent_ref' => '5001', 'replacement' => ['kind' => 'free', 'reason' => 'lost', 'of' => '5001'],
            'placed_at' => '2026-11-12T09:00:00Z', 'paid_at' => '2026-11-12T09:01:00Z', 'lines' => [$free], 'grand_inc' => 0,
            'delivery' => ['method_id' => null, 'method' => 'Royal Mail Tracked 48', 'charged_inc' => 0, 'refund_inc' => 0]]);
        unset($body['payment_fee_pence']);
        self::assertSame(['result' => 'stored', 'version' => 1, 'replacement_kept' => true], self::store($site, $body, '5002'));
        $o = (array) self::$db->one("SELECT day, units, sale_ex, cost, pay_fee, pay_fee_unknown, repl_reason FROM sale_order WHERE channel_id = ? AND order_ref = '5002'", [$ch]);
        self::assertSame(['2026-11-12', '1', '0', '210', '0', '0', 'lost'], array_map('strval', array_values($o)), 'no sale, its cost, and no payment fee that is "not known"');
        $first = static fn (): array => array_map('intval', array_values((array) self::$db->one("SELECT resends, resend_cost FROM sale_order WHERE channel_id = ? AND order_ref = '5001'", [$ch])));
        self::assertSame([1, 210], $first(), 'on the first order');
        $page = ProfitDays::snapshot(self::$db, static fn (): array => Replacements::read(self::$db, '2026-11-01', '2026-11-30', $ch));
        self::assertSame([['5002', '5001', 210, 'lost', 'free']], array_map(static fn (array $r): array => [(string) $r['ref'], (string) $r['orig_ref'], $r['cost'], $r['reason'], $r['kind']],
            $page['rows']));
        self::assertRebuilds($site, '2026-11-12');
        // the replacement comes back itself
        $this->send($site, 'W5002.1', $codes['CW-000101'], ['W5002.201.1']);
        $this->back($site, 'W5002.1', 'W5002.201.1');
        self::assertSame([1, 0], self::sweep());
        self::assertSame([['201001'], 0, 0], [self::marked($site, '5002'), self::cost($site, '5002'), $first()[1]]);
        self::assertRebuilds($site, '2026-11-12');
        // without a paid time it has no day and no cost: the shop must set it paid
        self::store($site, ['order_no' => '5003', 'paid_at' => null, 'lines' => [['line_id' => '301001'] + $free]] + $body, '5003');
        self::assertSame([null, '0'], array_values((array) self::$db->one("SELECT day, CAST(cost AS CHAR) FROM sale_order WHERE channel_id = ? AND order_ref = '5003'", [$ch])));
    }
}
