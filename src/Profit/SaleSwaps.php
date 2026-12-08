<?php

declare(strict_types=1);

namespace CW\Profit;

use CW\CwException;
use CW\Db;

/**
 * The swap release, the money side (docs/decisions.md SW1-SW12; 0092): a packer could not find item A, the shop cancelled A's unit without a
 * refund and sent item B on an office sub order (sub_of the original). Connector 0.4.22 sends, on B's snapshot line, `replaces` (the cancelled
 * line ids of the original) and `reason`. Nothing here is read or written for an order without a link: every figure is then exactly as before.
 *
 * A link (B line, A line) RESOLVES (SW2) when the B line's order has sub_of = the order that holds A (same store: every read is by channel),
 * A is a line of that order, cancelled and not removed, B is neither cancelled nor removed, and the sub order is paid and is no re-send (round 2,
 * A1: ONE relationship per order: a re-send's links stay unresolved, `re_send`, PR8 alone applies). Else it is kept and
 * listed ("Swap links to look at", with what is missing: WHY) and changes no figure. While it resolves (SW3-SW6):
 *  - A's line keeps its SALE although cancelled (price - discount - refund, as a line that counts; units 0, cost 0): sale_line.swap_kept;
 *  - B's line is as it always was (free: units and cost, sale 0; priced: its own sale too);
 *  - the sub order is no order when every one of its counting lines is a resolved replacement (sale_order.swap_only; a `swaps` count instead);
 *  - the original carries its swaps and their cost (sale_order.swaps, swap_cost, swap_open) and its margin is worked out with them (as resend_cost).
 *
 * ONE place works it out, from the stored rows, inside OrderSnapshots::apply of either order (the API's money job, the bulk files, the returns
 * sweep, the re-cost, the ERPNext import, the pending costs: all go through apply), so the order of arrival never matters and a back-fill and the
 * live feed agree row for row (PR3):
 *  1. partners() BEFORE the locks: the orders whose figures move with this one's (the order its sub_of names when it sends or holds links; the
 *     sub orders whose links name it). OrderSnapshots::guarded holds their guards too (named locks in name order: the ONE lock order of every
 *     money writer), and apply() locks their days (the daily facts' locks, then the day guards, in day order) before any row (lockDays()).
 *  2. settle() after this order's own rows are written: its links stored as its body says (sync), every link touching the orders resolved again,
 *     and each order's swap figures worked out again from its rows (rework); the partners' day summaries move by the difference here, this order's
 *     with apply()'s own change.
 */
final class SaleSwaps
{
    /** Why a link does not resolve (sale_swap.why; the words: Ui\Words::SWAP_WHY); `rule_off`: profit.swap_rule is off (SW24). */
    public const WHY = ['re_send', 'not_sub_order', 'not_on_original', 'not_cancelled', 'line_removed', 'replacement_cancelled', 'not_paid', 'rule_off'];
    /**
     * SW24 (0092; the lead, 3 Dec 2026: a way back that needs no rollback): `on` (seeded) or `off` = the links are still taken, stored and listed,
     * but none resolves: every order is worked out by the rules before this release. Missing or anything else: off. A change applies to an order
     * the next time it is worked out: bin/swap_rework.php (reworkAll()) works every order that holds or is named by a link out again.
     */
    public const RULE_SETTING = 'profit.swap_rule';
    public const RULE_MODES = ['on', 'off'];
    /** The most orders one run of bin/swap_rework.php works out (it says where to go on: --after). */
    public const REWORK_MAX = 2000;
    /** The most links one list page shows (Swap links to look at). */
    public const PAGE = 100;

    /**
     * The links a body sends: B line id => [[A line id, reason], ...] (lower-case keys are not used: the ids as sent).
     *
     * @param array<string, mixed> $body SnapshotBody::parse()'s shape
     * @return list<array{b: string, a: string, reason: ?string}>
     */
    public static function fromBody(array $body): array
    {
        $out = [];
        foreach ($body['lines'] ?? [] as $l) {
            foreach ($l['replaces'] ?? [] as $a) {
                $out[] = ['b' => (string) $l['line_id'], 'a' => (string) $a, 'reason' => $l['reason'] ?? null];
            }
        }
        return $out;
    }

    /**
     * The orders whose swap figures move with $ref's (before any lock; OrderSnapshots::guarded reads them again under its guards): the order the
     * sub_of of $ref names, when $ref sends links ($bodies: the snapshots it is worked out from) or holds stored ones, and the order its stored
     * links name; the sub orders whose stored links name $ref. Never $ref itself.
     *
     * @param list<array<string, mixed>|null> $bodies
     * @return list<string>
     */
    public static function partners(Db $db, int $channelId, string $ref, array $bodies = []): array
    {
        $out = [];
        foreach ($bodies as $b) {
            if (is_array($b) && ($b['sub_of'] ?? null) !== null && self::fromBody($b) !== []) {
                $out[strtolower((string) $b['sub_of'])] = (string) $b['sub_of'];
            }
        }
        // ONE read, both indexes (ix_sale_swap_sub, ix_sale_swap_orig): the orders its own links name, and the sub orders whose links name it
        foreach ($db->column('SELECT orig_ref FROM sale_swap WHERE channel_id = ? AND sub_ref = ? AND removed_at IS NULL AND orig_ref IS NOT NULL '
            . 'UNION SELECT sub_ref FROM sale_swap WHERE channel_id = ? AND orig_ref = ? AND removed_at IS NULL', [$channelId, $ref, $channelId, $ref]) as $p) {
            $out[strtolower((string) $p)] = (string) $p;
        }
        unset($out[strtolower($ref)]);
        ksort($out, SORT_STRING);
        return array_values($out);
    }

