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
 *  - Nothing else moves here: the bills' allocations follow on the kit's cutover replan (cutoverReplan(), under its hold).
 *
 * Round 2 (Codex 1; docs/decisions.md MC8): A-H2 every write here and the cutover replan run only for the hold's OWN run ($run must be exactly what
 * delivery.rm_writes_held names, checked under the party's row lock; the replan checks it again under the bills' lock at every step), so the kit's
 * order is hold -> link -> cutover replan -> drift + the three shops' penny compare -> release, with no other writer in between. A-M9 only the
 * designated pairs (PAIRS, by code: the party of a shop's code to that shop). A-M5 an unlink unpins the shop's labels (RoyalMailBills::
 * unpinShop) in the same transaction. The shop's money switch is read under a shared lock (a change of it waits; Settings refuses a switch day
 * after its party's link day: MC1).
 */
final class PartyLink
{
    public const MIGRATION = '0095_order_allocation_by_reference.sql';
    /** A-M9: the only party -> shop links this tool makes or takes back (party code => shop code). */
    public const PAIRS = ['hayativapes' => 'hayativapes', 'eluxsalt' => 'eluxsalt'];

    /** @param int $lockWaitSec how long a write waits for the delivery bills' lock (the tests: shorter) */
    public function __construct(private readonly Db $db, private readonly int $lockWaitSec = DeliveryBills::LOCK_WAIT_SEC)
    {
    }

    /**
     * @return array{result: string, party: string, before: array{channel: ?string, from: ?string}, after: array{channel: ?string, from: ?string}, applied: bool}
     *         result: link | unlink | same
     */
    public function link(Caller $caller, string $partyCode, ?string $channelCode, ?string $from, bool $apply, string $by = '', ?string $run = null): array
    {
        if ($caller->staffUserId !== null) {
            throw new CwException('forbidden', 'a delivery party is linked by the go-live kit (a server tool) only', 403);
        }
        $plan = fn (Db $db, bool $lock): array => $this->plan($db, $partyCode, $channelCode, $from, $lock, $apply ? ($run ?? '') : null);
        if (!$apply) {
            return $plan($this->db, false) + ['applied' => false];
        }
        // round 3 (A3-H1): under the delivery bills' lock, the one the hold is set and cleared under (RoyalMailBills::setHold): the hold's check and
        // the whole write (the party, the pins, the days due) are one step no other run's hold can come between
        $r = (new DeliveryBills($this->db, null, null, $this->lockWaitSec))->inLock(fn (): array => $this->db->transaction(function (Db $db) use ($caller, $plan, $partyCode, $by): array {
            $p = $plan($db, true);
            if ($p['result'] === 'same') {
                return $p;
            }
            $ch = $p['after']['channel'] === null ? null : (int) $db->value('SELECT id FROM channel WHERE code = ?', [$p['after']['channel']]);
            $rm = new RoyalMailBills($db);
            if ($p['result'] === 'unlink') {
                $was = (int) $db->value('SELECT id FROM channel WHERE code = ?', [(string) $p['before']['channel']]);
                // A-M5: its pinned labels unpinned with the link (their keys due): the cutover replan plans them by the party's rules again
                $p['unpinned'] = $rm->unpinShop($was);
                // A3-M3: and every day of the shop's live allocations due, whatever its age (a reference's allocation has no pin; an old one is outside
                // the replan's window): the cutover replan plans every due day
                $p['due_days'] = $rm->dueFromAllocations($was, null);
            } else {
                // A3-M3: the party's live allocations' days due, whatever their age, so the cutover replan moves every one of them; A4-L1: and the shop's
                // own held labels' (on its parcels, held other_shop while no party had the shop; or of its reference form), whatever their age
                $p['due_days'] = $rm->dueFromAllocations(null, (int) $db->value('SELECT id FROM delivery_party WHERE code = ?', [$partyCode]))
                    + $rm->dueHeldOfShop((int) $ch, self::refRegex(LabelDestinations::REF_FORMS[self::PAIRS[$partyCode]] ?? null));
            }
            $db->exec('UPDATE delivery_party SET channel_id = ?, channel_from = ? WHERE code = ?', [$ch, $p['after']['from'], $partyCode]);
            // the delivery estimate's must-match revision moved on in this write (DE18: delivery_party is one of its inputs), link and unlink alike
            DeliveryEstimateRevision::bump($db, 'delivery_party.' . $p['result']);
            Audit::write($db, $caller, 'delivery_party.' . $p['result'], 'delivery_party', $partyCode, null, ['party' => $partyCode, 'channel' => $p['after']['channel'],
                'from' => $p['after']['from'], 'before' => $p['before'], 'held_by' => RoyalMailBills::heldBy($db), 'by' => mb_substr($by, 0, 64)]);
            return $p;
        }));
        // read back after the commit: what the row holds now
        $now = $this->db->one('SELECT c.code, p.channel_from FROM delivery_party p LEFT JOIN channel c ON c.id = p.channel_id WHERE p.code = ?', [$partyCode]) ?? [];
        $after = ['channel' => ($now['code'] ?? null) === null ? null : (string) $now['code'], 'from' => ($now['channel_from'] ?? null) === null ? null : (string) $now['channel_from']];
        if ($after !== $r['after']) {
            throw new CwException('read_back', 'the party reads ' . json_encode($after) . ' after the write, not ' . json_encode($r['after']), 500);
        }
        return $r + ['applied' => $r['result'] !== 'same'];
    }

    /**
     * A-H2: the kit's cutover replan under ITS hold ($run: exactly what delivery.rm_writes_held names; another run or no hold: 409 not_held, nothing
     * done): every key of the active Royal Mail accounts' window planned again (RoyalMailBills::replan with the run), the hold checked again under
     * the bills' lock at every step. A server tool only.
     *
     * @return int the allocations ended or added
     */
    public function cutoverReplan(Caller $caller, string $run, ?int $accountId = null): int
    {
        if ($caller->staffUserId !== null) {
            throw new CwException('forbidden', 'the cutover replan is the go-live kit\'s (a server tool) only', 403);
        }
        // round 3 (A3-H1): the hold checked and the whole replan run under the delivery bills' lock (taken again inside by each step: the same
        // session's named lock nests), so no other run's hold can come between the check and the plan
        return (new DeliveryBills($this->db, null, null, $this->lockWaitSec))->inLock(function () use ($caller, $run, $accountId): int {
            if ($run === '' || RoyalMailBills::heldBy($this->db) !== $run) {
                throw new CwException('not_held', 'the Royal Mail writes are not held by this run: nothing was planned', 409);
            }
            return (new RoyalMailBills($this->db, null, $this->lockWaitSec))->replan($caller, $accountId, RoyalMailBills::REPLAN_DAYS, $run);
        });
    }

    /** @return array{result: string, party: string, before: array{channel: ?string, from: ?string}, after: array{channel: ?string, from: ?string}} */
    /** A REF_FORMS pattern (PHP, /^...$/D) as MySQL's REGEXP_LIKE takes it (the delimiters and flags off); null: none. */
    private static function refRegex(?string $form): ?string
    {
        return $form === null || preg_match('#^/(.*)/D$#', $form, $m) !== 1 ? null : $m[1];
    }

    /** @param ?string $run the hold's run an apply needs (null: a dry run, any hold) */
    private function plan(Db $db, string $partyCode, ?string $channelCode, ?string $from, bool $lock, ?string $run): array
    {
        $bad = static fn (string $code, string $why): CwException => new CwException($code, $why, 422);
        // A-M9: the designated pairs only, by code, before anything else is read
        if (!isset(self::PAIRS[$partyCode]) || ($channelCode !== null && self::PAIRS[$partyCode] !== $channelCode)) {
            throw $bad('not_pair', 'this tool links only ' . implode(', ', array_map(static fn (string $p, string $c): string => "party {$p} to shop {$c}", array_keys(self::PAIRS),
                self::PAIRS)) . ($channelCode === null ? '' : " (not party {$partyCode} to shop {$channelCode})"));
        }
        $party = $db->one('SELECT p.id, p.code, p.channel_id, p.channel_from, c.code AS channel_code FROM delivery_party p LEFT JOIN channel c ON c.id = p.channel_id '
            . 'WHERE p.code = ?' . ($lock ? ' FOR UPDATE' : ''), [$partyCode]) ?? throw $bad('no_party', "there is no delivery party {$partyCode}");
        $before = ['channel' => $party['channel_code'] === null ? null : (string) $party['channel_code'],
            'from' => $party['channel_from'] === null ? null : (string) $party['channel_from']];
        $held = RoyalMailBills::heldBy($db);
        if ($held === null || ($run !== null && $held !== $run)) {
            throw new CwException('not_held', 'the Royal Mail writes are not held' . ($run === null ? '' : ' by this run') . ' (' . RoyalMailBills::HOLD_SETTING
                . '): a party is linked or unlinked only under the go-live kit\'s own hold', 409);
        }
        if ($lock) {
            // the shop's money switch read under a shared lock: a change of it being saved waits for this link, and this link for it (MC1, A-M10)
            $db->value('SELECT setting_key FROM app_setting WHERE setting_key = ? FOR SHARE', [ChannelKind::MONEY_FROM . self::PAIRS[$partyCode]]);
        }
        if ($db->value('SELECT 1 FROM schema_migrations WHERE version = ?', [self::MIGRATION]) === null) {
            throw $bad('schema', 'this schema has not got ' . self::MIGRATION . ': a label a reference puts on an order could not be stored');
        }
        if ($channelCode === null) {
            // the way back: the link taken off (a money channel's party only; a website's is a migration's)
            if ($before['channel'] === null) {
                return ['result' => 'same', 'party' => $partyCode, 'before' => $before, 'after' => $before];
            }
            if ($before['channel'] !== self::PAIRS[$partyCode] || ChannelKind::ofCode($db, $before['channel']) !== ChannelKind::ORDERS_ONLY) {
                throw $bad('not_pair', "{$partyCode} is linked to {$before['channel']}: not this tool's link");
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
