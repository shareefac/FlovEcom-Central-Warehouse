<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Chat;

use CW\Chat\ChatFiles;
use CW\Chat\ChatRetention;
use CW\Ops\Housekeeping;
use CW\Settings;
use CW\Tests\Support\ChatTestCase;

/**
 * CW-1271 PLAN 1.7, 6.7, 7.3 (ChatRetentionTest; the owner's 12 months; H8, H9; lessons 14, 36, 43): rows past 12 months go with their files,
 * newer stay; a missing or unmarked folder still deletes the rows and queues the files; the queue is retried; every read refuses content
 * older than 12 months before the job runs; orphans and .part files; the dry run; the time limit; the housekeeping lines.
 */
final class ChatRetentionTest extends ChatTestCase
{
    /** @return array{old: array<string, mixed>, new: array<string, mixed>, b: array<string, mixed>, webB: \CW\Tests\Support\KernelBrowser} */
    private function twoMessages(): array
    {
        $a = $this->person('viewer', 'Ann');
        $b = $this->person('viewer', 'Ben');
        $web = $this->in($a);
        $webB = $this->in($b);
        $this->chatPoll($webB);
        $old = $this->chatSend($web, 'p' . $b['id'], 'Old words', ['path' => $this->tmpFile(self::pngBytes()), 'name' => 'old.png'])['j']['msg'];
        $new = $this->chatSend($web, 'p' . $b['id'], 'New words', ['path' => $this->tmpFile(self::pdfBytes()), 'name' => 'new.pdf'])['j']['msg'];
        self::$db->exec('UPDATE chat_message SET created_at = NOW(6) - INTERVAL 12 MONTH - INTERVAL 1 DAY WHERE pub = ?', [$old['p']]);
        return ['old' => $old, 'new' => $new, 'b' => $b, 'webB' => $webB];
    }

    private static function tick(): \Closure
    {
        return static fn (): int => (int) hrtime(true);
    }

    public function testReadsRefuseOldContentBeforeTheJobRunsThenTheJobRemovesItAndItsFiles(): void
    {
        $x = $this->twoMessages();
        $h = self::json($this->chatPost($x['webB'], '/ui/chat/history', ['c' => 'p' . (int) self::$db->value('SELECT sender_id FROM chat_message WHERE pub = ?', [$x['new']['p']]), 'gen' => '1']));
        self::assertSame(['New words'], array_column($h['msgs'], 't'), 'past 12 months: never shown, even before the night\'s run (H9)');
        self::assertSame(404, $x['webB']->get('/ui/chat/file', ['t' => $x['old']['f']['k']])->status);
        $names = array_map('strval', self::$db->column('SELECT f.stored_as FROM chat_file f JOIN chat_message m ON m.id = f.message_id WHERE m.pub = ? '
            . 'UNION ALL SELECT f.thumb_as FROM chat_file f JOIN chat_message m ON m.id = f.message_id WHERE m.pub = ? AND f.thumb_as IS NOT NULL', [$x['old']['p'], $x['old']['p']]));
        self::assertNotSame([], $names);
        $dry = ChatRetention::run(self::$db, 1000, (int) hrtime(true) + 60_000_000_000, self::tick(), true, $this->chatDir);
        self::assertSame(1, $dry['chat_messages']['removed']);
        self::assertSame(2, (int) self::$db->value('SELECT COUNT(*) FROM chat_message'), 'a dry run removes nothing');
        $r = ChatRetention::run(self::$db, 1000, (int) hrtime(true) + 60_000_000_000, self::tick(), false, $this->chatDir);
        self::assertSame([1, true], [$r['chat_messages']['removed'], $r['chat_messages']['done']]);
        self::assertSame(count($names), $r['chat_files']['removed']);
        foreach ($names as $n) {
            self::assertFileDoesNotExist($this->chatDir . '/' . $n);
        }
        self::assertSame(['New words'], array_map('strval', self::$db->column('SELECT body FROM chat_message')));
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM chat_file'), 'the newer file stays');
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM chat_file_gone'));
        self::assertSame(1, (int) self::$db->value('SELECT COALESCE(SUM(unread), 0) FROM chat_read WHERE staff_user_id = ?', [$x['b']['id']]), 'counted again');
    }

