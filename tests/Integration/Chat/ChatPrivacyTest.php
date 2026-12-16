<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Chat;

use CW\Tests\Support\ChatTestCase;
use CW\Tests\Support\KernelBrowser;
use CW\Tests\Support\TestDb;

/**
 * CW-1271 PLAN 3.4 (written first): "Only the two people" (the owner's choice 2). A private chat is seen by its two people only: no role, job
 * or permission opens it (an admin, a reviewer, a people manager, an auditor and an accountant are ordinary people here); not visible and no
 * such thing are the same answer, decided before any lock; signed out every chat route answers 401; the business owner's job is a chat person
 * (Q1 yes); accounts in sign-up, reset or placeholders are not; nothing of a chat reaches the audit log or the kernel's log.
 */
final class ChatPrivacyTest extends ChatTestCase
{
    /** @return array{moh: array<string, mixed>, fazil: array<string, mixed>, pub: string, token: string, text: string, name: string} */
    private function mohToFazil(): array
    {
        $moh = $this->person('warehouse', 'Moh');
        $fazil = $this->person('manager', 'Fazil');
        $web = $this->in($moh);
        $text = 'Private: the made-up code is 4471 for PO-000123';
        $pdf = $this->tmpFile(self::pdfBytes());
        $sent = $this->chatSend($web, 'p' . $fazil['id'], $text, ['path' => $pdf, 'name' => 'Secret plan.pdf']);
        self::assertSame(200, $sent['r']->status, $sent['r']->describe());
        $msg = $sent['j']['msg'];
        self::assertSame($text, $msg['t']);
        self::assertSame('Secret plan.pdf', $msg['f']['n']);
        return ['moh' => $moh, 'fazil' => $fazil, 'pub' => $msg['p'], 'token' => $msg['f']['k'], 'text' => $text, 'name' => 'Secret plan.pdf'];
    }

