<?php

declare(strict_types=1);

namespace CW\Chat;

/**
 * One message as a page receives it (PLAN 4.2, 4.7): names and numbers, no words (the page holds the words, Words::CHAT). The page sees a
 * message by its random pub, never a row id; a file by its random token; the time in UK time.
 *
 *   p pub, n number, r revision, by sender's staff id, mine 1 when mine, t text ('' once deleted), d 1 deleted, e 1 edited, at "14:02",
 *   day "2026-12-16" (UK), s seconds left of the 10 minutes (mine, not deleted; counted down by the page from the answer's arrival),
 *   m 1 when it mentions the reader, f the file: k token, n name, kind photo|file, x suffix (pdf, xlsx ...), z bytes, th 1 with a thumbnail.
 */
final class ChatView
{
    /** @param array<string, mixed> $r ChatAccess's message row @return array<string, mixed> */
    public static function message(array $r, int $me): array
    {
        $mine = (int) $r['sender_id'] === $me;
        $deleted = $r['deleted_at'] !== null;
        $at = self::uk((string) $r['created_at']);
        $mentions = is_string($r['mentions'] ?? null) ? json_decode((string) $r['mentions'], true) : null;
        $out = ['p' => (string) $r['pub'], 'n' => (int) $r['msg_no'], 'r' => (int) $r['rev'], 'by' => (int) $r['sender_id'], 'mine' => $mine ? 1 : 0,
            't' => $deleted ? '' : (string) $r['body'], 'd' => $deleted ? 1 : 0, 'e' => $r['edited_at'] !== null && !$deleted ? 1 : 0,
            'at' => $at->format('H:i'), 'day' => $at->format('Y-m-d'), 's' => $mine && !$deleted ? (int) $r['edit_s'] : 0,
            'm' => is_array($mentions) && in_array($me, array_map('intval', $mentions), true) ? 1 : 0];
        if (!$deleted && ($r['f_token'] ?? null) !== null) {
            $mime = (string) $r['f_mime'];
            $out['f'] = ['k' => (string) $r['f_token'], 'n' => (string) $r['f_name'], 'kind' => (string) $r['f_kind'],
                'x' => ChatFiles::TYPES[$mime]['ext'] ?? 'bin', 'z' => (int) $r['f_size'], 'th' => (int) $r['f_thumb'] === 1 ? 1 : 0];
        }
        return $out;
    }

    /** A database time (UTC) in UK time. */
    public static function uk(string $db): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($db, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Europe/London'));
    }

    /** Today in the UK (the page shows a message's day only when it is not today). */
    public static function today(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('Europe/London')))->format('Y-m-d');
    }
}
