<?php

declare(strict_types=1);

namespace CW\Chat;

use CW\Db;

/**
 * Download tickets (the final review of b3a581b7, H5): a file's own token is the same for both people of a chat and lives as long as the file,
 * so it is never an address (the web server's access log keeps every address with the client's address and browser). A page asks for a
 * ticket by a POST (the token in the body, passive, the session's token checked); the ticket is random, for that one person and that one file
 * (or its thumbnail), good for TTL_SECONDS and ONE download; only its sha256 is kept. Serving it checks the file again through ChatAccess (a
 * file deleted or expired since the ticket was given is gone). Tickets older than an hour go in the nightly clean-up.
 */
final class ChatTickets
{
    public const TTL_SECONDS = 60;
    /** The most files one ask may name (a conversation's page of photos). */
    public const MAX_PER_ASK = 40;

    /**
     * Tickets for the files $me may open among $tokens (a token not visible gets none, exactly as a made-up one).
     *
     * @param list<string> $tokens
     * @return array<string, string> token => ticket
     */
    public static function mint(Db $db, int $me, array $tokens, bool $thumb): array
    {
        $out = [];
        $rows = [];
        $params = [];
        foreach (array_slice(array_values(array_unique($tokens)), 0, self::MAX_PER_ASK) as $token) {
            $f = ChatAccess::file($db, $me, $token);
            if ($f === null || ($thumb && $f['thumb_as'] === null)) {
                continue;
            }
            $ticket = bin2hex(random_bytes(16));
            $out[$token] = $ticket;
            $rows[] = '(?, ?, ?, ?, NOW(6) + INTERVAL ' . self::TTL_SECONDS . ' SECOND, NOW(6))';
            array_push($params, hash('sha256', $ticket, true), $me, $token, $thumb ? 1 : 0);
        }
        if ($rows !== []) {
            $db->exec('INSERT INTO chat_ticket (ticket_hash, staff_user_id, file_token, thumb, expires_at, created_at) VALUES ' . implode(', ', $rows), $params);
        }
        return $out;
    }

    /**
     * Uses a ticket once: the file's token and whether it is the thumbnail, or null (no such ticket, another person's, used, past its time).
     *
     * @return array{token: string, thumb: bool}|null
     */
    public static function take(Db $db, int $me, string $ticket): ?array
    {
        if (preg_match('/^[0-9a-f]{32}$/D', $ticket) !== 1) {
            return null;
        }
        $hash = hash('sha256', $ticket, true);
        if ($db->exec('UPDATE chat_ticket SET used_at = NOW(6) WHERE ticket_hash = ? AND staff_user_id = ? AND used_at IS NULL AND expires_at > NOW(6)', [$hash, $me]) !== 1) {
            return null;
        }
        $r = $db->one('SELECT file_token, thumb FROM chat_ticket WHERE ticket_hash = ?', [$hash]);
        return $r === null ? null : ['token' => (string) $r['file_token'], 'thumb' => (int) $r['thumb'] === 1];
    }

    /**
     * The nightly clean-up: tickets older than an hour (used or not), in chunks of $chunk, the clean-up's clock looked at before each (the
     * re-read's #14: never one unbounded delete past the time limit).
     *
     * @param \Closure(): int $tick the monotonic clock (ns)
     */
    public static function purge(Db $db, int $chunk, \Closure $tick, int $deadline): int
    {
        $n = 0;
        $chunk = max(1, $chunk);
        while ($tick() < $deadline) {
            $gone = $db->exec('DELETE FROM chat_ticket WHERE created_at < NOW(6) - INTERVAL 1 HOUR ORDER BY created_at LIMIT ' . $chunk);
            $n += $gone;
            if ($gone < $chunk) {
                break;
            }
        }
        return $n;
    }
}
