<?php

declare(strict_types=1);

namespace CW\Chat;

use CW\Db;

/**
 * The poll's reads (PLAN 4.7, 2.11, 2.12, 5.1; the plan review's M6, M7, M13): my conversations with my stored counters (no COUNT on the
 * messages), and, only when a conversation is open, its messages changed after the page's cursor (revision order, at most POLL_PAGE, "more"
 * when there are more, the cursor = the last revision in THIS page, never the conversation's seq).
 *
 * All of it in ONE read-only snapshot. The connection runs READ-COMMITTED (Db), where MySQL ignores WITH CONSISTENT SNAPSHOT, so the
 * snapshot's transaction is made REPEATABLE READ for itself first (SET TRANSACTION applies to the next transaction only; CH12). It is begun
 * only on a connection with no transaction open (lesson 62): on the live poll, after the live part has finished (CH13).
 */
final class ChatPoll
{
    /**
     * Runs $fn inside one read-only consistent snapshot on $db.
     *
     * @template T
     * @param \Closure(): T $fn
     * @return T
     */
    public static function snapshot(Db $db, \Closure $fn): mixed
    {
        if ($db->inTransaction()) {
            throw ChatErrors::refuse('chat_busy', 503); // never a transaction on a connection that holds one (lesson 62)
        }
        $db->pdo()->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->pdo()->exec('START TRANSACTION READ ONLY, WITH CONSISTENT SNAPSHOT');
        try {
            $out = $fn();
        } catch (\Throwable $e) {
            $db->pdo()->exec('ROLLBACK');
            throw $e;
        }
        $db->pdo()->exec('COMMIT');
        return $out;
    }

    /**
     * The poll's answer for $me (a chat person: the caller checks), tagged with who it is for and the page's generation.
     *
     * @param array{c: ?string, after: int, gen: int} $in
     * @param array{mode: string, max_chars: int, poll: int, open: int, hidden: int, files_max_mb: int} $s
     * @return array<string, mixed>
     */
    public static function answer(Db $db, int $me, array $in, array $s): array
    {
        // A person's first marker in the team room, written once (outside the snapshot): the only write a poll may make (5.1).
        $mine = $db->value('SELECT r.staff_user_id FROM chat_read r JOIN chat_conversation c ON c.id = r.conversation_id AND c.team_one = 1 WHERE r.staff_user_id = ?', [$me]);
        if ($mine === null) {
            ChatStore::enrol($db, $me);
        }
        return self::snapshot($db, static function () use ($db, $me, $in, $s): array {
            $list = ChatAccess::conversations($db, $me);
            $others = [];
            foreach ($list as $conv) {
                if ($conv['kind'] === 'private') {
                    $others[] = $conv['user_lo'] === $me ? (int) $conv['user_hi'] : (int) $conv['user_lo'];
                }
            }
            $on = array_flip(ChatPeople::which($db, $others));
            // cut: where the owner's 12 months begin now, so a page left open drops what passed them (the final review's M13)
            $out = ['me' => $me, 'gen' => $in['gen'], 'mode' => 'on', 'pace' => self::pace($s), 'list' => [], 'unread' => 0, 'notify' => 0, 'cut' => ChatView::cut($db)];
            foreach ($list as $conv) {
                $c = ChatAccess::nameOf($conv, $me);
                $with = $conv['kind'] === 'team' ? 0 : (int) substr($c, 1);
                $row = ['c' => $c, 'kind' => $conv['kind'], 'with' => $with, 'unread' => $conv['unread'] ?? 0, 'notify' => $conv['notify_seq'] ?? 0,
                    'last' => $conv['last_no']];
                if ($with > 0 && !isset($on[$with])) {
                    $row['off'] = 1;
                }
                $out['list'][] = $row;
                $out['unread'] += $row['unread'];
                $out['notify'] += $row['notify'];
            }
            $c = $in['c'];
            if ($c !== null) {
                $conv = ChatAccess::conversation($db, $me, $c);
                $open = ['c' => $c, 'msgs' => [], 'more' => false, 'after' => $in['after']];
                if ($conv !== null) {
                    $rows = ChatAccess::after($db, $me, $conv['id'], $in['after'], ChatPolicy::POLL_PAGE);
                    $open['more'] = count($rows) > ChatPolicy::POLL_PAGE;
                    $rows = array_slice($rows, 0, ChatPolicy::POLL_PAGE);
                    $labels = $rows === [] ? [] : ChatPeople::labels($db);
                    foreach ($rows as $r) {
                        $open['msgs'][] = ChatView::message($r, $me, $labels);
                        $open['after'] = (int) $r['rev'];
                    }
                    $open['last'] = $conv['last_no'];
                }
                $out['open'] = $open;
            }
            return $out;
        });
    }

    /**
     * A conversation opened, or "Show earlier" (PLAN 4.7): the newest HISTORY_PAGE messages numbered below $before (null: the newest), oldest
     * first, "more" when older ones exist, and (opening only) `after` = the conversation's seq read in the same snapshot: the poll starts there.
     *
     * @return array<string, mixed>
     */
    public static function history(Db $db, int $me, string $c, ?int $before, int $gen): array
    {
        return self::snapshot($db, static function () use ($db, $me, $c, $before, $gen): array {
            $conv = ChatAccess::conversation($db, $me, $c);
            $out = ['me' => $me, 'gen' => $gen, 'c' => $c, 'msgs' => [], 'more' => false];
            if ($before === null) {
                $out['after'] = $conv['seq'] ?? 0;
                $out['last'] = $conv['last_no'] ?? 0;
            }
            if ($conv === null) {
                return $out;
            }
            $rows = ChatAccess::before($db, $me, $conv['id'], $before, ChatPolicy::HISTORY_PAGE);
            $out['more'] = count($rows) > ChatPolicy::HISTORY_PAGE;
            $labels = $rows === [] ? [] : ChatPeople::labels($db);
            foreach (array_reverse(array_slice($rows, 0, ChatPolicy::HISTORY_PAGE)) as $r) {
                $out['msgs'][] = ChatView::message($r, $me, $labels);
            }
            $out['cut'] = ChatView::cut($db);
            return $out;
        });
    }

    /** The paces in milliseconds (the page holds no number of its own). @param array{poll: int, open: int, hidden: int} $s @return array{shut: int, open: int, hidden: int} */
    public static function pace(array $s): array
    {
        return ['shut' => $s['poll'] * 1000, 'open' => $s['open'] * 1000, 'hidden' => $s['hidden'] * 1000];
    }
}
