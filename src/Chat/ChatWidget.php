<?php

declare(strict_types=1);

namespace CW\Chat;

use CW\Auth\StaffIdentity;
use CW\Db;

/**
 * What the layout needs to draw the chat bubble (PLAN 4.1; Ui\Context::frame): null (nothing drawn) unless a person is signed in (not in the
 * forced password change: the caller), chat.mode is on and the person is a chat person. ONE statement per page: the six settings and the
 * person's own row, both by primary key. The page then gets the chat's addresses, the paces, the reader's staff id, the link prefixes this
 * reader may open, the longest text and file, and the rhythm numbers (the script holds no number of its own: LV21).
 */
final class ChatWidget
{
    /** @return array<string, mixed>|null */
    /** @param int $idleSeconds the person's session idle limit: the page's privacy time (no good poll for that long: it wipes itself, H7), at
     *  most ChatPolicy::PRIVACY_MAX_MS (a browser fires a longer timer at once) */
    public static function frame(Db $db, StaffIdentity $who, int $idleSeconds = 1800): ?array
    {
        $r = $db->one('SELECT (SELECT JSON_OBJECTAGG(s.setting_key, CAST(s.value_json AS CHAR)) FROM app_setting s WHERE s.setting_key IN (?, ?, ?, ?, ?, ?)) AS s, '
            . ChatPeople::sql() . ' AS ok FROM staff_user u WHERE u.id = ?', [...array_keys(ChatPolicy::SETTINGS), $who->id]);
        if ($r === null || (int) $r['ok'] !== 1) {
            return null;
        }
        $stored = is_string($r['s']) ? json_decode($r['s'], true) : null;
        $s = ChatPolicy::settingsFrom(is_array($stored) ? array_map('strval', $stored) : []);
        if ($s['mode'] !== 'on') {
            return null;
        }
        return ['me' => $who->id, 'pace' => ChatPoll::pace($s), 'max_chars' => $s['max_chars'], 'max_bytes' => ChatPolicy::MAX_FILE_BYTES,
            'prefixes' => ChatLinks::prefixes($who), 'edit_s' => ChatPolicy::EDIT_MINUTES * 60, 'idle_ms' => ChatPolicy::IDLE_MS,
            'active_ms' => ChatPolicy::ACTIVE_SECONDS * 1000, 'max_ms' => ChatPolicy::BACKOFF_SECONDS * 1000, 'slow_ms' => ChatPolicy::SLOW_MS,
            'jitter_ms' => ChatPolicy::JITTER_MS, 'today' => ChatView::today(), 'privacy_ms' => min(max(60, $idleSeconds) * 1000, ChatPolicy::PRIVACY_MAX_MS)];
    }
}