    /**
     * The UK days a partner's figures may move on (apply() locks them first: the daily facts' locks of all, the day guards of the paid ones): each
     * partner's paid day and the label days of its parcels (its follow-ups leave the facts with it when it becomes a swap).
     *
     * @param list<string> $partners
     * @return array{paid: list<string>, facts: list<string>}
     */
    public static function lockDays(Db $db, int $channelId, array $partners): array
    {
        $paid = [];
        $facts = [];
        foreach (array_chunk($partners, 200) as $chunk) {
            $marks = implode(', ', array_fill(0, count($chunk), '?'));
            foreach ($db->column("SELECT day FROM sale_order WHERE channel_id = ? AND order_ref IN ({$marks}) AND day IS NOT NULL", [$channelId, ...$chunk]) as $d) {
                $paid[] = (string) $d;
            }
            $facts = [...$facts, ...OwnerDayFacts::labelDays($db->all("SELECT label_at FROM sale_parcel WHERE channel_id = ? AND order_ref IN ({$marks})",
                [$channelId, ...$chunk]))];
        }
        $paid = array_values(array_unique($paid));
        return ['paid' => $paid, 'facts' => array_values(array_unique([...$paid, ...$facts]))];
    }

    /**
     * After $ref's own rows are written (inside apply(), under the guards of $ref and of every partner, their days locked): $ref's links stored
     * as $body says, every link touching $ref and its partners resolved again, and each of those orders' swap figures worked out again from its
     * rows. The partners' day summaries and daily facts move by the difference here; $ref's own new row and lines are returned for apply()'s
     * change (its own share before is apply()'s).
     *
     * @param array<string, mixed> $body
     * @param list<string> $partners partners() as read before the locks
     * @param list<string> $paidLocked the paid days whose guard apply() holds; $factLocked the days whose facts' lock it holds
     * @param array<string, mixed> $order $ref's sale_order row as apply() wrote it
     * @param array<string, array<string, mixed>> $lines $ref's sale_line rows as apply() wrote them (lower-case line id keys)
     * @param array<string, array<string, int|string>> $rsSeen lower-case ref => the re-send figures the daily facts of that order were last
     *        written with (apply() reads them before any write; round 1, Codex 3): each partner's facts move from what they counted, and the map
     *        follows each write, so apply()'s refreshParent of a chain root moves its facts on from there
     * @return array{0: array<string, mixed>, 1: array<string, array<string, mixed>>} $ref's row and lines with their swap figures
     */
    public static function settle(Db $db, int $channelId, string $ref, array $body, string $now, array $partners, array $paidLocked, array $factLocked,
        array $order, array $lines, array &$rsSeen = []): array
    {
        $links = self::fromBody($body);
        $stored = (int) $db->value('SELECT COUNT(*) FROM sale_swap WHERE channel_id = ? AND sub_ref = ?', [$channelId, $ref]);
        if ($links === [] && $stored === 0 && $partners === [] && (int) ($order['swap_kept'] ?? 0) === 0 && (int) ($order['swaps'] ?? 0) === 0
            && (int) ($order['swap_only'] ?? 0) === 0) {
            return [$order, $lines]; // no swap anywhere near this order: nothing read or written beyond this
        }
        self::sync($db, $channelId, $ref, $body, $links, $now);
        $set = [strtolower($ref) => $ref];
        foreach ([...$partners, ...self::partners($db, $channelId, $ref)] as $p) {
            $set[strtolower($p)] = $p;
        }
        $missing = array_diff(array_keys($set), array_map('strtolower', [$ref, ...$partners]));
        if ($missing !== []) {
            // a partner not locked before (only another money writer holding this order's guard could add one: never): retried
            throw new CwException('busy', 'the orders of a swap changed meanwhile; retry shortly', 503);
        }
        ksort($set, SORT_STRING);
        $resolved = self::resolve($db, $channelId, array_values($set), $now);
        $mine = [$order, $lines];
        // Round 1 (Codex 3): the sub orders and re-sends first, the orders that are neither last: a chain root's margin reads its re-sends' rows
        // (their swap figures), so they are written before it
        $kind = [];
        foreach (array_chunk(array_values($set), 200) as $chunk) {
            foreach ($db->all('SELECT order_ref, sub_of, parent_ref FROM sale_order WHERE channel_id = ? AND order_ref IN (' . implode(', ', array_fill(0, count($chunk), '?'))
                . ')', [$channelId, ...$chunk]) as $r) {
                $kind[strtolower((string) $r['order_ref'])] = $r['sub_of'] !== null || $r['parent_ref'] !== null ? 0 : 1;
            }
        }
        $kind[strtolower($ref)] = ($order['sub_of'] ?? null) !== null || ($order['parent_ref'] ?? null) !== null ? 0 : 1;
        uksort($set, static fn (string $a, string $b): int => [$kind[$a] ?? 1, $a] <=> [$kind[$b] ?? 1, $b]);
        // (the final review, 13: the keys are compared as STRINGS: PHP turns a numeric key such as '9300002' into an int, and an int is never
        // === a string, so $ref itself was worked out as a partner and its settled row never returned)
        $me = strtolower($ref);
        foreach ($set as $k => $p) {
            $k = (string) $k;
            $w = self::rework($db, $channelId, $p, $resolved, $now, $k === $me ? $order : null, $k === $me ? $lines : null);
            if ($w === null) {
                continue;
            }
            [$oldO, $oldL, $newO, $newL] = $w;
            if ($k === $me) {
                $mine = [$newO, $newL];
                continue;
            }
            foreach ([$oldO['day'] ?? null, $newO['day'] ?? null] as $d) {
                if ($d !== null && !in_array((string) $d, $paidLocked, true)) {
                    throw new CwException('busy', 'an order of this swap moved to another day meanwhile; retry shortly', 503);
                }
            }
            $parcels = $db->all('SELECT parcel_ref, label_at, is_partial, removed_at FROM sale_parcel WHERE channel_id = ? AND order_ref = ?', [$channelId, $p]);
            foreach (OwnerDayFacts::labelDays($parcels) as $d) {
                if (!in_array($d, $factLocked, true)) {
                    throw new CwException('busy', 'a parcel of this swap moved to another day meanwhile; retry shortly', 503);
                }
            }
            // the partner's delivery bills, PayPal and card fees are the same before and after (its paid day and money in do not move): left out
            // of both shares alike, so the difference is exactly what the swap moved
            ProfitDays::change($db, $channelId, ProfitDays::orderShare($oldO, $oldL), ProfitDays::orderShare($newO, $newL));
            // its daily facts from what they counted (its re-send figures as its facts were last written: $rsSeen) to what it counts now
            $rsNow = ($newO['parent_ref'] ?? null) === null && (isset($rsSeen[$k]) || OrderSnapshots::hasChain($db, $channelId, $newO))
                ? OrderSnapshots::resendFigures($db, $channelId, (string) $newO['order_ref']) : null;
            // (OV18, 0097: its lines before and now: a swap resolved or ended moves "sent in part, rest refunded")
            OwnerDayFacts::change($db, $channelId, OwnerDayFacts::ofOrder($oldO, $parcels, $oldL, OwnerDayFacts::atLoss($db, $channelId, $oldO, $oldL, $rsSeen[$k] ?? $rsNow)),
                OwnerDayFacts::ofOrder($newO, $parcels, $newL, OwnerDayFacts::atLoss($db, $channelId, $newO, $newL, $rsNow)));
            if ($rsNow !== null) {
                $rsSeen[$k] = $rsNow;
            }
        }
        return $mine;
    }

