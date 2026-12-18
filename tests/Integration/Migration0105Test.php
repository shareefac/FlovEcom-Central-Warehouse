<?php

declare(strict_types=1);

namespace CW\Tests\Integration;

use CW\Db;
use CW\Schema\Grants;
use CW\Schema\SqlSplitter;
use CW\Tests\Support\IntegrationTestCase;
use CW\Tests\Support\MigrationFixture;

/**
 * 0105 (CW-1271, the staff chat; PLAN section 1, 1.1, 1.2, 7.3 Migration0105Test): seven new tables (the download tickets of H5 too), their checks, the team room, six settings
 * each with its baseline; nothing existing altered; a second run changes nothing; the release before's own statements still run on the new
 * schema; the app login gets select, insert, update, delete on the six (none is append-only or never-deleted).
 */
final class Migration0105Test extends IntegrationTestCase
{
    private const FILE = '0105_staff_chat.sql';
    private const TABLES = ['chat_conversation', 'chat_file', 'chat_file_gone', 'chat_message', 'chat_read', 'chat_ticket', 'chat_upload'];

    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            MigrationFixture::drop('m105', $this->dir);
        }
    }

    /** @return array<string, mixed> */
    private static function state(Db $db): array
    {
        return [
            'cols' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', column_name, ':', column_type, ':', is_nullable) "
                . 'FROM information_schema.columns WHERE table_schema = DATABASE() ORDER BY 1')),
            'tables' => array_map('strval', $db->column('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY 1')),
            'checks' => array_map('strval', $db->column("SELECT CONCAT(constraint_name, ':', check_clause) FROM information_schema.check_constraints "
                . 'WHERE constraint_schema = DATABASE() ORDER BY 1')),
            'settings' => array_map('strval', $db->column("SELECT CONCAT(setting_key, '=', CAST(value_json AS CHAR)) FROM app_setting ORDER BY 1")),
            'baselines' => (int) $db->value("SELECT COUNT(*) FROM config_change WHERE subject_type = 'setting'"),
            'team' => (int) $db->value('SELECT COUNT(*) FROM chat_conversation WHERE team_one = 1'),
        ];
    }

    public function testSixTablesTheTeamRoomSixSettingsNothingElseAndItRunsAgainCleanly(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . self::FILE);
        $code = (string) preg_replace('/^--.*$/m', '', $sql);
        self::assertDoesNotMatchRegularExpression('/\bALTER\s+TABLE\b|\bDROP\b|\bDELETE\s+FROM\b|\bUPDATE\s+\w+\s+SET\b/i', $code, 'nothing existing altered, dropped or deleted');
        self::assertSame(7, preg_match_all('/CREATE TABLE IF NOT EXISTS chat_/', $code), 'seven tables (the download tickets: H5)');
        self::assertStringContainsString('HOW IT IS APPLIED', $sql);
        self::assertStringContainsString('WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND', $sql);
        $files = array_map('basename', glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: []);
        sort($files, SORT_STRING);
        $at = array_search(self::FILE, $files, true);
        self::assertIsInt($at);
        self::assertSame('0104_replacement_info.sql', $files[$at - 1], 'on top of live 0c3b36dd\'s 0104');
        // (it was the last migration until CW-1278's 0106 came on top of it, 18 Dec 2026: no longer held here)
        foreach (self::TABLES as $t) {
            self::assertSame(Grants::FULL, Grants::desired($t), "{$t}: select, insert, update, delete");
        }

        /** @var Db $db */
        [$db, $this->dir] = MigrationFixture::upTo('m105', $files[$at - 1]);
        $user = $db->insert("INSERT INTO staff_user (username, display_name, email, password_hash) VALUES ('m105', 'M105', 'm105@test.example', 'x')");
        $before = $db->column("SELECT CONCAT(table_name, '.', column_name, ':', column_type) FROM information_schema.columns WHERE table_schema = DATABASE() ORDER BY 1");
        $settingsBefore = (int) $db->value('SELECT COUNT(*) FROM app_setting');
        self::assertSame([self::FILE], MigrationFixture::migrateRest($db, $this->dir, self::FILE));
        $after = self::state($db);
        self::assertSame(self::TABLES, array_values(array_filter($after['tables'], static fn (string $t): bool => str_starts_with($t, 'chat_'))));
        self::assertSame($before, array_values(array_filter($db->column("SELECT CONCAT(table_name, '.', column_name, ':', column_type) FROM information_schema.columns "
            . 'WHERE table_schema = DATABASE() ORDER BY 1'), static fn (string $c): bool => !str_starts_with($c, 'chat_'))), 'no existing column changed');
        self::assertSame(1, $after['team'], 'the team room');
        self::assertSame($settingsBefore + 6, count($after['settings']));
        foreach (['chat.mode="off"', 'chat.max_chars=2000', 'chat.poll_seconds=15', 'chat.open_seconds=4', 'chat.hidden_seconds=60', 'chat.files_max_mb=5000'] as $s) {
            self::assertContains($s, $after['settings']);
        }
        self::assertSame(6, (int) $db->value("SELECT COUNT(*) FROM config_change WHERE subject_type = 'setting' AND subject_key LIKE 'chat.%' AND action = 'baseline'"));
        self::assertSame(0, (int) $db->value("SELECT COUNT(*) FROM app_setting WHERE setting_key REGEXP '^chat[.](keep|edit|retention)'"), 'the owner\'s 12 months and 10 minutes are no setting');
        // again, statement by statement: nothing more
        foreach (SqlSplitter::split($sql) as $st) {
            $db->pdo()->exec($st);
        }
        self::assertSame($after, self::state($db));
        // the checks (M4, H7, H8): one team room; a private pair low < high, both set; ids are random hex; a deleted message holds no text
        self::assertSame(1062, self::mysqlError(static fn () => $db->exec("INSERT INTO chat_conversation (kind) VALUES ('team')")), 'one team room');
        $other = $db->insert("INSERT INTO staff_user (username, display_name, email, password_hash) VALUES ('m105b', 'M105b', 'm105b@test.example', 'x')");
        [$lo, $hi] = [min($user, $other), max($user, $other)];
        self::assertSame(3819, self::mysqlError(static fn () => $db->exec("INSERT INTO chat_conversation (kind, user_lo, user_hi) VALUES ('private', ?, ?)", [$hi, $lo])), 'low < high');
        self::assertSame(3819, self::mysqlError(static fn () => $db->exec("INSERT INTO chat_conversation (kind, user_lo) VALUES ('private', ?)", [$lo])), 'both set');
        self::assertSame(3819, self::mysqlError(static fn () => $db->exec("INSERT INTO chat_conversation (kind, user_lo, user_hi) VALUES ('team', ?, ?)", [$lo, $hi])));
        $conv = $db->insert("INSERT INTO chat_conversation (kind, user_lo, user_hi) VALUES ('private', ?, ?)", [$lo, $hi]);
        self::assertSame(1062, self::mysqlError(static fn () => $db->exec("INSERT INTO chat_conversation (kind, user_lo, user_hi) VALUES ('private', ?, ?)", [$lo, $hi])), 'one chat a pair');
        $msg = static fn (string $pub, string $key, string $body = 'x', ?string $deleted = null): int => $db->insert('INSERT INTO chat_message (pub, conversation_id, msg_no, rev, sender_id, '
            . 'client_key, request_fp, body, deleted_at) VALUES (?, ?, 1, 1, ?, ?, ?, ?, ?)', [$pub, $conv, $lo, $key, str_repeat("\0", 32), $body, $deleted]);
        self::assertSame(3819, self::mysqlError(static fn () => $msg('NOT-HEX', str_repeat('a', 32))));
        self::assertSame(3819, self::mysqlError(static fn () => $msg(str_repeat('a', 32), str_repeat('b', 32), 'text', '2026-12-16 10:00:00')), 'a deleted message holds no text');
        $m = $msg(str_repeat('a', 32), str_repeat('b', 32));
        self::assertSame(3819, self::mysqlError(static fn () => $db->exec('INSERT INTO chat_file (message_id, token, stored_as, name, mime, kind, size_bytes, sha256) VALUES '
            . "(?, ?, '../etc/passwd', 'n', 'application/pdf', 'file', 1, ?)", [$m, str_repeat('c', 32), str_repeat("\0", 32)])), 'names on disk: chat-<32 hex> only');
        self::assertSame(3819, self::mysqlError(static fn () => $db->exec("INSERT INTO chat_file_gone (stored_as) VALUES ('notes.txt')")));
        self::assertContains('chat_file_gone.bytes:bigint unsigned:NO', $after['cols'], 'a file waiting to be unlinked still counts against the cap (M16)');
        self::assertSame(3819, self::mysqlError(static fn () => $db->exec("INSERT INTO chat_ticket (ticket_hash, staff_user_id, file_token, thumb, expires_at) VALUES (?, ?, 'NOTHEX', 0, NOW(6))",
            [str_repeat("\0", 32), $lo])), 'a ticket names a file by its token only');
        // the file goes with its message
        $db->exec('INSERT INTO chat_file (message_id, token, stored_as, name, mime, kind, size_bytes, sha256) VALUES (?, ?, ?, \'n\', \'application/pdf\', \'file\', 1, ?)',
            [$m, str_repeat('c', 32), 'chat-' . str_repeat('d', 32), str_repeat("\0", 32)]);
        $db->exec('DELETE FROM chat_message WHERE id = ?', [$m]);
        self::assertSame(0, (int) $db->value('SELECT COUNT(*) FROM chat_file'));
        // the release before (0c3b36dd) writes none of these tables; its statements on the shared tables still run (the settings it reads by key)
        self::assertSame('"off"', (string) $db->value("SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = 'live.mode'"));
    }
}
