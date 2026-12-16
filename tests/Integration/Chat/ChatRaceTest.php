<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Chat;

use CW\Tests\Support\ChatTestCase;

/**
 * CW-1271 PLAN 1.3, 7.3 (ChatRaceTest; lesson 41): real processes at the same moment. One conversation's numbers are given once each and
 * in commit order, so a page that polls "revisions after my cursor" never skips a late commit; the first private message by both people at
 * once makes one chat (M4); one key sent twice at once is one message; two uploads past the cap: one is refused (M14).
 */
final class ChatRaceTest extends ChatTestCase
{
    /** The deadlocks the workers of the last race() met (each retried by Db::transaction). */
    private static int $deadlocks = 0;

    /** @param list<list<array<string, mixed>>> $jobs @return list<array<string, mixed>> */
    private static function race(array $jobs): array
    {
        self::$deadlocks = 0;
        $start = microtime(true) + 1.5;
        $procs = [];
        foreach ($jobs as $i => $ops) {
            $pipes = [];
            $p = proc_open([PHP_BINARY, '-d', 'memory_limit=256M', dirname(__DIR__, 2) . '/Support/chat_worker.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes);
            self::assertIsResource($p, "worker {$i}");
            fwrite($pipes[0], json_encode(['start' => $start, 'ops' => $ops], JSON_THROW_ON_ERROR));
            fclose($pipes[0]);
            $procs[] = [$p, $pipes];
        }
        $out = [];
        foreach ($procs as $i => [$p, $pipes]) {
            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($p);
            $line = json_decode(trim($stdout), true);
            self::assertTrue($code === 0 && is_array($line), "worker {$i}: exit {$code} " . substr($stderr . $stdout, 0, 1500));
            array_push($out, ...$line['results']);
            self::$deadlocks += (int) ($line['deadlocks'] ?? 0);
        }
        return $out;
    }

    public function testNumbersOnceInCommitOrderAndAWatcherSkipsNone(): void
    {
        $people = [];
        for ($i = 0; $i < 5; $i++) {
            $people[] = $this->person('viewer', "Sender {$i}");
        }
        $watcher = $this->person('viewer', 'Watcher');
        $jobs = [];
        foreach ($people as $i => $p) {
            $ops = [];
            for ($n = 0; $n < 12; $n++) {
                $ops[] = ['op' => 'send', 'me' => $p['id'], 'c' => 'team', 'text' => "m {$i}.{$n}", 'key' => bin2hex(random_bytes(16))];
            }
            $jobs[] = $ops;
        }
        $jobs[] = [['op' => 'watch', 'me' => $watcher['id'], 'c' => 'team', 'seconds' => 4]];
        // the team room must exist before the watcher's first read
        \CW\Chat\ChatStore::teamId(self::$db);
        $res = self::race($jobs);
        $sends = array_values(array_filter($res, static fn (array $r): bool => $r['op'] === 'send'));
        self::assertCount(60, $sends);
        self::assertSame([], array_values(array_filter($sends, static fn (array $r): bool => $r['status'] !== 200)), 'every send went in');
        $nos = array_column($sends, 'no');
        sort($nos);
        self::assertSame(range(1, 60), $nos, 'each number once, none missing');
        $revs = array_column($sends, 'rev');
        sort($revs);
        $watch = array_values(array_filter($res, static fn (array $r): bool => $r['op'] === 'watch'))[0]['seen'];
        self::assertSame($revs, $watch, 'the watcher saw every revision, once, in order (lesson 41)');
        // numbers follow commit order: a higher number has a higher revision
        $byNo = array_column($sends, 'rev', 'no');
        ksort($byNo);
        $sorted = array_values($byNo);
        $copy = $sorted;
        sort($copy);
        self::assertSame($copy, $sorted);
        self::assertSame(60, (int) self::$db->value('SELECT last_no FROM chat_conversation WHERE team_one = 1'));
    }

    public function testTheFirstPrivateMessageByBothAtOnceMakesOneChatAndOneKeyIsOneMessage(): void
    {
        $a = $this->person('viewer', 'Ann');
        $b = $this->person('viewer', 'Ben');
        for ($round = 0; $round < 3; $round++) {
            self::$db->exec('DELETE FROM chat_read');
            self::$db->exec('DELETE FROM chat_message');
            self::$db->exec("DELETE FROM chat_conversation WHERE kind = 'private'");
            $key = bin2hex(random_bytes(16));
            $res = self::race([
                [['op' => 'send', 'me' => $a['id'], 'c' => 'p' . $b['id'], 'text' => 'hi Ben', 'key' => bin2hex(random_bytes(16))]],
                [['op' => 'send', 'me' => $b['id'], 'c' => 'p' . $a['id'], 'text' => 'hi Ann', 'key' => bin2hex(random_bytes(16))]],
                [['op' => 'send', 'me' => $a['id'], 'c' => 'team', 'text' => 'same key', 'key' => $key]],
                [['op' => 'send', 'me' => $a['id'], 'c' => 'team', 'text' => 'same key', 'key' => $key]],
            ]);
            self::assertSame([200, 200, 200, 200], array_column($res, 'status'), json_encode($res));
            self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM chat_conversation WHERE kind = 'private'"), "round {$round}: one chat for the pair");
            self::assertSame(2, (int) self::$db->value("SELECT COUNT(*) FROM chat_message m JOIN chat_conversation c ON c.id = m.conversation_id WHERE c.kind = 'private'"));
            self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM chat_message WHERE client_key = ?', [$key]), "round {$round}: one key, one message");
            self::assertSame($res[2]['pub'], $res[3]['pub']);
        }
    }

    /**
     * Fix round 2, #5 (Codex's re-read M21): new private chats that share a person, all at once. The send locks the staff rows it names (in id
     * order) BEFORE it makes the conversation, so the conversation's foreign keys never hold a shared lock on a person that a twin send then
     * wants to upgrade: no deadlock at all (each would be retried, but repeated ones failed requests).
     */
    public function testNewPrivateChatsSharingAPersonAtOnceNeverDeadlock(): void
    {
        $hosts = [];
        for ($i = 0; $i < 6; $i++) {
            $hosts[] = $this->person('viewer', "Host {$i}");
        }
        $jobs = [];
        for ($w = 0; $w < 4; $w++) {
            $me = $this->person('viewer', "Sender {$w}");
            $ops = [];
            foreach ($hosts as $h) {
                $ops[] = ['op' => 'send', 'me' => $me['id'], 'c' => 'p' . $h['id'], 'text' => "first words {$w}", 'key' => bin2hex(random_bytes(16))];
            }
            $jobs[] = $ops;
        }
        $res = self::race($jobs);
        self::assertSame(array_fill(0, 24, 200), array_column($res, 'status'), json_encode($res));
        self::assertSame(0, self::$deadlocks, 'no send met a deadlock');
        self::assertSame(24, (int) self::$db->value("SELECT COUNT(*) FROM chat_conversation WHERE kind = 'private'"));
    }

    /**
     * Fix round 2, #5: a send that waits too long for a person's row (staff administration holding it) is tried once more instead of failing.
     */
    public function testASendThatWaitedTooLongForAPersonsRowIsTriedOnceMore(): void
    {
        $a = $this->person('viewer', 'Ann');
        $b = $this->person('viewer', 'Ben');
        $pipes = [];
        $p = proc_open([PHP_BINARY, '-d', 'memory_limit=256M', dirname(__DIR__, 2) . '/Support/chat_worker.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($p);
        $start = microtime(true) + 1.0;
        fwrite($pipes[0], json_encode(['start' => $start, 'ops' => [['op' => 'hold', 'ids' => [$b['id']], 'seconds' => 1.6]]], JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $wait = (int) self::$db->value('SELECT @@SESSION.innodb_lock_wait_timeout');
        self::$db->exec('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            @time_sleep_until($start + 0.4);
            $store = new \CW\Chat\ChatStore(self::$db, str_repeat('k', 32));
            $r = $store->send($a['id'], 'p' . $b['id'], 'waited', null, bin2hex(random_bytes(16)), [], str_repeat("\0", 32));
            self::assertSame(1, $r['no'], 'sent at the second try, once the row was free');
        } finally {
            self::$db->exec('SET SESSION innodb_lock_wait_timeout = ' . $wait);
            $out = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($p);
        }
        self::assertStringContainsString('"status":200', $out);
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM chat_message'));
    }

    public function testTwoUploadsPastTheCapOneIsRefused(): void
    {
        $a = $this->person('viewer', 'Ann');
        $res = self::race([
            [['op' => 'reserve', 'me' => $a['id'], 'bytes' => 60 * 1048576, 'cap_mb' => 100, 'dir' => $this->chatDir]],
            [['op' => 'reserve', 'me' => $a['id'], 'bytes' => 60 * 1048576, 'cap_mb' => 100, 'dir' => $this->chatDir]],
        ]);
        $codes = array_map(static fn (array $r): string => $r['status'] === 200 ? 'ok' : (string) $r['error'], $res);
        sort($codes);
        self::assertSame(['chat_store_full', 'ok'], $codes);
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM chat_upload'));
    }
}