    /**
     * The links of a sub order as its newest worked-out snapshot sends them: each one made or brought back (its reason and the order its sub_of
     * names now), each one it no longer sends marked removed (kept, counts nothing). A new link starts unresolved; resolve() decides.
     *
     * @param list<array{b: string, a: string, reason: ?string}> $links
     */
    private static function sync(Db $db, int $channelId, string $ref, array $body, array $links, string $now): void
    {
        $orig = $body['sub_of'] ?? null;
        $keep = [];
        foreach ($links as $l) {
            $keep[strtolower($l['b']) . "\n" . strtolower($l['a'])] = true;
            $db->exec('INSERT INTO sale_swap (channel_id, b_line_id, a_line_id, sub_ref, orig_ref, reason, resolved, why, first_at, updated_at, removed_at) '
                // (updated_at first: MySQL sets the columns left to right, each later one seeing the earlier ones' new values)
                . "VALUES (?, ?, ?, ?, ?, ?, 0, 'not_paid', ?, ?, NULL) AS n ON DUPLICATE KEY UPDATE updated_at = IF(sale_swap.removed_at IS NULL "
                . 'AND sale_swap.sub_ref <=> n.sub_ref AND sale_swap.orig_ref <=> n.orig_ref AND sale_swap.reason <=> n.reason, sale_swap.updated_at, n.updated_at), '
                . 'sub_ref = n.sub_ref, orig_ref = n.orig_ref, reason = n.reason, removed_at = NULL',
                [$channelId, $l['b'], $l['a'], $ref, $orig, $l['reason'], $now, $now]);
        }
        foreach ($db->all('SELECT b_line_id, a_line_id FROM sale_swap WHERE channel_id = ? AND sub_ref = ? AND removed_at IS NULL FOR UPDATE', [$channelId, $ref]) as $r) {
            if (!isset($keep[strtolower((string) $r['b_line_id']) . "\n" . strtolower((string) $r['a_line_id'])])) {
                $db->exec('UPDATE sale_swap SET removed_at = ?, resolved = 0, why = NULL, updated_at = ? WHERE channel_id = ? AND b_line_id = ? AND a_line_id = ?',
                    [$now, $now, $channelId, (string) $r['b_line_id'], (string) $r['a_line_id']]);
            }
        }
    }

