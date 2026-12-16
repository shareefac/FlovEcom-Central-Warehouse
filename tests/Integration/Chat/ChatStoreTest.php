<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Chat;

use CW\Chat\ChatAccess;
use CW\Tests\Support\ChatTestCase;

/**
 * CW-1271 PLAN 7.3 (ChatStoreTest, ChatAccessSqlTest): one effect per send, the limits, the owner's 10 minutes on the database's clock, the
 * revision a page shows, a delete, switched-off people, sign-up / reset / placeholder accounts, a new person's marker, the counters, mentions.
 */
final class ChatStoreTest extends ChatTestCase
{
    public function testTheAccessSqlRunsOnMysqlWithMeBoundTwice(): void
    {
        $a = $this->person('viewer', 'Ann');
        $b = $this->person('viewer', 'Ben');
        $c = $this->person('viewer', 'Cat');
        $web = $this->in($a);
        $this->chatSend($web, 'p' . $b['id'], 'a to b');
        $this->chatSend($web, 'team', 'a to all');
        // the real fragment on MySQL with positional parameters: a binding error would fail here (H1, F13)
        self::assertSame(['p' . $b['id'], 'team'], self::names(ChatAccess::conversations(self::$db, $a['id']), $a['id']));
        self::assertSame(['p' . $a['id'], 'team'], self::names(ChatAccess::conversations(self::$db, $b['id']), $b['id']));
        self::assertSame(['team'], self::names(ChatAccess::conversations(self::$db, $c['id']), $c['id']));
        self::assertNull(ChatAccess::conversation(self::$db, $c['id'], 'p' . $b['id']), 'Cat\'s chat with Ben: none, never Ann\'s');
        self::assertNotNull(ChatAccess::conversation(self::$db, $b['id'], 'p' . $a['id']));
    }

    /** @param list<array<string, mixed>> $list @return list<string> */
    private static function names(array $list, int $me): array
    {
        $out = array_map(static fn (array $c): string => ChatAccess::nameOf($c, $me), $list);
        sort($out);
        return $out;
    }

    public function testOneEffectPerSendAndTheKeyIsBoundToWhatWasSent(): void
    {
        $a = $this->person('viewer', 'Ann');
        $b = $this->person('viewer', 'Ben');
        $web = $this->in($a);
        $key = bin2hex(random_bytes(16));
        $pdf = $this->tmpFile(self::pdfBytes());
        $one = $this->chatSend($web, 'p' . $b['id'], 'Once only', ['path' => $pdf, 'name' => 'x.pdf'], $key);
        $two = $this->chatSend($web, 'p' . $b['id'], 'Once only', ['path' => $pdf, 'name' => 'x.pdf'], $key);
        self::assertSame(200, $two['r']->status);
        self::assertSame($one['j']['msg']['p'], $two['j']['msg']['p'], 'a retry is the same message');
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM chat_message'));
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM chat_file'));
        self::assertCount(1, glob($this->chatDir . '/chat-*') ?: [], 'the retried file was not kept twice');
        foreach ([['p' . $b['id'], 'Other words', $pdf], ['team', 'Once only', $pdf], ['p' . $b['id'], 'Once only', null]] as [$c, $text, $file]) {
            $r = $this->chatSend($web, $c, $text, $file === null ? null : ['path' => $file, 'name' => 'x.pdf'], $key);
            self::assertSame([409, 'chat_key_reused'], [$r['r']->status, $r['j']['error'] ?? null], "{$c} {$text}");
        }
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM chat_message'));
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM chat_upload'), 'no reservation left behind');
    }