    public function testNoOtherPersonWhateverTheirJobsReachesAPrivateChat(): void
    {
        $x = $this->mohToFazil();
        $made = bin2hex(random_bytes(16));
        // (admin cannot be combined with reviewer or people_manager: each its own account, as the jobs allow)
        $others = ['Safwan' => 'viewer', 'Shareef' => 'admin', 'Rita' => 'reviewer', 'Pam' => 'people_manager', 'Audrey' => 'auditor', 'Anna' => 'accountant'];
        foreach ($others as $name => $roles) {
            $who = $this->person($roles, $name);
            $web = $this->in($who);
            $t = $this->chatToken($web);
            // every route naming the message or the file answers exactly as a made-up one (only the request id differs)
            foreach (['/ui/chat/edit' => ['text' => 'x'], '/ui/chat/delete' => []] as $path => $extra) {
                $hid = $web->post($path, ['csrf' => $t, 'm' => $x['pub'], 'r' => '1'] + $extra);
                $mad = $web->post($path, ['csrf' => $t, 'm' => $made, 'r' => '1'] + $extra);
                self::assertSame([404, '{"error":"chat_not_found"}'], [$hid->status, $hid->body], "{$name} {$path}");
                self::assertSame([$mad->status, $mad->body], [$hid->status, $hid->body], "{$name} {$path}: hidden = made-up");
            }
            foreach (['', 'thumb'] as $v) {
                // the download ticket asked for the hidden file and for a made-up one: the same answer (no ticket)
                $th = $web->post('/ui/chat/ticket', ['csrf' => $t, 'k' => $x['token'], 'v' => $v]);
                $tm = $web->post('/ui/chat/ticket', ['csrf' => $t, 'k' => $made, 'v' => $v]);
                self::assertSame([200, '{"tickets":[]}'], [$th->status, $th->body], "{$name} ticket {$v}");
                self::assertSame($tm->body, $th->body, "{$name} ticket {$v}: hidden = made-up");
                $hid = $this->fetchFile($web, $x['token'], $v === 'thumb');
                $mad = $this->fetchFile($web, $made, $v === 'thumb');
                self::assertSame(404, $hid->status, "{$name} file {$v}");
                $strip = static fn (string $b): string => (string) preg_replace('/[0-9a-f]{16}/', 'RID', $b);
                self::assertSame($strip($mad->body), $strip($hid->body), "{$name} file {$v}: hidden = made-up");
                self::assertStringNotContainsString($x['name'], $hid->body);
            }
            // their poll, history and people hold nothing of it
            $poll = $this->chatPoll($web, 'p' . $x['fazil']['id']);
            $hist = $this->chatPost($web, '/ui/chat/history', ['c' => 'p' . $x['fazil']['id'], 'gen' => '1']);
            $people = $web->get('/ui/chat/people');
            foreach ([json_encode($poll), $hist->body, $people->body] as $answer) {
                foreach ([$x['text'], '4471', $x['pub'], $x['token'], $x['name'], 'Secret'] as $secret) {
                    self::assertStringNotContainsString($secret, (string) $answer, "{$name}: {$secret}");
                }
            }
            // "p<Fazil>" is THEIR chat with Fazil (none yet), never Moh's
            self::assertSame([], self::json($hist)['msgs'], $name);
            self::assertSame([], array_values(array_filter($poll['list'], static fn (array $c): bool => $c['kind'] === 'private')), $name);
            // a send to Fazil makes their OWN chat; Moh's is untouched
            $mine = $this->chatSend($web, 'p' . $x['fazil']['id'], "Hello from {$name}");
            self::assertSame(200, $mine['r']->status);
        }
        self::assertSame(1 + count($others), (int) self::$db->value("SELECT COUNT(*) FROM chat_conversation WHERE kind = 'private'"), 'one chat per pair');
        // Moh and Fazil still see their own message
        $fazil = $this->in($x['fazil']);
        $h = self::json($this->chatPost($fazil, '/ui/chat/history', ['c' => 'p' . $x['moh']['id'], 'gen' => '1']));
        self::assertSame([$x['text']], array_column($h['msgs'], 't'));
        $file = $this->fetchFile($fazil, $x['token']);
        self::assertSame([200, self::pdfBytes()], [$file->status, $file->body]);
    }

    public function testAHiddenMessageIsRefusedBeforeAnyLock(): void
    {
        $x = $this->mohToFazil();
        $other = $this->person('admin', 'Shareef');
        $web = $this->in($other);
        $t = $this->chatToken($web);
        $lock = TestDb::connect();
        $lock->pdo()->exec("SET SESSION innodb_lock_wait_timeout = 20");
        $lock->pdo()->beginTransaction();
        try {
            $lock->one("SELECT id FROM chat_conversation WHERE kind = 'private' FOR UPDATE");
            foreach ([$x['pub'], bin2hex(random_bytes(16))] as $pub) {
                $t0 = microtime(true);
                $r = $web->post('/ui/chat/edit', ['csrf' => $t, 'm' => $pub, 'r' => '1', 'text' => 'x']);
                self::assertSame(404, $r->status);
                self::assertLessThan(3.0, microtime(true) - $t0, 'answered at once: no lock was asked for');
            }
        } finally {
            $lock->pdo()->rollBack();
        }
    }

    public function testSignedOutEveryChatRouteAnswers401AndNoChatAddressGoesIntoTheSignInPage(): void
    {
        $web = $this->browser();
        foreach (\CW\Ui\Controller\ChatController::ROUTES as [$method, $path]) {
            $r = $method === 'GET' ? $web->get($path, ['t' => str_repeat('a', 32)]) : $web->post($path, ['csrf' => 'x']);
            self::assertSame(401, $r->status, "{$method} {$path}: " . $r->describe());
            self::assertSame('{"signed_out":true}', $r->body, $path);
            self::assertNull($r->location(), $path);
        }
        // a page whose session ended: the sign-in page's back= is the page, never a chat address
        $u = $this->person('viewer', 'Safwan');
        $in = $this->in($u);
        self::$db->exec('UPDATE staff_session SET revoked = 1, revoked_at = NOW(6) WHERE staff_user_id = ?', [$u['id']]);
        $r = $in->post('/ui/chat/send', ['csrf' => 'x', 'c' => 'team', 'k' => str_repeat('b', 32), 'text' => 'x'], ['referer' => 'http://cw-ui.review.invalid/ui/chat/poll']);
        self::assertSame(401, $r->status);
        self::assertStringNotContainsString('/ui/chat', (string) $r->location());
    }