    /**
     * Every link (not removed) of a sub order in $refs or naming an order in $refs, resolved again from the rows as they are now (SW2), its
     * resolved / why written when they changed. Returns the resolved ones.
     *
     * @param list<string> $refs
     * @return list<array{b: string, a: string, sub: string, orig: string}>
     */
    public static function resolve(Db $db, int $channelId, array $refs, string $now): array
    {
        $out = [];
        if ($refs === []) {
            return $out;
        }
        $on = self::ruleOn($db);
        $marks = implode(', ', array_fill(0, count($refs), '?'));
        $rows = $db->all('SELECT w.b_line_id, w.a_line_id, w.sub_ref, w.orig_ref, w.resolved, w.why, so.sub_of AS s_sub_of, so.paid_at AS s_paid, so.parent_ref AS s_parent, '
            . 'b.order_ref AS b_order, b.cancelled AS b_cancelled, b.removed_at AS b_removed, a.order_ref AS a_order, a.cancelled AS a_cancelled, a.removed_at AS a_removed '
            . 'FROM sale_swap w LEFT JOIN sale_order so ON so.channel_id = w.channel_id AND so.order_ref = w.sub_ref '
            . 'LEFT JOIN sale_line b ON b.channel_id = w.channel_id AND b.line_id = w.b_line_id '
            . 'LEFT JOIN sale_line a ON a.channel_id = w.channel_id AND a.line_id = w.a_line_id '
            . "WHERE w.channel_id = ? AND w.removed_at IS NULL AND (w.sub_ref IN ({$marks}) OR w.orig_ref IN ({$marks})) ORDER BY w.b_line_id, w.a_line_id",
            [$channelId, ...$refs, ...$refs]);
        foreach ($rows as $r) {
            $why = $on ? self::why($r) : 'rule_off';
            if ((int) $r['resolved'] !== ($why === null ? 1 : 0) || $r['why'] !== $why) {
                $db->exec('UPDATE sale_swap SET resolved = ?, why = ?, updated_at = ? WHERE channel_id = ? AND b_line_id = ? AND a_line_id = ?',
                    [$why === null ? 1 : 0, $why, $now, $channelId, (string) $r['b_line_id'], (string) $r['a_line_id']]);
            }
            if ($why === null) {
                $out[] = ['b' => (string) $r['b_line_id'], 'a' => (string) $r['a_line_id'], 'sub' => (string) $r['sub_ref'], 'orig' => (string) $r['s_sub_of']];
            }
        }
        return $out;
    }

    /**
     * Why a link does not resolve (null: it does), from its row joined with the sub order and both lines (SW2). Pure.
     *
     * @param array<string, mixed> $r
     */
    public static function why(array $r): ?string
    {
        $sub = $r['s_sub_of'] ?? null;
        return match (true) {
            // round 2 (A1, Codex r2 3): ONE relationship per order: a re-send (parent_ref) is never a swap's sub order: PR8 alone applies to it
            ($r['s_parent'] ?? null) !== null => 're_send',
            $sub === null || strcasecmp((string) $sub, (string) $r['sub_ref']) === 0 => 'not_sub_order',
            ($r['a_order'] ?? null) === null || strcasecmp((string) $r['a_order'], (string) $sub) !== 0 => 'not_on_original',
            ($r['a_removed'] ?? null) !== null => 'line_removed',
            (int) ($r['a_cancelled'] ?? 0) !== 1 => 'not_cancelled',
            ($r['b_order'] ?? null) === null || strcasecmp((string) $r['b_order'], (string) $r['sub_ref']) !== 0 || (int) ($r['b_cancelled'] ?? 0) === 1
                || ($r['b_removed'] ?? null) !== null => 'replacement_cancelled',
            ($r['s_paid'] ?? null) === null => 'not_paid',
            default => null,
        };
    }

