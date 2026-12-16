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
 *   not), not a placeholder account (an e-mail under .invalid, Staff\StaffAdmin::isPlaceholder) and, while ChatPolicy::LIMITED_IN_CHAT is
 *   false, holding no limited job (owner_view). The owner said yes to Salman (Q1): LIMITED_IN_CHAT is true.
 *
 * A person who stops being one keeps their rows: their private chats show read-only to the other person, their messages keep their name.
 */
final class ChatPeople
{
    /** The rule on staff_user aliased $u (no parameter). */
    public static function sql(string $u = 'u'): string
    {
        $limited = '';
        if (!ChatPolicy::LIMITED_IN_CHAT) {
            $limited = " AND NOT EXISTS (SELECT 1 FROM staff_role lr WHERE lr.staff_user_id = {$u}.id AND lr.revoked_at IS NULL AND lr.role IN ('"
                . implode("', '", Permissions::LIMITED) . "'))";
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
     * The people a person may see in the chat: every chat person, plus anyone no longer one with whom $me has a private chat (shown last,
     * marked off), each with the label everyone sees: the display name, and "Name (username)" where two shown share a name (M11).
     *
     * @return list<array{id: int, name: string, on: bool}>
     */
    public static function listFor(Db $db, int $me): array
    {
        $rows = $db->all('SELECT u.id, u.display_name, u.username, ' . self::sql() . ' AS on_ FROM staff_user u WHERE ' . self::sql()
            . ' OR u.id IN (SELECT IF(c.user_lo = ?, c.user_hi, c.user_lo) FROM chat_conversation c WHERE c.kind = \'private\' AND (c.user_lo = ? OR c.user_hi = ?))',
            [$me, $me, $me]);
        $names = [];
        foreach ($rows as $r) {
            $k = mb_strtolower(trim((string) $r['display_name']));
            $names[$k] = ($names[$k] ?? 0) + 1;
        }
        $out = [];
        $labels = [];
        foreach ($rows as $r) {
            $name = trim((string) $r['display_name']);
            // the username is the e-mail address on most accounts (StaffAdmin::create): only its part before the @ is shown (CH39)
            $user = (string) $r['username'];
            $short = str_contains($user, '@') ? (string) strstr($user, '@', true) : $user;
            $label = ($names[mb_strtolower($name)] ?? 0) > 1 ? $name . ' (' . $short . ')' : $name;
            $labels[mb_strtolower($label)] = ($labels[mb_strtolower($label)] ?? 0) + 1;
            $out[] = ['id' => (int) $r['id'], 'name' => $label, 'on' => (int) $r['on_'] === 1, 'user' => $user];
        }
        foreach ($out as $i => $p) {
            if ($labels[mb_strtolower($p['name'])] > 1) {
                $out[$i]['name'] = trim((string) preg_replace('/ \([^()]*\)$/', '', $p['name'])) . ' (' . $p['user'] . ')'; // still two: the whole username
            }
            unset($out[$i]['user']);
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