    public function testTheLimits(): void
    {
        $a = $this->person('viewer', 'Ann');
        $web = $this->in($a);
        self::chatSetting('chat.max_chars', '200');
        $long = $this->chatSend($web, 'team', str_repeat('x', 201));
        self::assertSame([400, 'chat_text_long'], [$long['r']->status, $long['j']['error']]);
        self::assertSame(200, $this->chatSend($web, 'team', str_repeat('é', 200))['r']->status);
        self::assertSame([400, 'chat_empty'], [($e = $this->chatSend($web, 'team', "  \n "))['r']->status, $e['j']['error']]);
        self::assertSame([400, 'chat_text_bad'], [($u = $this->chatSend($web, 'team', "bad \xC3\x28"))['r']->status, $u['j']['error']]);
        self::assertSame([400, 'chat_bad'], [($k = $this->chatSend($web, 'team', 'x', null, 'nothex'))['r']->status, $k['j']['error']]);
        self::assertSame([400, 'chat_bad'], [($c = $this->chatSend($web, 'room5', 'x'))['r']->status, $c['j']['error']]);
        self::assertSame([404, 'chat_not_found'], [($s = $this->chatSend($web, 'p' . $a['id'], 'x'))['r']->status, $s['j']['error']], 'a chat with myself is no chat');
        $big = $web->postMultipart('/ui/chat/send', ['csrf' => $this->chatToken($web), 'c' => 'team', 'k' => bin2hex(random_bytes(16)), 'text' => ''],
            ['file' => ['path' => '', 'name' => 'big.pdf', 'size' => 11_000_000, 'error' => UPLOAD_ERR_INI_SIZE]]);
        self::assertSame([413, 'chat_file_big'], [$big->status, self::json($big)['error']]);
        // the flood guard: 30 a minute
        self::$db->exec('DELETE FROM chat_message');
        for ($i = 0; $i < 30; $i++) {
            self::assertSame(200, $this->chatSend($web, 'team', "n {$i}")['r']->status);
        }
        $f = $this->chatSend($web, 'team', 'one more');
        self::assertSame([429, 'chat_flood'], [$f['r']->status, $f['j']['error']]);
    }

    public function testEditAndDeleteForTenMinutesByTheDatabasesClockWithTheRevisionShown(): void
    {
        $a = $this->person('viewer', 'Ann');
        $b = $this->person('viewer', 'Ben');
        $web = $this->in($a);
        $m = $this->chatSend($web, 'p' . $b['id'], 'Frist draft')['j']['msg'];
        self::assertGreaterThan(590, $m['s']);
        $conv = (int) self::$db->value('SELECT conversation_id FROM chat_message WHERE pub = ?', [$m['p']]);
        $e = self::json($this->chatPost($web, '/ui/chat/edit', ['m' => $m['p'], 'r' => (string) $m['r'], 'text' => 'First draft']));
        self::assertSame(['First draft', 1, $m['n']], [$e['msg']['t'], $e['msg']['e'], $e['msg']['n']], 'edited: the same number, a new revision');
        self::assertGreaterThan($m['r'], $e['msg']['r']);
        // a second tab that still shows the old revision: refused, and the conversation's seq is not moved by the refusal (M8)
        $seq = (int) self::$db->value('SELECT seq FROM chat_conversation WHERE id = ?', [$conv]);
        $stale = $this->chatPost($web, '/ui/chat/edit', ['m' => $m['p'], 'r' => (string) $m['r'], 'text' => 'Other tab']);
        self::assertSame([409, 'chat_changed'], [$stale->status, self::json($stale)['error']]);
        self::assertSame($seq, (int) self::$db->value('SELECT seq FROM chat_conversation WHERE id = ?', [$conv]), 'the seq bump rolled back');
        // not mine
        $ben = $this->in($b);
        $theirs = $this->chatPost($ben, '/ui/chat/edit', ['m' => $m['p'], 'r' => (string) $e['msg']['r'], 'text' => 'x']);
        self::assertSame([409, 'chat_not_yours'], [$theirs->status, self::json($theirs)['error']]);
        // the edge: 9 min 59 s after sending it may still change; 10 min 1 s it may not (the database's clock)
        self::$db->exec('UPDATE chat_message SET created_at = NOW(6) - INTERVAL 599 SECOND WHERE pub = ?', [$m['p']]);
        $ok = self::json($this->chatPost($web, '/ui/chat/edit', ['m' => $m['p'], 'r' => (string) $e['msg']['r'], 'text' => 'Just in time']));
        self::assertSame('Just in time', $ok['msg']['t']);
        self::$db->exec('UPDATE chat_message SET created_at = NOW(6) - INTERVAL 601 SECOND WHERE pub = ?', [$m['p']]);
        foreach (['/ui/chat/edit' => ['text' => 'Too late'], '/ui/chat/delete' => []] as $path => $extra) {
            $late = $this->chatPost($web, $path, ['m' => $m['p'], 'r' => (string) $ok['msg']['r']] + $extra);
            self::assertSame([409, 'chat_edit_closed'], [$late->status, self::json($late)['error']], $path);
        }
        self::assertSame(0, self::json($this->chatPost($web, '/ui/chat/history', ['c' => 'p' . $b['id'], 'gen' => '1']))['msgs'][0]['s'], 'no buttons any more');
    }

