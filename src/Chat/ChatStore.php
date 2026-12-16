<?php

declare(strict_types=1);

namespace CW\Chat;

use CW\CwException;
use CW\Db;

/**
 * The chat's writes (PLAN 1.3-1.6, 2.2-2.4): a send, an edit, a delete, a read marker. Each runs in one transaction that locks the
 * conversation's row first (one lock order everywhere: the conversation, then the message, then the read rows in staff id order), so one
 * conversation's numbers and revisions are given in commit order and a poll that asks "revision after my cursor" never skips a late commit
 * (lesson 41). No audit row is ever written for a chat action (audit_log is kept 7 years and searched by other jobs: F3), and no FormOnce
 * key (it keeps the whole answer for 30 days: F2): one effect per send is the page's key with the keyed fingerprint of what was sent.
 */
final class ChatStore
{
    /** @param string $fpKey the chat's own key for request fingerprints (Ui\Context::chatKey: derived from ui_secret_key, never the key itself) */
    public function __construct(private readonly Db $db, #[\SensitiveParameter] private readonly string $fpKey)
    {
    }

    /**
     * The text as stored (PLAN 2.4): valid UTF-8 (else 400 chat_text_bad), control characters out except new line and tab, the bidi
     * overrides and isolates out (U+202A-202E, U+2066-2069; I36), Windows line ends made plain, trimmed; at most $max characters (400
     * chat_text_long). ZWJ stays (an emoji family).
     */
    public static function clean(string $text, int $max): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw ChatErrors::refuse('chat_text_bad', 400);
        }
        $text = str_replace("\r\n", "\n", $text);
        $text = (string) preg_replace('/[\x{0000}-\x{0008}\x{000B}-\x{001F}\x{007F}-\x{009F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text);
        $text = trim($text);
        if (mb_strlen($text, 'UTF-8') > $max) {
            throw ChatErrors::refuse('chat_text_long', 400);
        }
        return $text;
    }

    /** The page's key for one message: 32 hex (crypto.getRandomValues). */
    public static function key(?string $k): ?string
    {
        return $k !== null && preg_match('/^[0-9a-f]{32}$/D', $k) === 1 ? $k : null;
    }

    /** The keyed fingerprint of what a send asks for (PLAN 2.2, M5): the conversation, the cleaned text, the sha256 of the file as uploaded. */
    public function fingerprint(string $c, string $text, ?string $fileSha): string
    {
        return hash_hmac('sha256', "chat-send\0" . $c . "\0" . $text . "\0" . ($fileSha === null ? '-' : bin2hex($fileSha)), $this->fpKey, true);
    }

    /**
     * Mention ids as sent ("3,7", or a list), kept only when that person is a chat person now ($eligible) and the text still holds
     * "@<their label>" (PLAN 4.10, M11; labels from ChatPeople::labels, the same for every reader). Private chats mention nobody.
     *
     * @param string|list<int>|null $sent
     * @param array<int, string> $labels
     * @param list<int> $eligible
     * @return list<int> sorted
     */
    public static function mentions(string|array|null $sent, string $text, array $labels, array $eligible, int $me): array
    {
        $out = [];
        foreach (self::ids($sent) as $id) {
            if ($id !== $me && in_array($id, $eligible, true) && isset($labels[$id]) && $labels[$id] !== ''
                && mb_stripos($text, '@' . $labels[$id], 0, 'UTF-8') !== false) {
                $out[] = $id;
            }
        }
        sort($out);
        return array_slice(array_values(array_unique($out)), 0, 20);
    }

    /** Staff ids as sent ("3,7") or given, each once, at most 20. @param string|list<int>|null $sent @return list<int> */
    public static function ids(string|array|null $sent): array
    {
        $out = [];
        foreach (is_array($sent) ? $sent : explode(',', (string) $sent) as $raw) {
            $raw = trim((string) $raw);
            if (preg_match('/^[1-9][0-9]{0,9}$/D', $raw) === 1 && !in_array((int) $raw, $out, true)) {
                $out[] = (int) $raw;
            }
        }
        return array_slice($out, 0, 20);
    }

