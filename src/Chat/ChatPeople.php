<?php

declare(strict_types=1);

namespace CW\Chat;

use CW\Auth\Permissions;
use CW\Db;

/**
 * Who is a chat person (PLAN 3.6; the plan review's H6, M18): ONE rule, used by the people list, the @ picker, both polls, the send
 * (inside its transaction, for the caller, the other person and the people mentioned) and the counters:
 *
 *   switched on (is_active = 1), signed in with their own code at least once (totp_state 'own': an account still in sign-up or reset is
 *   not), not a placeholder account (an e-mail under .invalid, Staff\StaffAdmin::isPlaceholder), never holding a job of ChatPolicy::NOT_IN_CHAT
 *   (the bond keeper's, CW-1279) and, while ChatPolicy::LIMITED_IN_CHAT is false, holding no limited job. The owner said yes to Salman (Q1):
 *   LIMITED_IN_CHAT is true.
 *
 * A person who stops being one keeps their rows: their private chats show read-only to the other person, their messages keep their name.
 */
final class ChatPeople
{
    /** The rule on staff_user aliased $u (no parameter). */
    public static function sql(string $u = 'u'): string
    {
        // the jobs never in the chat (the bond keeper's: CW-1279, BW26), and every limited job while LIMITED_IN_CHAT is false
        $out = array_values(array_unique([...ChatPolicy::NOT_IN_CHAT, ...(ChatPolicy::LIMITED_IN_CHAT ? [] : Permissions::LIMITED)]));
        $limited = '';
        if ($out !== []) {
            $limited = " AND NOT EXISTS (SELECT 1 FROM staff_role lr WHERE lr.staff_user_id = {$u}.id AND lr.revoked_at IS NULL AND lr.role IN ('"
                . implode("', '", $out) . "'))";
        }
        return "({$u}.is_active = 1 AND {$u}.totp_state = 'own' AND NOT ({$u}.email IS NOT NULL AND TRIM({$u}.email) LIKE '%.invalid'){$limited})";
    }

    /** Whether staff id $id is a chat person now (a read of the latest committed row: inside a transaction, at that moment). */
    public static function is(Db $db, int $id): bool
    {
        return $id > 0 && $db->value('SELECT 1 FROM staff_user u WHERE u.id = ? AND ' . self::sql(), [$id]) !== null;
    }

    /**
     * Which of $ids are chat persons now (one read).
     *
     * @param list<int> $ids
     * @return list<int> sorted
     */
    public static function which(Db $db, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
        if ($ids === []) {
            return [];
        }
        $in = implode(', ', array_fill(0, count($ids), '?'));
        $out = array_map('intval', $db->column("SELECT u.id FROM staff_user u WHERE u.id IN ({$in}) AND " . self::sql() . ' ORDER BY u.id', $ids));
        return $out;
    }

    /** Every chat person's id, sorted (the team room's people). @return list<int> */
    public static function all(Db $db): array
    {
        return array_map('intval', $db->column('SELECT u.id FROM staff_user u WHERE ' . self::sql() . ' ORDER BY u.id'));
    }

    /**
     * Every person's label, the SAME for every reader (the final review's M11: never worked out from a reader's own private chats, which would
     * tell who chats with whom): the display name, and "Name (part of the username before the @)" where two accounts of any state share the
     * name; the whole username where those still clash (CH39). One read of the staff list (a few dozen rows).
     *
     * @return array<int, string> staff id => label
     */
    public static function labels(Db $db): array
    {
        $rows = $db->all('SELECT id, display_name, username FROM staff_user ORDER BY id');
        $names = [];
        foreach ($rows as $r) {
            $k = mb_strtolower(trim((string) $r['display_name']));
            $names[$k] = ($names[$k] ?? 0) + 1;
        }
        $out = [];
        $count = [];
        $users = [];
        foreach ($rows as $r) {
            $name = trim((string) $r['display_name']);
            $user = (string) $r['username'];
            $short = str_contains($user, '@') ? (string) strstr($user, '@', true) : $user;
            $label = ($names[mb_strtolower($name)] ?? 0) > 1 ? $name . ' (' . $short . ')' : $name;
            $out[(int) $r['id']] = $label;
            $users[(int) $r['id']] = [$name, $user];
            $count[mb_strtolower($label)] = ($count[mb_strtolower($label)] ?? 0) + 1;
        }
        foreach ($out as $id => $label) {
            if ($count[mb_strtolower($label)] > 1) {
                $out[$id] = $users[$id][0] . ' (' . $users[$id][1] . ')'; // still two: the whole username
            }
        }
        return $out;
    }

    /**
     * The people a person may see in the chat: every chat person, plus anyone no longer one with whom $me has a private chat (shown last,
     * marked off), each with the label everyone sees (labels()).
     *
     * @return list<array{id: int, name: string, on: bool}>
     */
    public static function listFor(Db $db, int $me): array
    {
        $rows = $db->all('SELECT u.id, ' . self::sql() . ' AS on_ FROM staff_user u WHERE ' . self::sql()
            . ' OR u.id IN (SELECT IF(c.user_lo = ?, c.user_hi, c.user_lo) FROM chat_conversation c WHERE c.kind = \'private\' AND (c.user_lo = ? OR c.user_hi = ?))',
            [$me, $me, $me]);
        $labels = self::labels($db);
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['id' => (int) $r['id'], 'name' => $labels[(int) $r['id']] ?? '', 'on' => (int) $r['on_'] === 1];
        }
        usort($out, static fn (array $a, array $b): int => [$a['on'] ? 0 : 1, mb_strtolower($a['name']), $a['id']] <=> [$b['on'] ? 0 : 1, mb_strtolower($b['name']), $b['id']]);
        return $out;
    }

    /** The label of one person as listFor() gives it (for a mention's "@label" check). @param list<array{id: int, name: string, on: bool}> $people */
    public static function label(array $people, int $id): ?string
    {
        foreach ($people as $p) {
            if ($p['id'] === $id) {
                return $p['name'];
            }
        }
        return null;
    }
}