    /**
     * One order's swap figures worked out again from its rows and the resolved links (SW3-SW6): its cancelled lines a resolved link names keep
     * their sale (swap_kept), the others count nothing; its totals from its lines (OrderSnapshots::totals, from its stored order-level figures);
     * swap_only; its swaps, their cost and how many have no known cost; its margin with its re-sends and swaps. Rows written only when something
     * changed. Null when the order is not stored or nothing changed (for $ref itself: always its rows).
     *
     * @param list<array{b: string, a: string, sub: string, orig: string}> $resolved
     * @param array<string, mixed>|null $order the row as apply() just wrote it ($ref itself), else read here FOR UPDATE
     * @param array<string, array<string, mixed>>|null $lines its lines as apply() just wrote them
     * @return array{0: array<string, mixed>, 1: array<string, array<string, mixed>>, 2: array<string, mixed>, 3: array<string, array<string, mixed>>}|null
     */
    private static function rework(Db $db, int $channelId, string $ref, array $resolved, string $now, ?array $order, ?array $lines): ?array
    {
        if ($order === null) {
            $order = $db->one('SELECT * FROM sale_order WHERE channel_id = ? AND order_ref = ? FOR UPDATE', [$channelId, $ref]);
            if ($order === null) {
                return null;
            }
            $lines = [];
            foreach ($db->all('SELECT * FROM sale_line WHERE channel_id = ? AND order_ref = ? FOR UPDATE', [$channelId, (string) $order['order_ref']]) as $l) {
                $lines[strtolower((string) $l['line_id'])] = $l;
            }
        }
        $ref = (string) $order['order_ref'];
        $kept = [];
        $mineB = [];
        $sentB = [];
        foreach ($resolved as $x) {
            if (strcasecmp($x['orig'], $ref) === 0) {
                $kept[strtolower($x['a'])] = true;
                $sentB[strtolower($x['b'])] = $x['b'];
            }
            if (strcasecmp($x['sub'], $ref) === 0) {
                $mineB[strtolower($x['b'])] = true;
            }
        }
        $vatBp = (int) $order['vat_bp'];
        $clone = ($order['parent_ref'] ?? null) !== null;
        $newLines = [];
        $changedLines = [];
        foreach ($lines as $k => $l) {
            $want = isset($kept[$k]) && (int) $l['cancelled'] === 1 && $l['removed_at'] === null ? 1 : 0;
            if ((int) ($l['swap_kept'] ?? 0) === $want || (int) $l['cancelled'] !== 1) {
                $newLines[$k] = $l;
                continue;
            }
            // a cancelled line: its sale kept (as a line that counts: price - discount - refund; a clone sells nothing, PR129), or nothing again
            $m = $want === 1 ? ProfitMath::line(['qty' => (int) $l['qty'], 'price_inc' => (int) $l['price_inc'], 'discount_inc' => (int) $l['discount_inc'],
                'refund_inc' => (int) $l['refund_inc'], 'cancelled' => false, 'free' => (int) $l['is_free'] === 1], (int) $l['units_per_item'], (int) $l['restocked'] === 1,
                $vatBp) : ['sale_inc' => 0, 'sale_ex' => 0];
            $newLines[$k] = array_merge($l, ['swap_kept' => $want, 'sale_inc' => $clone ? 0 : (int) $m['sale_inc'], 'sale_ex' => $clone ? 0 : (int) $m['sale_ex'],
                'updated_at' => $now]);
            $changedLines[] = $k;
        }
        $pseudo = ['parent_ref' => $order['parent_ref'], 'order_refund_inc' => (int) $order['order_refund_inc'], 'grand_inc' => (int) $order['grand_inc'],
            'delivery' => ['method_id' => $order['delivery_method_id'], 'method' => $order['delivery_method'], 'charged_inc' => (int) $order['delivery_charged_inc'],
                'refund_inc' => (int) $order['delivery_refund_inc']]];
        $new = array_merge($order, OrderSnapshots::totals($pseudo, $newLines, $vatBp));
        $new['swap_kept'] = count(array_filter($newLines, static fn (array $l): bool => (int) ($l['swap_kept'] ?? 0) === 1 && $l['removed_at'] === null));
        $counting = array_filter($newLines, static fn (array $l): bool => $l['removed_at'] === null && (int) $l['cancelled'] === 0);
        $new['swap_only'] = ($order['sub_of'] ?? null) !== null && $order['paid_at'] !== null && $counting !== []
            && array_diff(array_keys($counting), array_keys($mineB)) === [] ? 1 : 0;
        $f = self::sentFigures($db, $channelId, array_values($sentB));
        $new['swaps'] = $f['n'];
        $new['swap_cost'] = $f['c'];
        $new['swap_open'] = $f['open'];
        // round 1 (Codex 6): the part of them that is the selling shop's own goods (by each replacement line's recorded owner, as the day's split)
        $new['swap_own_cost'] = $f['c_own'];
        $new['swap_own_open'] = $f['open_own'];
        // round 1 (Codex 3, 5): the cost of its OWN lines that are resolved replacements sent for another order: inside its cost and its day (money
        // adds up), left out of its margin and of the loss lists (the original carries it), and out of its chain root's re-send cost (once)
        $out = ['c' => 0, 'own' => 0, 'nc' => 0, 'own_nc' => 0, 'wait' => 0, 'own_wait' => 0];
        foreach ($newLines as $k => $l) {
            if (isset($mineB[$k]) && $l['removed_at'] === null) {
                $own = ($l['item_owner'] ?? null) !== null;
                $out['c'] += (int) $l['cost'];
                $out['own'] += $own ? (int) $l['cost'] : 0;
                // round 2 (A3, Codex r2 6): the outgoing replacements' units with no price and lines waiting for one, left out of the margin's
                // and the rankings' "cost known" checks (they stay in the money's)
                $nc = OrderSnapshots::unitsNoCost($l);
                $wait = $l['cost_source'] === null && $l['day'] !== null && (int) $l['units'] > 0 && (int) $l['restocked'] === 0 ? 1 : 0;
                $out['nc'] += $nc;
                $out['own_nc'] += $own ? $nc : 0;
                $out['wait'] += $wait;
                $out['own_wait'] += $own ? $wait : 0;
            }
        }
        $new['swap_out_nc'] = $out['nc'];
        $new['swap_out_own_nc'] = $out['own_nc'];
        $new['swap_out_wait'] = $out['wait'];
        $new['swap_out_own_wait'] = $out['own_wait'];
        $new['swap_out_cost'] = $out['c'];
        $new['swap_out_own_cost'] = $out['own'];
        // round 2 (A1, Codex r2 3): a chain's first order is re-derived AFTER the links are settled, in every arrival order: its re-sends' figures
        // read now (its re-sends were worked out before it: settle's order), never the ones read before the swap work
        $rsNow = ($order['parent_ref'] ?? null) === null ? OrderSnapshots::resendFigures($db, $channelId, $ref) : null;
        if ($rsNow !== null) {
            $new['resends'] = (int) $rsNow['n'];
            $new['resend_cost'] = (int) $rsNow['c'];
        }
        $new['margin_bp'] = OrderSnapshots::marginOf($db, $channelId, $new, $newLines, $rsNow, $mineB);
        $fields = ['units', 'goods_inc', 'discount_inc', 'line_refund_inc', 'sale_inc', 'sale_ex', 'cost', 'units_no_cost', 'order_refund_ex', 'own_units', 'own_sale_ex',
            'own_refund_ex', 'own_cost', 'own_no_cost', 'swap_kept', 'swap_only', 'swaps', 'swap_cost', 'swap_open', 'swap_own_cost', 'swap_own_open', 'swap_out_cost',
            'swap_out_own_cost', 'swap_out_nc', 'swap_out_own_nc', 'swap_out_wait', 'swap_out_own_wait', 'resends', 'resend_cost', 'margin_bp'];
        $same = $changedLines === [];
        foreach ($fields as $c) {
            $same = $same && ((string) ($order[$c] ?? '') === (string) ($new[$c] ?? ''));
        }
        if ($same) {
            return [$order, $lines, $order, $lines];
        }
        foreach ($changedLines as $k) {
            $l = $newLines[$k];
            $db->exec('UPDATE sale_line SET swap_kept = ?, sale_inc = ?, sale_ex = ?, updated_at = ? WHERE channel_id = ? AND line_id = ?',
                [(int) $l['swap_kept'], (int) $l['sale_inc'], (int) $l['sale_ex'], $now, $channelId, (string) $l['line_id']]);
        }
        $set = implode(', ', array_map(static fn (string $c): string => "`{$c}` = ?", $fields));
        $db->exec("UPDATE sale_order SET {$set}, updated_at = ? WHERE channel_id = ? AND order_ref = ?",
            [...array_map(static fn (string $c): mixed => $new[$c], $fields), $now, $channelId, $ref]);
        $new['updated_at'] = $now;
        return [$order, $lines, $new, $newLines];
    }