    /** Whether $me has sent the minute's most already (read before any file work; the send checks again under the sender's lock: M17). */
    public static function flooded(Db $db, int $me): bool
    {
        return (int) $db->value('SELECT COUNT(*) FROM chat_message WHERE sender_id = ? AND created_at > NOW(6) - INTERVAL 1 MINUTE', [$me]) >= ChatPolicy::FLOOD_PER_MINUTE;
    }

    /** The team room's id, made when missing (TestDb::clean empties it; F12). */
    public static function teamId(Db $db): int
    {
        $id = $db->value('SELECT id FROM chat_conversation WHERE team_one = 1');
        if ($id === null) {
            $db->exec("INSERT INTO chat_conversation (kind, created_at) VALUES ('team', NOW(6)) ON DUPLICATE KEY UPDATE kind = kind");
            $id = $db->value('SELECT id FROM chat_conversation WHERE team_one = 1');
        }
        return (int) $id;
    }

    /**
     * Sends one message (PLAN 1.3, 1.4, 2.2, 2.3): $file is a file already written to the folder (ChatFiles::put) with its reservation.
     *
     * @param array{name: string, sha256: string, bytes: int, thumb: ?array{name: string, sha256: string, bytes: int}, mime: string, kind: string,
     *              orig: string, reservation: int, token: string}|null $file the token made by the caller, so it can tell its own file from another
     * @param string|list<int>|null $mentionsSent the ids the page sent: filtered here, under the locks (M21)
     * @return array{id: int, pub: string, no: int, rev: int, conversation: int, token: ?string}
     */
    public function send(int $me, string $c, string $text, ?array $file, string $key, string|array|null $mentionsSent, string $fp): array
    {
        return $this->db->transaction(function (Db $db) use ($me, $c, $text, $file, $key, $mentionsSent, $fp): array {
            $other = null;
            if ($c === 'team') {
                $convId = self::teamId($db);
            } else {
                $pair = ChatAccess::pair($me, $c) ?? throw ChatErrors::refuse('chat_not_found', 404);
                $other = $pair[0] === $me ? $pair[1] : $pair[0];
                if ($db->value('SELECT 1 FROM staff_user WHERE id = ?', [$other]) === null) {
                    throw ChatErrors::refuse('chat_person_off', 409);
                }
                // the first private message by both people at once: one row (M4); its id whether made now or there already
                $db->exec("INSERT INTO chat_conversation (kind, user_lo, user_hi, created_at) VALUES ('private', ?, ?, NOW(6)) "
                    . 'ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)', [$pair[0], $pair[1]]);
                $convId = (int) $db->value('SELECT LAST_INSERT_ID()');
            }
            $db->one('SELECT id FROM chat_conversation WHERE id = ? FOR UPDATE', [$convId]);
            // The people this message names, locked in staff id order (one order for every send: no deadlock) and read again under the
            // locks (the final review's M21): the sender (whose lock also makes the minute's count exact across rooms: M17), the other
            // person of a private chat, the people mentioned. Switched off meanwhile: refused, or not mentioned.
            $candidates = $c === 'team' ? self::ids($mentionsSent) : [];
            $lock = array_values(array_unique(array_merge([$me], $other === null ? [] : [$other], $candidates)));
            sort($lock);
            $db->all('SELECT id FROM staff_user WHERE id IN (' . implode(', ', array_fill(0, count($lock), '?')) . ') ORDER BY id FOR UPDATE', $lock);
            $eligible = ChatPeople::which($db, $lock);
            if (!in_array($me, $eligible, true) || ($other !== null && !in_array($other, $eligible, true))) {
                throw ChatErrors::refuse('chat_person_off', 409);
            }
            if (self::flooded($db, $me)) {
                throw ChatErrors::refuse('chat_flood', 429);
            }
            $mentions = $candidates === [] ? [] : self::mentions($candidates, $text, ChatPeople::labels($db), $eligible, $me);
            $others = $other !== null ? [$other] : array_values(array_filter(ChatPeople::all($db), static fn (int $id): bool => $id !== $me));
            $db->exec('UPDATE chat_conversation SET seq = seq + 1, last_no = last_no + 1 WHERE id = ?', [$convId]);
            $at = (array) $db->one('SELECT seq, last_no FROM chat_conversation WHERE id = ?', [$convId]);
            $rev = (int) $at['seq'];
            $no = (int) $at['last_no'];
            $pub = bin2hex(random_bytes(16));
            $id = $db->insert('INSERT INTO chat_message (pub, conversation_id, msg_no, rev, sender_id, client_key, request_fp, body, mentions, created_at) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(6))',
                [$pub, $convId, $no, $rev, $me, $key, $fp, $text, $mentions === [] ? null : json_encode($mentions, JSON_THROW_ON_ERROR)]);
            $token = null;
            if ($file !== null) {
                $token = $file['token'];
                $thumb = $file['thumb'];
                $db->exec('INSERT INTO chat_file (message_id, token, stored_as, thumb_as, name, mime, kind, size_bytes, sha256, thumb_bytes, thumb_sha256, created_at) '
                    . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(6))', [$id, $token, $file['name'], $thumb['name'] ?? null, $file['orig'], $file['mime'], $file['kind'],
                        $file['bytes'], $file['sha256'], $thumb['bytes'] ?? null, $thumb['sha256'] ?? null]);
                $db->exec('DELETE FROM chat_upload WHERE id = ?', [$file['reservation']]);
            }
            // The read rows (1.4): +1 unread for every other chat person; the sound's counter only for a private message or a NEW mention; a
            // person CW sees for the first time starts just before this message (their enrolment, M9). Staff id order.
            sort($others);
            if ($others !== []) {
                $values = [];
                $params = [];
                foreach ($others as $o) {
                    $values[] = '(?, ?, ?, 1, ?, NOW(6))';
                    array_push($params, $o, $convId, $no - 1, $c !== 'team' || in_array($o, $mentions, true) ? 1 : 0);
                }
                $db->exec('INSERT INTO chat_read (staff_user_id, conversation_id, last_read_no, unread, notify_seq, updated_at) VALUES ' . implode(', ', $values)
                    . ' AS n ON DUPLICATE KEY UPDATE unread = chat_read.unread + 1, notify_seq = chat_read.notify_seq + n.notify_seq, updated_at = n.updated_at', $params);
            }
            $db->exec('INSERT INTO chat_read (staff_user_id, conversation_id, last_read_no, unread, notify_seq, updated_at) VALUES (?, ?, ?, 0, 0, NOW(6)) '
                . 'AS n ON DUPLICATE KEY UPDATE staff_user_id = chat_read.staff_user_id', [$me, $convId, $no]);
            return ['id' => $id, 'pub' => $pub, 'no' => $no, 'rev' => $rev, 'conversation' => $convId, 'token' => $token];
        });
    }

    /**
     * Changes the text of my own message within the 10 minutes (PLAN 1.5): the page sends the revision it shows ($rev); a second tab editing
     * the same message gets 409 chat_changed. An edit moves the revision, never the number, and never the sound's counter (M9).
     */
    public function edit(int $me, string $pub, int $rev, string $text, ?string $mentionsSent, int $max): int
    {
        $msg = ChatAccess::message($this->db, $me, $pub) ?? throw ChatErrors::refuse('chat_not_found', 404);
        $text = self::clean($text, $max);
        if ($text === '' && $msg['f_token'] === null) {
            throw ChatErrors::refuse('chat_empty', 400);
        }
        // the message's own mentions stay while their label is still in the text; an edit adds only the ids it sent itself (L24)
        $stored = is_string($msg['mentions'] ?? null) ? json_decode((string) $msg['mentions'], true) : [];
        $candidates = array_values(array_unique(array_merge(is_array($stored) ? array_map('intval', $stored) : [], self::ids($mentionsSent))));
        $mentions = $msg['c_kind'] === 'team' && $candidates !== []
            ? self::mentions($candidates, $text, ChatPeople::labels($this->db), ChatPeople::which($this->db, $candidates), $me) : [];
        return $this->change($me, $msg, $rev, static function (Db $db, int $id, int $newRev) use ($me, $rev, $text, $mentions): int {
            return $db->exec('UPDATE chat_message SET body = ?, mentions = ?, edited_at = NOW(6), rev = ? WHERE id = ? AND sender_id = ? AND rev = ? AND deleted_at IS NULL AND '
                . ChatPolicy::editSql('created_at'), [$text, $mentions === [] ? null : json_encode($mentions, JSON_THROW_ON_ERROR), $newRev, $id, $me, $rev]);
        });
    }

    /**
     * Deletes my own message within the 10 minutes (PLAN 1.6): the text and mentions emptied, "Message deleted" kept until the 12 months;
     * its file row goes and the file's names are queued (chat_file_gone) in the same transaction, unlinked after the commit. Each other
     * person who had not read it yet has one unread fewer.
     *
     * @return array{rev: int, names: list<string>}
     */
    public function delete(int $me, string $pub, int $rev): array
    {
        $msg = ChatAccess::message($this->db, $me, $pub) ?? throw ChatErrors::refuse('chat_not_found', 404);
        $names = [];
        $newRev = $this->change($me, $msg, $rev, static function (Db $db, int $id, int $newRev) use ($me, $rev, $msg, &$names): int {
            $n = $db->exec('UPDATE chat_message SET body = \'\', mentions = NULL, deleted_at = NOW(6), rev = ? WHERE id = ? AND sender_id = ? AND rev = ? AND deleted_at IS NULL AND '
                . ChatPolicy::editSql('created_at'), [$newRev, $id, $me, $rev]);
            if ($n !== 1) {
                return $n;
            }
            $f = $db->one('SELECT id, stored_as, thumb_as, size_bytes, thumb_bytes FROM chat_file WHERE message_id = ? FOR UPDATE', [$id]);
            if ($f !== null) {
                $sizes = [(string) $f['stored_as'] => (int) $f['size_bytes']] + ($f['thumb_as'] === null ? [] : [(string) $f['thumb_as'] => (int) $f['thumb_bytes']]);
                $names = array_keys($sizes);
                foreach ($sizes as $name => $bytes) {
                    // its bytes still count against the cap until it is unlinked (M16)
                    $db->exec('INSERT INTO chat_file_gone (stored_as, bytes, queued_at, tries) VALUES (?, ?, NOW(6), 0) ON DUPLICATE KEY UPDATE stored_as = stored_as',
                        [$name, $bytes]);
                }
                $db->exec('DELETE FROM chat_file WHERE id = ?', [(int) $f['id']]);
            }
            $db->exec('UPDATE chat_read SET unread = IF(unread > 0, unread - 1, 0), updated_at = NOW(6) WHERE conversation_id = ? AND staff_user_id <> ? AND last_read_no < ? '
                . 'ORDER BY staff_user_id', [(int) $msg['conversation_id'], $me, (int) $msg['msg_no']]);
            return $n;
        });
        return ['rev' => $newRev, 'names' => $names];
    }

    /**
     * The edit or the delete under the conversation's lock: the seq moves on, then $write (0 rows: the whole transaction rolls back, the seq
     * with it, and one read says why: not mine 409 chat_not_yours, deleted 409 chat_gone, changed since shown 409 chat_changed, past the 10
     * minutes 409 chat_edit_closed).
     *
     * @param array<string, mixed> $msg ChatAccess::message
     * @param \Closure(Db, int, int): int $write
     */
    private function change(int $me, array $msg, int $rev, \Closure $write): int
    {
        $id = (int) $msg['id'];
        $conv = (int) $msg['conversation_id'];
        try {
            return $this->db->transaction(function (Db $db) use ($id, $conv, $write): int {
                $db->one('SELECT id FROM chat_conversation WHERE id = ? FOR UPDATE', [$conv]);
                $db->exec('UPDATE chat_conversation SET seq = seq + 1 WHERE id = ?', [$conv]);
                $newRev = (int) $db->value('SELECT seq FROM chat_conversation WHERE id = ?', [$conv]);
                if ($write($db, $id, $newRev) !== 1) {
                    throw new CwException('chat_why', '', 409);
                }
                return $newRev;
            });
        } catch (CwException $e) {
            if ($e->errorCode !== 'chat_why') {
                throw $e;
            }
        }
        $now = $this->db->one('SELECT sender_id, rev, deleted_at, ' . ChatPolicy::editSql('created_at') . ' AS open_ FROM chat_message WHERE id = ?', [$id]);
        throw match (true) {
            $now === null => ChatErrors::refuse('chat_not_found', 404),
            (int) $now['sender_id'] !== $me => ChatErrors::refuse('chat_not_yours', 409),
            $now['deleted_at'] !== null => ChatErrors::refuse('chat_gone', 409),
            (int) $now['rev'] !== $rev => ChatErrors::refuse('chat_changed', 409),
            default => ChatErrors::refuse('chat_edit_closed', 409),
        };
    }

    /**
     * The read marker (PLAN 1.4, 4.9): the highest number shown in an open conversation; only up, never past the conversation's last
     * number; the unread counter then counted again exactly (one bounded count) under the conversation's shared lock, so a send at the same
     * moment is counted once.
     */
    public function read(int $me, int $convId, int $n): int
    {
        return $this->db->transaction(function (Db $db) use ($me, $convId, $n): int {
            $last = (int) $db->value('SELECT last_no FROM chat_conversation WHERE id = ? FOR SHARE', [$convId]);
            $n = max(0, min($n, $last));
            $db->exec('INSERT INTO chat_read (staff_user_id, conversation_id, last_read_no, unread, notify_seq, updated_at) VALUES (?, ?, ?, 0, 0, NOW(6)) '
                . 'AS n ON DUPLICATE KEY UPDATE last_read_no = GREATEST(chat_read.last_read_no, n.last_read_no), updated_at = n.updated_at', [$me, $convId, $n]);
            self::recount($db, $convId, $me);
            return (int) $db->value('SELECT unread FROM chat_read WHERE staff_user_id = ? AND conversation_id = ?', [$me, $convId]);
        });
    }

    /** The unread counters of a conversation counted again (one person, or everyone: the purge). */
    public static function recount(Db $db, int $convId, ?int $only = null): void
    {
        $db->exec('UPDATE chat_read r SET r.unread = (SELECT COUNT(*) FROM chat_message m WHERE m.conversation_id = r.conversation_id AND m.msg_no > r.last_read_no '
            . 'AND m.sender_id <> r.staff_user_id AND m.deleted_at IS NULL AND ' . ChatPolicy::keepSql('m.created_at') . ') WHERE r.conversation_id = ?'
            . ($only === null ? '' : ' AND r.staff_user_id = ?') . ' ORDER BY r.staff_user_id', $only === null ? [$convId] : [$convId, $only]);
    }

    /**
     * A person's first marker in the team room (PLAN 1.4, M9): when CW first sees them as a chat person, at the room's last number, nothing
     * unread, so earlier messages and mentions never count or sound.
     */
    public static function enrol(Db $db, int $me): void
    {
        $team = self::teamId($db);
        $db->exec('INSERT INTO chat_read (staff_user_id, conversation_id, last_read_no, unread, notify_seq, updated_at) '
            . 'SELECT ?, c.id, c.last_no, 0, 0, NOW(6) FROM chat_conversation c WHERE c.id = ? '
            . 'ON DUPLICATE KEY UPDATE staff_user_id = chat_read.staff_user_id', [$me, $team]);
    }
}