    public function testADeleteEmptiesTheTextAndTakesTheFileAndItsUnread(): void
    {
        $a = $this->person('viewer', 'Ann');
        $b = $this->person('viewer', 'Ben');
        $web = $this->in($a);
        $m = $this->chatSend($web, 'p' . $b['id'], 'With a file', ['path' => $this->tmpFile(self::pdfBytes()), 'name' => 'f.pdf'])['j']['msg'];
        $stored = (string) self::$db->value('SELECT stored_as FROM chat_file WHERE token = ?', [$m['f']['k']]);
        self::assertFileExists($this->chatDir . '/' . $stored);
        self::assertSame(1, $this->unread($b['id']));
        $d = self::json($this->chatPost($web, '/ui/chat/delete', ['m' => $m['p'], 'r' => (string) $m['r']]));
        self::assertSame([1, '', false], [$d['msg']['d'], $d['msg']['t'], isset($d['msg']['f'])]);
        self::assertSame(['', null], array_values((array) self::$db->one('SELECT body, mentions FROM chat_message WHERE pub = ?', [$m['p']])));
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM chat_file'));
        self::assertFileDoesNotExist($this->chatDir . '/' . $stored, 'unlinked after the commit');
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM chat_file_gone'));
        self::assertSame(0, $this->unread($b['id']), 'one unread fewer');
        $ben = $this->in($b);
        self::assertSame(404, $ben->get('/ui/chat/file', ['t' => $m['f']['k']])->status, 'This file was deleted');
        $again = $this->chatPost($web, '/ui/chat/delete', ['m' => $m['p'], 'r' => (string) $d['msg']['r']]);
        self::assertSame([409, 'chat_gone'], [$again->status, self::json($again)['error']]);
    }

    private function unread(int $who): int
    {
        return (int) self::$db->value('SELECT COALESCE(SUM(unread), 0) FROM chat_read WHERE staff_user_id = ?', [$who]);
    }