    /**
     * The replacement lines sent for an order's lines (resolved links' B lines, each once): how many, their cost and how many have no known cost
     * (no price, or waiting for the cost job), from their own rows (SW5).
     *
     * @param list<string> $bLines
     * @return array{n: int, c: int, open: int, c_own: int, open_own: int} c_own / open_own: the part of them that is the shop's own goods
     */
    public static function sentFigures(Db $db, int $channelId, array $bLines): array
    {
        $out = ['n' => 0, 'c' => 0, 'open' => 0, 'c_own' => 0, 'open_own' => 0];
        foreach (array_chunk($bLines, 500) as $chunk) {
            foreach ($db->all('SELECT cost, cost_source, units, restocked, removed_at, day, item_owner FROM sale_line WHERE channel_id = ? AND line_id IN ('
                . implode(', ', array_fill(0, count($chunk), '?')) . ')', [$channelId, ...$chunk]) as $b) {
                $own = $b['item_owner'] !== null;
                $out['n']++;
                $out['c'] += (int) $b['cost'];
                $out['c_own'] += $own ? (int) $b['cost'] : 0;
                $counts = $b['removed_at'] === null && (int) $b['units'] > 0 && (int) $b['restocked'] === 0;
                if ($counts && ($b['cost_source'] === 'none' || $b['cost_source'] === null)) {
                    $out['open']++;
                    $out['open_own'] += $own ? 1 : 0;
                }
            }
        }
        return $out;
    }

    /**
     * The links of one order for its page (SW7): those of its own lines when it is a sub order (what each replaces), those naming its lines when
     * it is the original (what each was swapped for), with the other line's item name and order. Reads only.
     *
     * @return list<array<string, mixed>>
     */
    public static function ofOrder(Db $db, int $channelId, string $ref): array
    {
        return array_map(static fn (array $r): array => ['resolved' => (int) $r['resolved']] + $r, $db->all(
            'SELECT w.b_line_id, w.a_line_id, w.sub_ref, w.orig_ref, CAST(w.reason AS CHAR) AS reason, w.resolved, w.why, w.updated_at, '
            . 'b.order_ref AS b_order, bs.name AS b_name, a.order_ref AS a_order, sa.name AS a_name '
            . 'FROM sale_swap w LEFT JOIN sale_line b ON b.channel_id = w.channel_id AND b.line_id = w.b_line_id LEFT JOIN sku bs ON bs.id = b.sku_id '
            . 'LEFT JOIN sale_line a ON a.channel_id = w.channel_id AND a.line_id = w.a_line_id LEFT JOIN sku sa ON sa.id = a.sku_id '
            . 'WHERE w.channel_id = ? AND w.removed_at IS NULL AND (w.sub_ref = ? OR w.orig_ref = ?) ORDER BY w.b_line_id, w.a_line_id',
            [$channelId, $ref, $ref]));
    }

