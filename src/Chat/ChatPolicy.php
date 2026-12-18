<?php

declare(strict_types=1);

namespace CW\Chat;

use CW\Db;
use CW\Ui\UiRequest;

/**
 * The staff chat's fixed rules (CW-1271, 0105; docs/decisions.md CH1-CH40) and its six settings.
 *
 * The owner's own choices are CONSTANTS, never settings (his answers of 16 Dec 2026; the plan review's H10): a message and its file are
 * deleted KEEP_MONTHS after they were sent, and a person may edit or delete their own message for EDIT_MINUTES after sending. Nobody can
 * change them on a screen; a change needs his word and a release. His two switches: Salman, who holds only the Profit "owner view" job, IS a
 * chat person (LIMITED_IN_CHAT, Q1 "Yes, include Salman"), and the words and files are stored plain (SEAL false, Q2 "No, keep plain").
 */
final class ChatPolicy
{
    /** The owner's 12 months (choice 5): a message and its file go this many months after they were sent; no read shows older content. */
    public const KEEP_MONTHS = 12;
    /** The owner's 10 minutes (choice 6): a person may edit or delete their own message this long after sending (the database's clock). */
    public const EDIT_MINUTES = 10;
    /** Q1 (owner 16 Dec 2026 11:15 UK, "Yes, include Salman"): a person holding a limited job (owner_view) is a chat person like anyone. */
    public const LIMITED_IN_CHAT = true;
    /**
     * CW-1279 (BW26; the Codex review of the bond plan, #20, R3-12): the jobs whose holders are NEVER chat people, whatever LIMITED_IN_CHAT says:
     * the bond keeper's login sees only the bond (the owner, 18 Dec 2026: "with the only things we wants to see"), so no messages or files.
     */
    public const NOT_IN_CHAT = ['bond_keeper'];
    /** Q2 (owner 16 Dec 2026 11:39 UK, "No, keep plain"): text, names and files are stored plain (files 0600 in the 0700 folder). */
    public const SEAL = false;

    /** Sends a minute per person (a stuck script stops here; never a person). */
    public const FLOOD_PER_MINUTE = 30;
    /** Chat uploads worked on at once on the whole server (a pool of named locks taken without waiting): more answer 503 "a moment". */
    public const UPLOADS_IN_FLIGHT = 2;
    /** Messages a conversation opens with, and each "Show earlier". */
    public const HISTORY_PAGE = 30;
    /** The most messages one poll brings (more: "more", and the next poll goes at once). */
    public const POLL_PAGE = 100;
    /** The largest file (the UI pool's upload_max_filesize). */
    public const MAX_FILE_BYTES = UiRequest::MAX_UPLOAD_BYTES;
    /** A photo's thumbnail: at most this many pixels a side; a photo above MAX_PIXELS gets none (decoding stays inside the worker's memory). */
    public const THUMB_PX = 480;
    public const MAX_PIXELS = 25_000_000;
    /** The disk keeps at least this much free after a chat file is stored. */
    public const FREE_FLOOR_BYTES = 2_147_483_648;
    /** A space reservation older than this (minutes) is a crashed upload's: housekeeping removes it, and the cap no longer counts it. */
    public const RESERVATION_MINUTES = 60;
    /** A `chat-` file or a `.part` with no row, older than this (hours), is an orphan the nightly sweep removes. */
    public const ORPHAN_HOURS = 24;
    /** The page's rhythm (printed in the page; the script holds no number): away after IDLE_MS without a key or the mouse; active=1 at most
     * once in ACTIVE_SECONDS and only after a real chat gesture; no answer or a slow one doubles the wait up to BACKOFF_SECONDS; JITTER_MS. */
    public const IDLE_MS = 120_000;
    public const ACTIVE_SECONDS = 60;
    public const BACKOFF_SECONDS = 30;
    public const SLOW_MS = 2000;
    public const JITTER_MS = 1000;
    /** The longest privacy time the page is given (ms): 2^31 - 1, the longest timer a browser keeps; a longer setTimeout fires AT ONCE (the
     * live fault of 16 Dec 2026: a 30-day session idle limit wiped every chat before its first poll). */
    public const PRIVACY_MAX_MS = 2_147_483_647;