    public function testTheBusinessOwnersJobIsAnOrdinaryChatPerson(): void
    {
        $x = $this->mohToFazil();
        $salman = $this->ownerUser();
        self::$db->exec('UPDATE staff_user SET display_name = ? WHERE id = ?', ['Salman', $salman['id']]);
        $web = $this->signIn($salman, $this->browser());
        $poll = $this->chatPoll($web);
        self::assertSame('on', $poll['mode']);
        self::assertSame(['team'], array_column($poll['list'], 'c'), 'the team room only: never Moh and Fazil\'s chat');
        $sent = $this->chatSend($web, 'team', 'Hello team');
        self::assertSame(200, $sent['r']->status, $sent['r']->describe());
        self::assertContains($salman['id'], $this->peopleIds($this->in($x['moh'])), 'Moh can message him');
        $r = $this->chatPost($web, '/ui/chat/edit', ['m' => $x['pub'], 'r' => '1', 'text' => 'x']);
        self::assertSame(404, $r->status);
        // nothing else opens for him: a page of another job stays refused
        self::assertSame(403, $web->get('/ui/purchasing/orders')->status);
    }

    public function testAccountsInSignUpResetOrPlaceholdersAreNotChatPeople(): void
    {
        $moh = $this->person('warehouse', 'Moh');
        $web = $this->in($moh);
        foreach (['signup' => "UPDATE staff_user SET totp_state = 'signup' WHERE id = ?", 'reset' => "UPDATE staff_user SET totp_state = 'reset' WHERE id = ?",
            'placeholder' => "UPDATE staff_user SET email = CONCAT('p', id, '@chat.invalid') WHERE id = ?", 'off' => 'UPDATE staff_user SET is_active = 0 WHERE id = ?'] as $kind => $sql) {
            $u = $this->person('viewer', 'Not ' . $kind);
            self::assertContains($u['id'], $this->peopleIds($web), "{$kind}: a chat person first");
            self::$db->exec($sql, [$u['id']]);
            self::assertNotContains($u['id'], $this->peopleIds($web), "{$kind}: not in the people list");
            $r = $this->chatSend($web, 'p' . $u['id'], 'Hello');
            self::assertSame([409, 'chat_person_off'], [$r['r']->status, $r['j']['error'] ?? null], $kind);
            // mentioned in the team room: not kept
            $t = $this->chatSend($web, 'team', '@Not ' . $kind . ' look', null, null, (string) $u['id']);
            self::assertSame(200, $t['r']->status);
            self::assertNull(self::$db->value('SELECT mentions FROM chat_message WHERE pub = ?', [$t['j']['msg']['p']]), $kind);
        }
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM chat_conversation WHERE kind = 'private'"), 'no chat was made with any of them');
    }