    /**
     * "Swap links to look at" (SW7): every link not resolved (not removed), newest first, one store or all, PAGE at most, with the store's name.
     * From ix_sale_swap_look. Reads only.
     *
     * @return array{rows: list<array<string, mixed>>, more: bool}
     */
    public static function toLookAt(Db $db, ?int $store): array
    {
        $rows = $db->all('SELECT w.channel_id, c.name AS store, w.b_line_id, w.a_line_id, w.sub_ref, w.orig_ref, CAST(w.reason AS CHAR) AS reason, w.why, w.updated_at '
            . 'FROM sale_swap w FORCE INDEX (ix_sale_swap_look) JOIN channel c ON c.id = w.channel_id '
            . 'WHERE w.resolved = 0 AND w.removed_at IS NULL' . ($store === null ? '' : ' AND w.channel_id = ?') . ' ORDER BY w.updated_at DESC LIMIT ' . (self::PAGE + 1),
            $store === null ? [] : [$store]);
        return ['rows' => array_slice($rows, 0, self::PAGE), 'more' => count($rows) > self::PAGE];
    }

    /** profit.swap_rule (SW24): whether a link may resolve; read on every settle (a plain read of a seed table, no lock). Missing / other: off. */
    public static function ruleOn(Db $db): bool
    {
        $raw = $db->value('SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = ?', [self::RULE_SETTING]);
        return is_string($raw) && json_decode($raw, false, 2) === 'on';
    }

    /**
     * SW24: every order that holds or is named by a link (sale_swap, removed links included), in (store, ref) order after $after, at most $max,
     * worked out again from its stored snapshot (OrderSnapshots::recompute: its swap figures, and its partners', follow profit.swap_rule as it is
     * now). Without $go nothing is written (the orders are only counted). An order another money writer holds is left busy; round 1 (Codex 12):
     * never skipped by the cursor: when any is busy, `next` stays just before the FIRST busy order of the run (null with `more`: from the cursor
     * the run started at, or the beginning), `busy_refs` names them, and the caller keeps failing until none is left.
     *
     * @param array{0: int, 1: string}|null $after
     * @return array{orders: int, reworked: int, not_stored: int, busy: int, busy_refs: list<string>, next: ?array{0: int, 1: string}, more: bool}
     */
    public static function reworkAll(Db $db, OrderSnapshots $svc, ?array $after, int $max, bool $go): array
    {
        $max = max(1, min($max, self::REWORK_MAX));
        // (the final review, 6: and the orders whose stored body sends links that have no sale_swap row: unlinked())
        $u = self::unlinked($db);
        $rows = $db->all('SELECT channel_id, ref FROM (SELECT channel_id, sub_ref AS ref FROM sale_swap UNION SELECT channel_id, orig_ref FROM sale_swap WHERE orig_ref IS NOT NULL'
            . ($u === null ? '' : ' UNION ' . $u[0]) . ') x '
            . ($after === null ? '' : 'WHERE (channel_id, ref) > (?, ?) ') . 'ORDER BY channel_id, ref LIMIT ' . ($max + 1),
            [...($u === null ? [] : $u[1]), ...($after === null ? [] : [$after[0], $after[1]])]);
        $more = count($rows) > $max;
        $rows = array_slice($rows, 0, $max);
        $out = ['orders' => count($rows), 'reworked' => 0, 'not_stored' => 0, 'busy' => 0, 'busy_refs' => [], 'next' => null, 'more' => false];
        $firstBusy = null;
        foreach ($rows as $i => $r) {
            if (!$go) {
                continue;
            }
            try {
                $out[$svc->recompute((int) $r['channel_id'], (string) $r['ref']) ? 'reworked' : 'not_stored']++;
            } catch (\Throwable $e) {
                if (!OrderSnapshots::isBusy($e)) {
                    throw $e;
                }
                $out['busy']++;
                $out['busy_refs'][] = $r['channel_id'] . ':' . $r['ref'];
                $firstBusy ??= $i;
            }
        }
        if ($firstBusy !== null) {
            // go on from just before the first order left busy (it, and every order after it, is worked out again by the next run)
            $out['next'] = $firstBusy === 0 ? $after : [(int) $rows[$firstBusy - 1]['channel_id'], (string) $rows[$firstBusy - 1]['ref']];
            $out['more'] = true;
        } elseif ($more && $rows !== []) {
            $last = $rows[count($rows) - 1];
            $out['next'] = [(int) $last['channel_id'], (string) $last['ref']];
            $out['more'] = true;
        }
        return $out;
    }

