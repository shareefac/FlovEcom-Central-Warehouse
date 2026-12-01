<?php

declare(strict_types=1);

namespace CW\Tests\Integration\OrdersOnly;

use CW\Api\Response;
use CW\Caller;
use CW\Clock;
use CW\CwException;
use CW\Tests\Support\ApiKernelTestCase;

/**
 * CW-1145 A2 (the lead, 1 Dec 2026; docs/decisions.md HY5): the staff exception of an orders_only shop closes BY ITSELF when its units no
 * longer need it (every unit of its order cancelled; the code links on a later commit) and BY HAND with a typed reason (10 characters or
 * more) by a holder of mapping_lead or manager only, audited; a closed exception never reopens by itself: a new problem opens a new row.
 * Through the real /v1 kernel for the shop's calls; the hand close through the service the page calls (CW\Queues\OrdersOnlyExceptions,
 * named only as a string, so the file runs on the base and fails there on its assertions).
 */
final class OrdersOnlyExceptionsTest extends ApiKernelTestCase
{
    private const SERVICE = 'CW\\Queues\\OrdersOnlyExceptions';

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = Clock::now();
    }

    /** @return array{0: Caller, 1: string} */
    private function hayati(): array
    {
        [$site, $key] = $this->apiSite('hayativapes', 'shadow');
        self::$db->exec("UPDATE channel SET kind = 'orders_only', name = 'Hayati Vapes' WHERE id = ?", [$site->channelId]);
        return [$site, $key];
    }

    private static function code(int $sku): string
    {
        return (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$sku]);
    }

    /** @param list<array<string, mixed>> $lines */
    private function commitHy(string $key, string $ref, array $lines): Response
    {
        return $this->call('POST', "/v1/reservations/{$ref}/commit", $key, ['lines' => $lines, 'origin' => 'unreserved']);
    }

    /** @return list<array{0: string, 1: string, 2: string, 3: ?string}> ref, code, status, how */
    private static function exceptions(): array
    {
        return array_map(static fn (array $r): array => [(string) $r['order_ref'], (string) $r['item_code'], (string) $r['status'], $r['closed_how'] === null ? null : (string) $r['closed_how']],
            self::$db->all('SELECT order_ref, item_code, CAST(status AS CHAR) AS status, CAST(closed_how AS CHAR) AS closed_how FROM orders_only_exception ORDER BY id'));
    }

    /** A person holding $roles. */
    private static function person(string ...$roles): Caller
    {
        $n = bin2hex(random_bytes(3));
        $id = (int) self::$db->insert('INSERT INTO staff_user (username, display_name, email, password_hash, is_active) VALUES (?, ?, ?, \'x\', 1)',
            ["p{$n}", "Person {$n}", "p{$n}@test.example"]);
        foreach ($roles as $r) {
            self::$db->exec('INSERT INTO staff_role (staff_user_id, role) VALUES (?, ?)', [$id, $r]);
        }
        return Caller::staff($id);
    }

    /** The error code of the hand close, or 'closed' when it closed. */
    private static function closeBy(Caller $who, int $id, string $reason): string
    {
        $class = self::SERVICE;
        if (!class_exists($class)) {
            return 'no service';
        }
        try {
            (new $class(self::$db))->close($who, $id, $reason);
        } catch (CwException $e) {
            return $e->errorCode;
        }
        return 'closed';
    }

    public function testItClosesByItselfWhenEveryUnitOfItsOrderIsCancelled(): void
    {
        [, $key] = $this->hayati();
        $a = $this->item('strict', 10);
        // order 600: ref 1 holds A and names an unknown code; ref 2 holds A
        self::data($this->commitHy($key, 'W600.1', [self::line(self::code($a), 'W600.1.1'), self::line('CW-999999', 'W600.2.1')]));
        self::data($this->commitHy($key, 'W600.2', [self::line(self::code($a), 'W600.1.2')]));
        self::assertSame([['W600.1', 'CW-999999', 'open', null]], self::exceptions());
        // ref 1's unit cancelled: ref 2 still holds a unit of the order, so it stays open
        self::data($this->call('POST', '/v1/reservations/W600.1/cancel', $key, ['unit_ids' => ['W600.1.1'], 'restockable' => true]));
        self::assertSame([['W600.1', 'CW-999999', 'open', null]], self::exceptions());
        // the last unit of the order cancelled: it closes by itself
        self::data($this->call('POST', '/v1/reservations/W600.2/cancel', $key, ['unit_ids' => ['W600.1.2'], 'restockable' => true]));
        self::assertSame([['W600.1', 'CW-999999', 'closed', 'cancelled']], self::exceptions());
        self::assertSame('order cancelled (W600.2)', self::$db->value('SELECT closed_note FROM orders_only_exception'));
        $this->assertBal(10, 0, 0, $a);
        // another order's exception is not touched by it
        self::data($this->commitHy($key, 'W601.1', [self::line(self::code($a), 'W601.1.1'), self::line('CW-999998', 'W601.2.1')]));
        self::data($this->commitHy($key, 'W6010.1', [self::line(self::code($a), 'W6010.1.1')]));
        self::data($this->call('POST', '/v1/reservations/W6010.1/cancel', $key, ['unit_ids' => ['W6010.1.1'], 'restockable' => true]));
        self::assertSame(['W601.1', 'CW-999998', 'open', null], self::exceptions()[1], 'W6010 is another order than W601');
    }

    /** A3 (the lead): ONE open row per channel + code + ORDER: the connector's retry under a new ref (or the same ref, a new key) refreshes it. */
    public function testARetryUnderANewRefRefreshesTheOneOpenRowOfItsOrder(): void
    {
        [, $key] = $this->hayati();
        $open = static fn (string $code): array => self::$db->all("SELECT order_ref, units FROM orders_only_exception WHERE item_code = ? AND status = 'open' ORDER BY id", [$code]);
        self::data($this->commitHy($key, 'W630.1', [self::line('CW-999999', 'W630.1.1')]));
        self::assertSame([['order_ref' => 'W630.1', 'units' => 1]], array_map(static fn (array $r): array => ['order_ref' => (string) $r['order_ref'], 'units' => (int) $r['units']], $open('CW-999999')));
        $first = self::$db->one('SELECT id, first_seen_at, last_seen_at FROM orders_only_exception');
        // the retry under a new ref of the same order (2 units now): the same row, refreshed
        self::data($this->commitHy($key, 'W630.2', [self::line('CW-999999', 'W630.1.2', 'W630.1.3')]));
        self::assertSame([['order_ref' => 'W630.2', 'units' => 2]], array_map(static fn (array $r): array => ['order_ref' => (string) $r['order_ref'], 'units' => (int) $r['units']], $open('CW-999999')),
            'still ONE open row of the order and code, refreshed');
        // and again under the same ref with a new key (CW recorded nothing of it)
        self::data($this->commitHy($key, 'W630.2', [self::line('CW-999999', 'W630.1.2', 'W630.1.3')]));
        $row = self::$db->one('SELECT id, order_key, seen, first_seen_at, last_seen_at FROM orders_only_exception');
        self::assertSame([(int) $first['id'], 'W630', 3, (string) $first['first_seen_at']], [(int) $row['id'], (string) $row['order_key'], (int) $row['seen'], (string) $row['first_seen_at']]);
        self::assertGreaterThanOrEqual((string) $first['last_seen_at'], (string) $row['last_seen_at']);
        // another order with the same code: its own row
        self::data($this->commitHy($key, 'W6300.1', [self::line('CW-999999', 'W6300.1.1')]));
        self::assertCount(2, $open('CW-999999'));
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM orders_only_exception WHERE order_key = 'W630'"));
    }

    public function testItClosesByItselfWhenTheCodeLinksAndNeverReopens(): void
    {
        [, $key] = $this->hayati();
        $vb = $this->site('vapebig');
        $own = $this->item('strict', 5);
        self::$db->exec("INSERT INTO item_owner (sku_id, channel_id, from_at, add_reason, added_actor, added_at) VALUES (?, ?, '2026-11-01 00:00:00', 'own', 'test', "
            . "'2026-11-01 00:00:00')", [$own, $vb->channelId]);
        self::data($this->commitHy($key, 'W610.1', [self::line(self::code($own), 'W610.1.1')]));
        self::assertSame([['W610.1', self::code($own), 'open', null]], self::exceptions());
        self::$db->exec("UPDATE item_owner SET to_at = '2026-11-02 00:00:00', remove_reason = 'not own', removed_actor = 'test' WHERE sku_id = ?", [$own]);
        self::data($this->commitHy($key, 'W610.2', [self::line(self::code($own), 'W610.1.2')]));
        self::assertSame([['W610.1', self::code($own), 'closed', 'linked']], self::exceptions());
        // a closed exception never reopens: the same problem again on a ref whose commit recorded nothing (a new key) opens a NEW row
        self::data($this->commitHy($key, 'W611.1', [self::line('CW-999997', 'W611.1.1')]));
        $e1 = (int) self::$db->value("SELECT id FROM orders_only_exception WHERE order_ref = 'W611.1'");
        self::assertSame('closed', self::closeBy(self::person('mapping_lead'), $e1, 'the shop will send this order again'));
        self::data($this->commitHy($key, 'W611.1', [self::line('CW-999997', 'W611.1.1')]));
        self::assertSame([['W611.1', 'CW-999997', 'closed', 'person'], ['W611.1', 'CW-999997', 'open', null]], array_slice(self::exceptions(), 1));
    }

    public function testAMatchingLeadOrAManagerClosesOneWithAReasonAuditedAndNobodyElse(): void
    {
        [, $key] = $this->hayati();
        self::data($this->commitHy($key, 'W620.1', [self::line('CW-999999', 'W620.1.1'), self::line('CW-999998', 'W620.2.1')]));
        $ids = array_map('intval', self::$db->column('SELECT id FROM orders_only_exception ORDER BY item_code DESC'));
        self::assertCount(2, $ids, 'an exception per code CW could not link');
        [$first, $second] = $ids; // CW-999999, CW-999998
        foreach (['mapper', 'warehouse', 'admin', 'purchasing_manager'] as $role) {
            self::assertSame('not_allowed', self::closeBy(self::person($role), $first, 'checked in Click and Drop, a wrong number'), $role);
        }
        self::assertSame('not_allowed', self::closeBy(Caller::system('test'), $first, 'checked in Click and Drop, a wrong number'));
        $lead = self::person('mapping_lead');
        self::assertSame('bad_reason', self::closeBy($lead, $first, 'too short'), 'at least 10 characters');
        self::assertSame(['open', 'open'], array_column(self::exceptions(), 2), 'nothing closed by a refusal');
        self::assertSame('closed', self::closeBy($lead, $first, 'the shop fixed the item number on the order'));
        self::assertSame('not_open', self::closeBy($lead, $first, 'the shop fixed the item number on the order'));
        self::assertSame('closed', self::closeBy(self::person('manager'), $second, 'not ours: a sample the shop gave away'));
        self::assertSame([['W620.1', 'CW-999998', 'closed', 'person'], ['W620.1', 'CW-999999', 'closed', 'person']], self::sorted(self::exceptions()));
        $row = self::$db->one('SELECT closed_by, closed_note FROM orders_only_exception WHERE id = ?', [$first]);
        self::assertSame([$lead->staffUserId, 'the shop fixed the item number on the order'], [(int) $row['closed_by'], (string) $row['closed_note']]);
        $audit = self::$db->all("SELECT staff_user_id, entity_id, CAST(detail AS CHAR) AS detail FROM audit_log WHERE action = 'orders_only_exception.close' ORDER BY id");
        self::assertCount(2, $audit);
        self::assertSame([$lead->staffUserId, (string) $first], [(int) $audit[0]['staff_user_id'], (string) $audit[0]['entity_id']]);
        $d = json_decode((string) $audit[0]['detail'], true);
        self::assertSame(['W620.1', 'CW-999999', 'unknown_item', 'the shop fixed the item number on the order'], [$d['order_ref'], $d['item_code'], $d['why_open'], $d['reason']]);
        // a hand-closed exception never reopens: the health alert is quiet
        self::assertSame([], array_values(array_filter((new \CW\Ops\ChannelHealth(self::$db))->problems(null, 180, []),
            static fn (array $p): bool => $p['problem'] === 'hayati_item')));
    }

    /** @param list<array{0: string, 1: string, 2: string, 3: ?string}> $rows @return list<array{0: string, 1: string, 2: string, 3: ?string}> */
    private static function sorted(array $rows): array
    {
        usort($rows, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        return $rows;
    }
}