    public function testNothingOfAChatReachesTheAuditLogOrTheKernelLog(): void
    {
        $x = $this->mohToFazil();
        $web = $this->in($x['moh']);
        $this->chatPost($web, '/ui/chat/edit', ['m' => $x['pub'], 'r' => '9', 'text' => 'changed words 5512']);
        $this->chatPost($web, '/ui/chat/delete', ['m' => $x['pub'], 'r' => (string) self::$db->value('SELECT rev FROM chat_message WHERE pub = ?', [$x['pub']])]);
        // forced failures: the database (a send on a schema missing its read table), a file that changed on disk, an Office archive that is no zip
        $fazil = $this->in($x['fazil']);
        $sent = $this->chatSend($fazil, 'p' . $x['moh']['id'], 'Second secret 9931', ['path' => $this->tmpFile(self::pdfBytes()), 'name' => 'Other secret.pdf']);
        $token = $sent['j']['msg']['f']['k'];
        $stored = (string) self::$db->value('SELECT stored_as FROM chat_file WHERE token = ?', [$token]);
        file_put_contents($this->chatDir . '/' . $stored, 'tampered');
        $bad = $this->fetchFile($fazil, $token);
        self::assertSame(500, $bad->status);
        $zip = $this->chatSend($fazil, 'team', 'Zip secret 7781', ['path' => $this->tmpFile("PK\x03\x04broken-archive"), 'name' => 'Broken secret.xlsx']);
        self::assertSame(415, $zip['r']->status);
        self::$db->exec('RENAME TABLE chat_read TO chat_read_gone');
        try {
            $failed = $this->chatSend($fazil, 'team', 'Failing secret 6642');
            self::assertSame([500, 'chat_failed'], [$failed['r']->status, $failed['j']['error'] ?? null]);
        } finally {
            self::$db->exec('RENAME TABLE chat_read_gone TO chat_read');
        }
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'chat%'"), 'no audit row for any chat action');
        $log = implode("\n", self::$log);
        self::assertNotSame('', $log, 'the failures were logged');
        foreach ([$x['text'], '4471', '5512', '9931', '7781', '6642', 'secret', 'Secret', $x['pub'], $token, $stored, $x['name']] as $secret) {
            self::assertStringNotContainsString($secret, $log, "the log holds no {$secret}");
        }
        self::assertMatchesRegularExpression('/chat send chat_failed /', $log);
    }

    public function testAPersonSwitchedOffAndOnKeepsTheirChatsAndTheSenderKeepsTheirTenMinutes(): void
    {
        $x = $this->mohToFazil();
        self::$db->exec('UPDATE staff_user SET is_active = 0 WHERE id = ?', [$x['fazil']['id']]);
        $moh = $this->in($x['moh']);
        $poll = $this->chatPoll($moh);
        $row = array_values(array_filter($poll['list'], static fn (array $c): bool => $c['kind'] === 'private'))[0];
        self::assertSame(1, $row['off'] ?? null, 'read-only: the other person is off');
        $r = $this->chatPost($moh, '/ui/chat/edit', ['m' => $x['pub'], 'r' => (string) self::$db->value('SELECT rev FROM chat_message WHERE pub = ?', [$x['pub']]),
            'text' => 'Fixed typo']);
        self::assertSame(200, $r->status, 'the sender keeps the 10 minutes (M8)');
        self::$db->exec('UPDATE staff_user SET is_active = 1 WHERE id = ?', [$x['fazil']['id']]);
        $h = self::json($this->chatPost($this->in($x['fazil']), '/ui/chat/history', ['c' => 'p' . $x['moh']['id'], 'gen' => '1']));
        self::assertSame(['Fixed typo'], array_column($h['msgs'], 't'), 'back on: the chat carries on');
    }

    /** The owner said "No, keep plain" (Q2): the words are stored as written (no seal); the folder is the owner's only. */
    public function testTheWordsAreStoredPlainAndTheFolderIsPrivate(): void
    {
        self::assertFalse(\CW\Chat\ChatPolicy::SEAL);
        $x = $this->mohToFazil();
        self::assertSame($x['text'], (string) self::$db->value('SELECT body FROM chat_message WHERE pub = ?', [$x['pub']]));
        $stored = (string) self::$db->value('SELECT stored_as FROM chat_file WHERE token = ?', [$x['token']]);
        self::assertSame(0600, fileperms($this->chatDir . '/' . $stored) & 0777);
        self::assertSame(0700, fileperms($this->chatDir) & 0777);
    }

    /** Helper used above for a browser that is not signed in. */
    protected function browser(string $ip = '198.51.100.20'): KernelBrowser
    {
        return parent::browser($ip);
    }
}
