<?php

declare(strict_types=1);

namespace CW\Chat;

use CW\Db;

/**
 * "Only the two people" (the owner's choice 2; PLAN 3.1; the plan review's H1, H7, H9): the ONE reader of chat rows for a person. Nothing
 * else in CW selects a message's text or a file's name (ChatFenceTest). Every read here carries the one visibility fragment
 *
 *   (c.kind = 'team' OR c.user_lo = ? OR c.user_hi = ?)      bound [me, me], POSITIONAL (Db binds a named parameter only once: F13)
 *
 * and, for messages and files, the 12-month rule (m.created_at > NOW(6) - INTERVAL 12 MONTH), so content past the owner's 12 months is never
 * shown even on a night the purge did not run. $me is the signed-in person from the session (never from the request). A file is reached only
 * through its message and the message's conversation (chat_file has no conversation id); a deleted message's file is gone with it.
 * No role, permission or job is asked: an admin, a reviewer, a people manager and an auditor are ordinary people here. Not visible and no
 * such thing are the same answer (null), decided by one read with no lock (M2).
 */
final class ChatAccess
{
    public const VIS = "(c.kind = 'team' OR c.user_lo = ? OR c.user_hi = ?)";
    /** What a page may be shown of a message (and its file), plus the seconds left of its 10 minutes by the database's clock. */
    private const MSG = 'm.id, m.pub, m.conversation_id, m.msg_no, m.rev, m.sender_id, m.body, m.mentions, m.created_at, m.edited_at, m.deleted_at, '
        . 'UNIX_TIMESTAMP(m.created_at) AS ts, '
        . 'GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(6), m.created_at + INTERVAL ' . ChatPolicy::EDIT_MINUTES . ' MINUTE)) AS edit_s, '
        . 'f.token AS f_token, f.name AS f_name, f.mime AS f_mime, f.kind AS f_kind, f.size_bytes AS f_size, (f.thumb_as IS NOT NULL) AS f_thumb';

    /**
     * A conversation the page names: "team", or "p<staff id>" = MY private chat with that person (nobody can name another pair's chat at
     * all). Null: not a name, myself, or no such chat yet.
     *
     * @return array{id: int, kind: string, user_lo: ?int, user_hi: ?int, seq: int, last_no: int}|null
     */
    public static function conversation(Db $db, int $me, string $c): ?array
    {
        $pair = self::pair($me, $c);
        if ($c === 'team') {
            $r = $db->one('SELECT c.id, c.kind, c.user_lo, c.user_hi, c.seq, c.last_no FROM chat_conversation c WHERE c.team_one = 1 AND ' . self::VIS, [$me, $me]);
        } elseif ($pair !== null) {
            $r = $db->one("SELECT c.id, c.kind, c.user_lo, c.user_hi, c.seq, c.last_no FROM chat_conversation c WHERE c.kind = 'private' AND c.user_lo = ? "
                . 'AND c.user_hi = ? AND ' . self::VIS, [$pair[0], $pair[1], $me, $me]);
        } else {
            return null;
        }
        return $r === null ? null : self::conv($r);
    }

    /** [lo, hi] of "p<id>" for $me (null: not a private name, or myself). @return array{0: int, 1: int}|null */
    public static function pair(int $me, string $c): ?array
    {
        if (preg_match('/^p([1-9][0-9]{0,9})$/D', $c, $m) !== 1 || (int) $m[1] === $me || (int) $m[1] > 4294967295) {
            return null;
        }
        $other = (int) $m[1];
        return [min($me, $other), max($me, $other)];
    }

    /** The page's name of a conversation row for $me. @param array{kind: string, user_lo: ?int, user_hi: ?int} $conv */
    public static function nameOf(array $conv, int $me): string
    {
        return $conv['kind'] === 'team' ? 'team' : 'p' . ($conv['user_lo'] === $me ? (int) $conv['user_hi'] : (int) $conv['user_lo']);
    }

    /**
     * Every conversation $me sees, with $me's place in it (no row yet: nulls).
     *
     * @return list<array{id: int, kind: string, user_lo: ?int, user_hi: ?int, seq: int, last_no: int, last_read_no: ?int, unread: ?int, notify_seq: ?int}>
     */
    public static function conversations(Db $db, int $me): array
    {
        $out = [];
        foreach ($db->all('SELECT c.id, c.kind, c.user_lo, c.user_hi, c.seq, c.last_no, r.last_read_no, r.unread, r.notify_seq FROM chat_conversation c '
            . 'LEFT JOIN chat_read r ON r.conversation_id = c.id AND r.staff_user_id = ? WHERE ' . self::VIS . ' ORDER BY c.id', [$me, $me, $me]) as $r) {
            $out[] = self::conv($r) + ['last_read_no' => $r['last_read_no'] === null ? null : (int) $r['last_read_no'],
                'unread' => $r['unread'] === null ? null : (int) $r['unread'], 'notify_seq' => $r['notify_seq'] === null ? null : (int) $r['notify_seq']];
        }
        return $out;
    }