    public function testTheCountersANewPersonsMarkerAndMentions(): void
    {
        $a = $this->person('viewer', 'Ann');
        $b = $this->person('viewer', 'Ben');
        $webA = $this->in($a);
        $webB = $this->in($b);
        $this->chatPoll($webA);
        $this->chatPoll($webB);
        $this->chatSend($webA, 'team', 'Hello all');
        $this->chatSend($webA, 'team', '@Ben look at this', null, null, (string) $b['id']);
        $this->chatSend($webA, 'p' . $b['id'], 'Private one');
        $pb = $this->chatPoll($webB);
        $team = self::row($pb, 'team');
        $priv = self::row($pb, 'p' . $a['id']);
        self::assertSame([2, 1, 1, 1], [$team['unread'], $team['notify'], $priv['unread'], $priv['notify']], 'two unread in the team room, one mention; the private one');
        self::assertSame(3, $pb['unread']);
        self::assertSame(0, self::row($this->chatPoll($webA), 'team')['unread'], 'my own messages never count for me');
        // a new person: their marker starts when CW first sees them, so earlier messages and mentions never count (M9)
        $c = $this->person('viewer', 'Cat');
        $pc = $this->chatPoll($this->in($c));
        self::assertSame([0, 0], [self::row($pc, 'team')['unread'], self::row($pc, 'team')['notify']]);
        // a send while someone is new to the room (no marker yet): the marker starts just before it
        $d = $this->person('viewer', 'Dan');
        $this->chatSend($webA, 'team', 'For everyone including Dan');
        self::assertSame(1, self::row($this->chatPoll($this->in($d)), 'team')['unread']);
        // an edit that adds a mention never sounds (notify unchanged), and is never new again (unread unchanged)
        $first = $this->chatSend($webA, 'team', 'Plain words')['j']['msg'];
        $before = self::row($this->chatPoll($webB), 'team');
        $this->chatPost($webA, '/ui/chat/edit', ['m' => $first['p'], 'r' => (string) $first['r'], 'text' => '@Ben plain words', 'mentions' => (string) $b['id']]);
        $after = self::row($this->chatPoll($webB), 'team');
        self::assertSame([$before['unread'], $before['notify']], [$after['unread'], $after['notify']]);
        // reading: only up, never past the last number; the counter exact
        $open = $this->chatPoll($webB, 'team');
        $last = $open['open']['last'];
        $r = self::json($this->chatPost($webB, '/ui/chat/read', ['c' => 'team', 'n' => (string) ($last + 50)]));
        self::assertSame(0, $r['unread']);
        self::assertSame($last, (int) self::$db->value('SELECT last_read_no FROM chat_read r JOIN chat_conversation c ON c.id = r.conversation_id AND c.team_one = 1 '
            . 'WHERE r.staff_user_id = ?', [$b['id']]), 'never past the last number');
        $this->chatPost($webB, '/ui/chat/read', ['c' => 'team', 'n' => '1']);
        self::assertSame($last, (int) self::$db->value('SELECT last_read_no FROM chat_read r JOIN chat_conversation c ON c.id = r.conversation_id AND c.team_one = 1 '
            . 'WHERE r.staff_user_id = ?', [$b['id']]), 'only up');
        // two people with one name: "Name (username)" in the list and the mentions (M11)
        $s1 = $this->person('viewer', 'Sam');
        $s2 = $this->person('viewer', 'Sam');
        $labels = array_column(self::json($webA->get('/ui/chat/people'))['people'], 'name', 'id');
        self::assertStringStartsWith('Sam (', $labels[$s1['id']]);
        self::assertNotSame($labels[$s1['id']], $labels[$s2['id']]);
        $m = $this->chatSend($webA, 'team', 'Hi @' . $labels[$s2['id']], null, null, $s1['id'] . ',' . $s2['id'] . ',' . $s2['id'])['j']['msg'];
        self::assertSame('[' . $s2['id'] . ']', (string) self::$db->value('SELECT CAST(mentions AS CHAR) FROM chat_message WHERE pub = ?', [$m['p']]), 'by id, once, only the label in the text');
    }

    /** @param array<string, mixed> $poll @return array<string, mixed> */
    private static function row(array $poll, string $c): array
    {
        foreach ($poll['list'] as $r) {
            if ($r['c'] === $c) {
                return $r;
            }
        }
        self::fail("no {$c} in the list");
    }

    public function testASwitchedOffRecipientIsRefusedInsideTheTransaction(): void
    {
        $a = $this->person('viewer', 'Ann');
        $b = $this->person('viewer', 'Ben');
        $web = $this->in($a);
        $this->chatSend($web, 'p' . $b['id'], 'Before');
        // switched off between the page and the send: the send's own transaction reads it (H6)
        self::$db->exec("UPDATE staff_user SET totp_state = 'reset' WHERE id = ?", [$b['id']]);
        $r = $this->chatSend($web, 'p' . $b['id'], 'After');
        self::assertSame([409, 'chat_person_off'], [$r['r']->status, $r['j']['error']]);
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM chat_message'));
    }
}