    public function testAMissingOrUnmarkedFolderStillRemovesTheRowsAndTheNamesWaitThenGo(): void
    {
        $x = $this->twoMessages();
        unlink($this->chatDir . '/' . ChatFiles::MARKER);
        $r = ChatRetention::run(self::$db, 1000, (int) hrtime(true) + 60_000_000_000, self::tick(), false, $this->chatDir);
        self::assertSame(1, $r['chat_messages']['removed'], 'the rows go even so');
        self::assertStringContainsString('no marker', (string) ($r['chat_files']['kept_reason'] ?? ''));
        $waiting = array_map('strval', self::$db->column('SELECT stored_as FROM chat_file_gone'));
        self::assertNotSame([], $waiting);
        foreach ($waiting as $n) {
            self::assertFileExists($this->chatDir . '/' . $n, 'nothing deleted from an unmarked folder');
        }
        $missing = ChatRetention::run(self::$db, 1000, (int) hrtime(true) + 60_000_000_000, self::tick(), false, '/no/such/chat/folder');
        self::assertStringContainsString('missing', (string) $missing['chat_files']['kept_reason']);
        file_put_contents($this->chatDir . '/' . \CW\Chat\ChatFiles::MARKER, \CW\Tests\Support\TestDb::name());
        // a name that cannot be unlinked stays, its tries counted; the others go
        $stuck = 'chat-' . str_repeat('ab', 16);
        self::$db->exec('INSERT INTO chat_file_gone (stored_as) VALUES (?)', [$stuck]);
        mkdir($this->chatDir . '/' . $stuck, 0700);
        try {
            $r2 = ChatRetention::run(self::$db, 1000, (int) hrtime(true) + 60_000_000_000, self::tick(), false, $this->chatDir);
            self::assertSame([$stuck], array_map('strval', self::$db->column('SELECT stored_as FROM chat_file_gone')));
            self::assertSame(1, (int) self::$db->value('SELECT tries FROM chat_file_gone'));
            self::assertFalse($r2['chat_files']['done']);
            foreach ($waiting as $n) {
                self::assertFileDoesNotExist($this->chatDir . '/' . $n);
            }
        } finally {
            rmdir($this->chatDir . '/' . $stuck);
        }
        self::assertSame(1, count(glob($this->chatDir . '/chat-*') ?: []), 'only the newer message\'s file is left');
    }

    public function testOrphansAndPartFilesOlderThanADayGoNothingElseIsTouched(): void
    {
        $this->twoMessages();
        $orphan = $this->chatDir . '/chat-' . str_repeat('cd', 16);
        $part = $this->chatDir . '/chat-' . str_repeat('ef', 16) . '.part';
        $young = $this->chatDir . '/chat-' . str_repeat('12', 16);
        $other = $this->chatDir . '/notes.txt';
        $hex = $this->chatDir . '/' . str_repeat('ab', 16); // a Claude reader's spool name: never the chat's
        foreach ([$orphan, $part, $young, $other, $hex] as $f) {
            file_put_contents($f, 'x');
        }
        foreach ([$orphan, $part, $other, $hex] as $f) {
            touch($f, time() - 2 * 86400);
        }
        try {
            ChatRetention::run(self::$db, 1000, (int) hrtime(true) + 60_000_000_000, self::tick(), false, $this->chatDir);
            self::assertFileDoesNotExist($orphan);
            self::assertFileDoesNotExist($part);
            self::assertFileExists($young, 'younger than a day: it may be an upload on its way');
            self::assertFileExists($other);
            self::assertFileExists($hex);
            self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM chat_file'));
            $kept = (string) self::$db->value('SELECT stored_as FROM chat_file');
            self::assertFileExists($this->chatDir . '/' . $kept, 'a file a row names is never an orphan');
        } finally {
            foreach ([$young, $other, $hex] as $f) {
                @unlink($f);
            }
        }
        // stale reservations (a crashed upload's) go
        self::$db->exec('INSERT INTO chat_upload (staff_user_id, bytes, made_at) SELECT id, 5, NOW(6) - INTERVAL 2 HOUR FROM staff_user LIMIT 1');
        ChatRetention::run(self::$db, 1000, (int) hrtime(true) + 60_000_000_000, self::tick(), false, $this->chatDir);
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM chat_upload'));
    }

    public function testTheNightlyHousekeepingRunsTheChatPartWithinItsTimeLimit(): void
    {
        $this->twoMessages();
        $hk = (new Housekeeping(self::$db))->run(new Settings(self::$db), true);
        self::assertSame(1, $hk['chat_messages']['removed'], 'the dry run counts');
        self::assertArrayHasKey('chat_files', $hk);
        $t = 0;
        $limited = (new Housekeeping(self::$db, null, static function () use (&$t): int {
            return $t += 400_000_000_000; // every look at the clock: past the limit
        }))->run(new Settings(self::$db));
        self::assertFalse($limited['chat_messages']['done'], 'out of time: the rest goes the next night');
        self::assertSame(2, (int) self::$db->value('SELECT COUNT(*) FROM chat_message'));
        $full = (new Housekeeping(self::$db))->run(new Settings(self::$db));
        self::assertSame([1, true], [$full['chat_messages']['removed'], $full['chat_messages']['done']]);
        // the CLI's lines (bin/housekeeping.php prints each part)
        foreach (['chat_messages', 'chat_files'] as $k) {
            self::assertArrayHasKey('cutoff', $full[$k]);
        }
    }
}