    /** The settings (0105, Settings::RULES) => their defaults: off until the owner's word. */
    public const SETTINGS = ['chat.mode' => 'off', 'chat.max_chars' => 2000, 'chat.poll_seconds' => 15, 'chat.open_seconds' => 4,
        'chat.hidden_seconds' => 60, 'chat.files_max_mb' => 5000];
    /** The ranges of the number settings (Settings::RULES holds the same; a stored value outside reads as its default). */
    public const RANGES = ['chat.max_chars' => [200, 4000], 'chat.poll_seconds' => [5, 60], 'chat.open_seconds' => [2, 15], 'chat.hidden_seconds' => [15, 300],
        'chat.files_max_mb' => [100, 50000]];
    public const SETTINGS_SQL = "SELECT setting_key, CAST(value_json AS CHAR) AS v FROM app_setting WHERE setting_key IN (?, ?, ?, ?, ?, ?)";

    /**
     * The settings in force (one read by primary key). A row missing or outside its rule reads as its default, each on its own.
     *
     * @return array{mode: string, max_chars: int, poll: int, open: int, hidden: int, files_max_mb: int}
     */
    public static function settings(Db $db): array
    {
        $stored = [];
        foreach ($db->all(self::SETTINGS_SQL, array_keys(self::SETTINGS)) as $r) {
            $stored[(string) $r['setting_key']] = (string) $r['v'];
        }
        return self::settingsFrom($stored);
    }

    /**
     * @param array<string, string> $stored setting key => its stored JSON text
     * @return array{mode: string, max_chars: int, poll: int, open: int, hidden: int, files_max_mb: int}
     */
    public static function settingsFrom(array $stored): array
    {
        $mode = json_decode(trim($stored['chat.mode'] ?? ''), false, 2);
        $out = ['mode' => $mode === 'on' ? 'on' : 'off'];
        foreach (['max_chars' => 'chat.max_chars', 'poll' => 'chat.poll_seconds', 'open' => 'chat.open_seconds', 'hidden' => 'chat.hidden_seconds',
            'files_max_mb' => 'chat.files_max_mb'] as $k => $key) {
            $v = json_decode(trim($stored[$key] ?? ''), false, 2);
            [$min, $max] = self::RANGES[$key];
            $out[$k] = is_int($v) && $v >= $min && $v <= $max ? $v : (int) self::SETTINGS[$key];
        }
        /** @var array{mode: string, max_chars: int, poll: int, open: int, hidden: int, files_max_mb: int} */
        return $out;
    }

    /** The 12-month rule as SQL on a column (a whole number of months, never a parameter: the owner's constant). */
    public static function keepSql(string $column): string
    {
        return $column . ' > NOW(6) - INTERVAL ' . self::KEEP_MONTHS . ' MONTH';
    }

    /** The 10-minute rule as SQL on a column. */
    public static function editSql(string $column): string
    {
        return $column . ' > NOW(6) - INTERVAL ' . self::EDIT_MINUTES . ' MINUTE';
    }

    /**
     * The first $max non-empty pieces of a comma-separated field, each trimmed (the re-read's #6): read piece by piece, so a long field is never
     * split whole (no array of every piece, no copy of the rest); a piece longer than 64 bytes (no id or token is) is skipped unread.
     *
     * @return list<string>
     */
    public static function split(?string $raw, int $max): array
    {
        $out = [];
        if ($raw === null || $max < 1) {
            return $out;
        }
        $len = strlen($raw);
        $at = 0;
        while (count($out) < $max) {
            $comma = strpos($raw, ',', $at);
            $end = $comma === false ? $len : $comma;
            if ($end - $at <= 64) {
                $piece = trim(substr($raw, $at, $end - $at));
                if ($piece !== '') {
                    $out[] = $piece;
                }
            }
            if ($comma === false) {
                break;
            }
            $at = $comma + 1;
        }
        return $out;
    }

    /** A named lock's name, bound to this schema (the test slots share one MySQL server; lessons 27, 58). */
    public static function lockName(Db $db, string $what): string
    {
        return 'cw_chat_' . $what . ':' . substr((string) $db->value('SELECT DATABASE()'), 0, 40);
    }
}