    /**
     * Round 1 (Codex 13; the way back: profit.swap_rule off, the re-work, THIS check, and only then a code rollback): what still carries a swap
     * figure: orders (any swap column not 0), lines (swap_kept), day rows (swaps), links resolved; and whether the rule is off. `clean` only when
     * the rule is off and nothing carries one. Reads only: one count of each table (sale_order and sale_line are read whole once each).
     *
     * Round 2 (A1, Codex r2 3 and 8): it also re-derives the first order of every chain that holds an order with a link (the orders of sale_swap
     * and their roots): its re-send figures and margin as they follow from the rows (OrderSnapshots::chainFigures) against the stored ones
     * (`roots` that differ), and each of those orders' days: the day summaries and the daily facts against what their orders add up to (`facts`:
     * days that differ; a row of zeros an item's day keeps is the known empty-row case, not counted).
     *
     * The final review: all thirteen order columns of 0092 (8), and the stored bodies that send links with no sale_swap row (6, `unlinked`).
     *
     * @return array{rule_off: bool, orders: int, lines: int, days: int, links: int, roots: int, facts: int, unlinked: int, clean: bool}
     */
    public static function verifyOff(Db $db): array
    {
        // (the final review, 8: every one of the thirteen order columns 0092 adds)
        $orders = (int) $db->value('SELECT COUNT(*) FROM sale_order WHERE swap_kept <> 0 OR swaps <> 0 OR swap_cost <> 0 OR swap_open <> 0 OR swap_own_cost <> 0 '
            . 'OR swap_own_open <> 0 OR swap_out_cost <> 0 OR swap_out_own_cost <> 0 OR swap_out_nc <> 0 OR swap_out_own_nc <> 0 OR swap_out_wait <> 0 '
            . 'OR swap_out_own_wait <> 0 OR swap_only <> 0');
        // (the final review, 6: a stored body that sends links with no sale_swap row: not worked out under this release yet)
        $u = self::unlinked($db);
        $unlinked = $u === null ? 0 : (int) $db->value("SELECT COUNT(*) FROM ({$u[0]}) x", $u[1]);
        $lines = (int) $db->value('SELECT COUNT(*) FROM sale_line WHERE swap_kept <> 0');
        $days = (int) $db->value('SELECT COUNT(*) FROM profit_day WHERE swaps <> 0');
        $links = (int) $db->value('SELECT COUNT(*) FROM sale_swap WHERE resolved <> 0');
        $off = !self::ruleOn($db);
        $roots = [];
        $dayKeys = [];
        foreach ($db->all('SELECT channel_id, sub_ref AS ref FROM sale_swap UNION SELECT channel_id, orig_ref FROM sale_swap WHERE orig_ref IS NOT NULL') as $r) {
            $ch = (int) $r['channel_id'];
            $root = OrderSnapshots::rootOf($db, $ch, (string) $r['ref']);
            $roots[$ch . "\n" . strtolower($root)] = [$ch, $root];
            foreach ([(string) $r['ref'], $root] as $o) {
                $d = $db->value('SELECT day FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$ch, $o]);
                if ($d !== null) {
                    $dayKeys[$ch . "\n" . $d] = [$ch, (string) $d];
                }
            }
        }
        $rootsOff = 0;
        foreach ($roots as [$ch, $root]) {
            $p = $db->one('SELECT * FROM sale_order WHERE channel_id = ? AND order_ref = ? AND parent_ref IS NULL', [$ch, $root]);
            if ($p === null) {
                continue;
            }
            ['rs' => $rs, 'margin' => $margin] = OrderSnapshots::chainFigures($db, $ch, $p);
            if ((int) $p['resends'] !== (int) $rs['n'] || (int) $p['resend_cost'] !== (int) $rs['c'] || ($p['margin_bp'] === null ? null : (int) $p['margin_bp']) !== $margin) {
                $rootsOff++;
            }
        }
        $factsOff = 0;
        foreach ($dayKeys as [$ch, $d]) {
            $diff = array_filter(ProfitDays::differences($db, $ch, $d), static fn (string $m): bool => !str_contains($m, 'a row of zeros kept'));
            if ($diff !== [] || OwnerDayFacts::differences($db, $ch, $d) !== []) {
                $factsOff++;
            }
        }
        return ['rule_off' => $off, 'orders' => $orders, 'lines' => $lines, 'days' => $days, 'links' => $links, 'roots' => $rootsOff, 'facts' => $factsOff,
            'unlinked' => $unlinked,
            'clean' => $off && $orders === 0 && $lines === 0 && $days === 0 && $links === 0 && $rootsOff === 0 && $factsOff === 0 && $unlinked === 0];
    }

    /**
     * The final review (6): the orders whose STORED snapshot body sends links (`replaces` on a line) but which have no sale_swap row at all: a
     * body this release's API stored that the release before's money job worked out after a code rollback (it never makes links). The re-work
     * works them out again (their links then made and resolved as the rule says); --verify-off counts them. Only bodies stored since 0092 was
     * applied on this database (none before can carry links); no record of 0092: none. Its SQL selects (channel_id, ref).
     *
     * @return array{0: string, 1: list<string>}|null
     */
    private static function unlinked(Db $db): ?array
    {
        $since = $db->value("SELECT applied_at FROM schema_migrations WHERE version = '0092_swap_links.sql'");
        if ($since === null) {
            return null;
        }
        return ['SELECT s.channel_id, s.order_ref AS ref FROM order_snapshot s WHERE s.stored_at >= ? AND JSON_CONTAINS_PATH(s.body, \'one\', \'$.lines[*].replaces\') '
            . 'AND NOT EXISTS (SELECT 1 FROM sale_swap w WHERE w.channel_id = s.channel_id AND w.sub_ref = s.order_ref)', [(string) $since]];
    }

    /** How many links wait to be looked at (one store or all). */
    public static function toLookAtCount(Db $db, ?int $store = null): int
    {
        return (int) $db->value('SELECT COUNT(*) FROM sale_swap FORCE INDEX (ix_sale_swap_look) WHERE resolved = 0 AND removed_at IS NULL'
            . ($store === null ? '' : ' AND channel_id = ?'), $store === null ? [] : [$store]);
    }
}