    /**
     * The messages of a visible conversation changed after revision $after, oldest change first, at most $limit + 1 (the caller says "more").
     *
     * @return list<array<string, mixed>>
     */
    public static function after(Db $db, int $me, int $convId, int $after, int $limit): array
    {
        return $db->all('SELECT ' . self::MSG . ' FROM chat_message m JOIN chat_conversation c ON c.id = m.conversation_id LEFT JOIN chat_file f ON f.message_id = m.id '
            . 'WHERE m.conversation_id = ? AND m.rev > ? AND ' . self::VIS . ' AND ' . ChatPolicy::keepSql('m.created_at') . ' ORDER BY m.rev LIMIT ' . ($limit + 1),
            [$convId, $after, $me, $me]);
    }

    /**
     * The newest $limit + 1 messages of a visible conversation numbered below $before (null: the newest), newest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function before(Db $db, int $me, int $convId, ?int $before, int $limit): array
    {
        return $db->all('SELECT ' . self::MSG . ' FROM chat_message m JOIN chat_conversation c ON c.id = m.conversation_id LEFT JOIN chat_file f ON f.message_id = m.id '
            . 'WHERE m.conversation_id = ? AND m.msg_no < ? AND ' . self::VIS . ' AND ' . ChatPolicy::keepSql('m.created_at') . ' ORDER BY m.msg_no DESC LIMIT ' . ($limit + 1),
            [$convId, $before ?? 4294967295, $me, $me]);
    }

    /**
     * A message $me may see, by its public id (deleted ones too: an edit of one is refused in words), with its conversation's kind and pair.
     *
     * @return array<string, mixed>|null
     */
    public static function message(Db $db, int $me, string $pub): ?array
    {
        if (preg_match('/^[0-9a-f]{32}$/D', $pub) !== 1) {
            return null;
        }
        return $db->one('SELECT ' . self::MSG . ', c.kind AS c_kind, c.user_lo AS c_lo, c.user_hi AS c_hi FROM chat_message m JOIN chat_conversation c ON c.id = m.conversation_id '
            . 'LEFT JOIN chat_file f ON f.message_id = m.id WHERE m.pub = ? AND ' . self::VIS . ' AND ' . ChatPolicy::keepSql('m.created_at'), [$pub, $me, $me]);
    }

    /**
     * My own message sent with page key $key (a send repeated, or one whose answer was lost): ONLY what tells a repeat (its public id, its
     * fingerprint and whether it is still within the 12 months), never its content (the final review's M12: the content is read with
     * message(), which keeps the 12-month rule).
     *
     * @return array{pub: string, request_fp: string, live: bool}|null
     */
    public static function keyed(Db $db, int $me, string $key): ?array
    {
        $r = $db->one('SELECT m.pub, m.request_fp, (' . ChatPolicy::keepSql('m.created_at') . ') AS live_ FROM chat_message m '
            . 'JOIN chat_conversation c ON c.id = m.conversation_id WHERE m.sender_id = ? AND m.client_key = ? AND ' . self::VIS, [$me, $key, $me, $me]);
        return $r === null ? null : ['pub' => (string) $r['pub'], 'request_fp' => (string) $r['request_fp'], 'live' => (int) $r['live_'] === 1];
    }

    /**
     * A file $me may open, by its token: reached through its message and that message's conversation; not deleted; under 12 months.
     *
     * @return array{stored_as: string, thumb_as: ?string, name: string, mime: string, kind: string, size: int, sha256: string, thumb_bytes: ?int, thumb_sha256: ?string}|null
     */
    public static function file(Db $db, int $me, string $token): ?array
    {
        if (preg_match('/^[0-9a-f]{32}$/D', $token) !== 1) {
            return null;
        }
        $r = $db->one('SELECT f.stored_as, f.thumb_as, f.name, f.mime, f.kind, f.size_bytes, f.sha256, f.thumb_bytes, f.thumb_sha256 FROM chat_file f '
            . 'JOIN chat_message m ON m.id = f.message_id JOIN chat_conversation c ON c.id = m.conversation_id '
            . 'WHERE f.token = ? AND m.deleted_at IS NULL AND ' . self::VIS . ' AND ' . ChatPolicy::keepSql('m.created_at'), [$token, $me, $me]);
        if ($r === null) {
            return null;
        }
        return ['stored_as' => (string) $r['stored_as'], 'thumb_as' => $r['thumb_as'] === null ? null : (string) $r['thumb_as'], 'name' => (string) $r['name'],
            'mime' => (string) $r['mime'], 'kind' => (string) $r['kind'], 'size' => (int) $r['size_bytes'], 'sha256' => (string) $r['sha256'],
            'thumb_bytes' => $r['thumb_bytes'] === null ? null : (int) $r['thumb_bytes'], 'thumb_sha256' => $r['thumb_sha256'] === null ? null : (string) $r['thumb_sha256']];
    }

    /** @param array<string, mixed> $r @return array{id: int, kind: string, user_lo: ?int, user_hi: ?int, seq: int, last_no: int} */
    private static function conv(array $r): array
    {
        return ['id' => (int) $r['id'], 'kind' => (string) $r['kind'], 'user_lo' => $r['user_lo'] === null ? null : (int) $r['user_lo'],
            'user_hi' => $r['user_hi'] === null ? null : (int) $r['user_hi'], 'seq' => (int) $r['seq'], 'last_no' => (int) $r['last_no']];
    }
}
