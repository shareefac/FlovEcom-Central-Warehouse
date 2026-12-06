<?php

declare(strict_types=1);

namespace CW\Profit;

use CW\Audit;
use CW\Caller;
use CW\ChannelKind;
use CW\CwException;
use CW\Db;

/**
 * CW-1230 (docs/decisions.md MC8; DESIGN D4): a Royal Mail delivery party linked to a MONEY channel (an orders_only WooCommerce shop with its money
 * switch on) from a day, or that link taken back: the guarded write behind bin/link_delivery_party.php. Until now only migrations linked a party
 * (HY7: the party `hayativapes` stayed channel NULL, held by invariant OO6); this is the one place that may, for a money channel only.
 *
 *  - Refused: no such party or shop; a shop that is not a money channel (a website's party is a migration's; an orders_only shop switched off);
 *    a day before the shop's money day (its orders are not in CW before it: OO6 says so too); a party linked to another shop; while the Royal
 *    Mail writes are NOT held (D4: the go-live kit holds them, links, checks the drift, replans and proves the three shops unchanged before it lets
 *    them go: RoyalMailBills::HOLD_SETTING); without 0095 (a label its reference puts on an order has no parcel).
 *  - A dry run by default: says what it would change. With $apply: under the party's row lock (FOR UPDATE) every check again, then the row
 *    written, audited `delivery_party.link` / `delivery_party.unlink` {party, channel, from, before, held_by}, and read back (the result says what
 *    the row holds after the commit). The same link again: `same`, nothing written.
 *  - Nothing else moves here: the bills' allocations follow on the next replan (RoyalMailBills::replan, under the kit's hold).
 */
final class PartyLink
{
    public const MIGRATION = '0095_order_allocation_by_reference.sql';

    public function __construct(private readonly Db $db)
    {
    }

    /**
     * @return array{result: string, party: string, before: array{channel: ?string, from: ?string}, after: array{channel: ?string, from: ?string}, applied: bool}
     *         result: link | unlink | same
     */
    public function link(Caller $caller, string $partyCode, ?string $channelCode, ?string $from, bool $apply, string $by = ''): array
    {
        $plan = fn (Db $db, bool $lock): array => $this->plan($db, $partyCode, $channelCode, $from, $lock);
        if (!$apply) {
            return $plan($this->db, false) + ['applied' => false];
        }
        $r = $this->db->transaction(function (Db $db) use ($caller, $plan, $partyCode, $by): array {
            $p = $plan($db, true);
            if ($p['result'] === 'same') {
                return $p;
            }
            $ch = $p['after']['channel'] === null ? null : (int) $db->value('SELECT id FROM channel WHERE code = ?', [$p['after']['channel']]);
            $db->exec('UPDATE delivery_party SET channel_id = ?, channel_from = ? WHERE code = ?', [$ch, $p['after']['from'], $partyCode]);
            Audit::write($db, $caller, 'delivery_party.' . $p['result'], 'delivery_party', $partyCode, null, ['party' => $partyCode, 'channel' => $p['after']['channel'],
                'from' => $p['after']['from'], 'before' => $p['before'], 'held_by' => RoyalMailBills::heldBy($db), 'by' => mb_substr($by, 0, 64)]);
            return $p;
        });
        // read back after the commit: what the row holds now
        $now = $this->db->one('SELECT c.code, p.channel_from FROM delivery_party p LEFT JOIN channel c ON c.id = p.channel_id WHERE p.code = ?', [$partyCode]) ?? [];
        $after = ['channel' => ($now['code'] ?? null) === null ? null : (string) $now['code'], 'from' => ($now['channel_from'] ?? null) === null ? null : (string) $now['channel_from']];
        if ($after !== $r['after']) {
            throw new CwException('read_back', 'the party reads ' . json_encode($after) . ' after the write, not ' . json_encode($r['after']), 500);
        }
        return $r + ['applied' => $r['result'] !== 'same'];
    }

    /** @return array{result: string, party: string, before: array{channel: ?string, from: ?string}, after: array{channel: ?string, from: ?string}} */
    private function plan(Db $db, string $partyCode, ?string $channelCode, ?string $from, bool $lock): array
    {
        $bad = static fn (string $code, string $why): CwException => new CwException($code, $why, 422);
        $party = $db->one('SELECT p.id, p.code, p.channel_id, p.channel_from, c.code AS channel_code FROM delivery_party p LEFT JOIN channel c ON c.id = p.channel_id '
            . 'WHERE p.code = ?' . ($lock ? ' FOR UPDATE' : ''), [$partyCode]) ?? throw $bad('no_party', "there is no delivery party {$partyCode}");
        $before = ['channel' => $party['channel_code'] === null ? null : (string) $party['channel_code'],
            'from' => $party['channel_from'] === null ? null : (string) $party['channel_from']];
        if (RoyalMailBills::heldBy($db) === null) {
            throw $bad('not_held', 'the Royal Mail writes are not held (' . RoyalMailBills::HOLD_SETTING . '): a party is linked or unlinked only under the go-live kit\'s hold');
        }
        if ($db->value('SELECT 1 FROM schema_migrations WHERE version = ?', [self::MIGRATION]) === null) {
            throw $bad('schema', 'this schema has not got ' . self::MIGRATION . ': a label a reference puts on an order could not be stored');
        }
        if ($channelCode === null) {
            // the way back: the link taken off (a money channel's party only; a website's is a migration's)
            if ($before['channel'] === null) {
                return ['result' => 'same', 'party' => $partyCode, 'before' => $before, 'after' => $before];
            }
            if (!ChannelKind::isMoney($db, (int) $party['channel_id']) && ChannelKind::of($db, (int) $party['channel_id']) !== ChannelKind::ORDERS_ONLY) {
                throw $bad('not_money', "{$partyCode} is the party of the website {$before['channel']}: not this tool's");
            }
            return ['result' => 'unlink', 'party' => $partyCode, 'before' => $before, 'after' => ['channel' => null, 'from' => null]];
        }
        $ch = $db->one('SELECT * FROM channel WHERE code = ?', [$channelCode]) ?? throw $bad('no_shop', "there is no shop {$channelCode}");
        $money = ChannelKind::moneyFromRow($db, $ch);
        if ($money === null) {
            throw $bad('not_money', "{$channelCode} is not a money channel (an orders_only shop with its money switch on): its party is not linked here");
        }
        if ($from === null || preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])$/D', $from) !== 1) {
            throw $bad('bad_day', 'the first day is a day like 2026-11-01');
        }
        if ($from < $money) {
            throw $bad('before_money', "{$channelCode}'s orders are in CW from {$money}: its party is linked from that day at the earliest");
        }
        if ($before['channel'] !== null && $before['channel'] !== $channelCode) {
            throw $bad('linked_elsewhere', "{$partyCode} is linked to {$before['channel']}");
        }
        $after = ['channel' => $channelCode, 'from' => $from];
        return ['result' => $after === $before ? 'same' : 'link', 'party' => $partyCode, 'before' => $before, 'after' => $after];
    }
}
