<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Chat;

use CW\Caller;
use CW\Chat\ChatPoll;
use CW\CwException;
use CW\Documents\DocumentHandlers;
use CW\Documents\Documents;
use CW\PurchaseOrders\PurchaseOrders;
use CW\Suppliers\Suppliers;
use CW\Tests\Support\ChatTestCase;
use CW\Tests\Support\TestDb;

/**
 * CW-1271 PLAN 4.6, 4.7, 2.11, 2.12, 7.3 (ChatPollTest): pages by revision with a delivered cursor, the history's cursor, one snapshot,
 * chat.mode off on every route, the live poll's chat part ("off" told from "failed"), and passive requests that never keep a person signed in.
 */
final class ChatPollTest extends ChatTestCase
{
    public function testOneHundredAndFiftyRevisionsComeInTwoPagesNoneSkippedTheCursorTheLastDelivered(): void
    {
        $a = $this->person('viewer', 'Ann');
        $b = $this->person('viewer', 'Ben');
        $webA = $this->in($a);
        $webB = $this->in($b);
        $first = $this->chatSend($webA, 'team', 'm 0')['j']['msg'];
        $open = self::json($this->chatPost($webB, '/ui/chat/history', ['c' => 'team', 'gen' => '7']));
        self::assertSame([7, 1, $first['r']], [$open['gen'], count($open['msgs']), $open['after']], 'the history\'s cursor: the conversation\'s seq in the same snapshot');
        $store = new \CW\Chat\ChatStore(self::$db, str_repeat('k', 32));
        for ($i = 1; $i <= 150; $i++) {
            if ($i % 25 === 0) {
                self::$db->exec('UPDATE chat_message SET created_at = created_at - INTERVAL 2 MINUTE WHERE sender_id = ?', [$a['id']]); // under the flood guard
            }
            $store->send($a['id'], 'team', "m {$i}", null, bin2hex(random_bytes(16)), [], str_repeat("\0", 32));
        }
        $p1 = $this->chatPoll($webB, 'team', $open['after'], 7);
        self::assertSame([100, true], [count($p1['open']['msgs']), $p1['open']['more']]);
        self::assertSame(end($p1['open']['msgs'])['r'], $p1['open']['after'], 'the cursor is the last revision delivered, never the seq');
        $p2 = $this->chatPoll($webB, 'team', $p1['open']['after'], 7);
        self::assertSame([50, false], [count($p2['open']['msgs']), $p2['open']['more']]);
        $texts = array_column([...$p1['open']['msgs'], ...$p2['open']['msgs']], 't');
        self::assertSame(array_map(static fn (int $i): string => "m {$i}", range(1, 150)), $texts, 'none skipped, none twice');
        $p3 = $this->chatPoll($webB, 'team', $p2['open']['after'], 7);
        self::assertSame([], $p3['open']['msgs']);
        // "Show earlier": 30 at a time by number
        $h = self::json($this->chatPost($webB, '/ui/chat/history', ['c' => 'team', 'gen' => '7']));
        self::assertSame([30, true, 122], [count($h['msgs']), $h['more'], $h['msgs'][0]['n']]);
        $e = self::json($this->chatPost($webB, '/ui/chat/history', ['c' => 'team', 'gen' => '7', 'before' => '122']));
        self::assertSame([92, 121], [$e['msgs'][0]['n'], end($e['msgs'])['n']]);
        self::assertArrayNotHasKey('after', $e, 'paging back never moves the poll\'s cursor');
    }

    public function testOneSnapshotAndNeverATransactionOnAConnectionThatHoldsOne(): void
    {
        $a = $this->person('viewer', 'Ann');
        $this->chatSend($this->in($a), 'team', 'one');
        $other = TestDb::connect();
        $seen = ChatPoll::snapshot(self::$db, static function () use ($other): array {
            $before = (int) self::$db->value('SELECT COUNT(*) FROM chat_message');
            $other->exec("UPDATE chat_conversation SET seq = seq + 1000 WHERE team_one = 1"); // committed by another connection meanwhile
            return [$before, (int) self::$db->value('SELECT seq FROM chat_conversation WHERE team_one = 1')];
        });
        self::assertSame(1, $seen[0]);
        self::assertLessThan(1000, $seen[1], 'REPEATABLE READ for the snapshot: the other commit is not seen inside it (CH12)');
        self::assertGreaterThan(1000, (int) self::$db->value('SELECT seq FROM chat_conversation WHERE team_one = 1'));
        // inside a caller's open transaction: refused, and the caller's transaction is untouched (lesson 62)
        self::$db->pdo()->beginTransaction();
        self::$db->exec("UPDATE chat_conversation SET seq = 5 WHERE team_one = 1");
        try {
            ChatPoll::snapshot(self::$db, static fn (): int => 1);
            self::fail('refused');
        } catch (CwException $e) {
            self::assertSame('chat_busy', $e->errorCode);
        }
        self::assertTrue(self::$db->inTransaction());
        self::$db->pdo()->rollBack();
        self::assertGreaterThan(1000, (int) self::$db->value('SELECT seq FROM chat_conversation WHERE team_one = 1'), 'the caller\'s rollback still works');
    }

    public function testChatModeOffEveryRouteRefusesAndTheFileIsNotFound(): void
    {
        $a = $this->person('viewer', 'Ann');
        $web = $this->in($a);
        $m = $this->chatSend($web, 'team', 'Before off', ['path' => $this->tmpFile(self::pdfBytes()), 'name' => 'a.pdf'])['j']['msg'];
        self::chatSetting('chat.mode', '"off"');
        $t = $this->chatToken($web);
        foreach (\CW\Ui\Controller\ChatController::ROUTES as [$method, $path]) {
            if ($path === '/ui/chat/file') {
                self::assertSame(404, $web->get($path, ['t' => bin2hex(random_bytes(16))])->status);
                continue;
            }
            $r = $method === 'GET' ? $web->get($path) : $web->post($path, ['csrf' => $t, 'c' => 'team', 'k' => bin2hex(random_bytes(16)), 'text' => 'x', 'm' => $m['p'], 'r' => '1', 'n' => 'PO-000001']);
            self::assertSame([200, '{"mode":"off"}'], [$r->status, $r->body], "{$method} {$path}");
        }
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM chat_message'), 'nothing done while off');
        self::assertSame(0, (new \DOMXPath($web->get('/ui/password')->dom()))->query('//*[@data-chat]')->length, 'no bubble while off');
        self::chatSetting('chat.mode', '"on"');
        self::assertSame(1, (new \DOMXPath($web->get('/ui/password')->dom()))->query('//*[@data-chat]')->length, 'back on: everything comes back');
        self::assertSame(200, $this->fetchFile($web, $m['f']['k'])->status);
    }

    /** @return int a draft purchase order */
    private function draftOrder(int $buyer): int
    {
        $sup = new Suppliers(self::$db);
        $s = $sup->create(Caller::staff($buyer), ['name' => 'Chat Test Supplies', 'address_line1' => '4 Bridge Street', 'city' => 'Birmingham', 'postcode' => 'B1 1AA',
            'email' => 'sales@chattest.example', 'payment_terms' => '30 days', 'dd_checked_on' => gmdate('Y-m-d', time() - 7 * 86400), 'dd_checked_by' => (string) $buyer,
            'dd_next_review_on' => gmdate('Y-m-d', time() + 365 * 86400)]);
        $s = $sup->requestActivation(Caller::staff($buyer), (int) $s['id'], (int) $s['version']);
        $task = (int) self::$db->value("SELECT id FROM review_task WHERE subject_type = 'supplier' AND subject_id = ? AND state = 'open'", [(int) $s['id']]);
        $s = $sup->approve(Caller::staff($this->uiUser('reviewer')['id']), $task, null);
        $pos = new PurchaseOrders(self::$db, new Documents(self::$db, DocumentHandlers::all(self::$db)));
        return $pos->createDraft(Caller::staff($buyer), (int) $s['id'], [])->id;
    }

    public function testTheLivePollCarriesTheChatAndTellsOffFromFailed(): void
    {
        $saved = (string) self::$db->value("SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = 'live.mode'");
        self::$db->exec("UPDATE app_setting SET value_json = CAST('\"presence\"' AS JSON) WHERE setting_key = 'live.mode'");
        try {
            $buyer = $this->person('buyer', 'Bea');
            $other = $this->person('viewer', 'Olu');
            $id = $this->draftOrder($buyer['id']);
            $web = $this->in($buyer);
            $this->chatSend($this->in($other), 'p' . $buyer['id'], 'Ping on a draft page');
            $live = function (array $extra) use ($web, $id): array {
                $r = $this->chatPost($web, '/ui/purchasing/orders/' . $id . '/live', ['tab' => bin2hex(random_bytes(8)), 'v' => '1', 'focus' => '', 'state' => 'active',
                    'typing' => '0', 'active' => '0'] + $extra);
                self::assertSame(200, $r->status, $r->describe() . implode("\n", self::$log));
                return self::json($r);
            };
            self::assertArrayNotHasKey('chat', $live([]), 'not asked: not carried');
            $j = $live(['chat' => '1', 'chat_c' => 'p' . $other['id'], 'chat_after' => '0', 'chat_gen' => '3']);
            self::assertSame(['on', 3, $buyer['id']], [$j['chat']['mode'], $j['chat']['gen'], $j['chat']['me']]);
            self::assertSame(['Ping on a draft page'], array_column($j['chat']['open']['msgs'], 't'));
            self::assertSame(1, $j['chat']['unread']);
            self::chatSetting('chat.mode', '"off"');
            self::assertSame(['mode' => 'off'], $live(['chat' => '1', 'chat_c' => '', 'chat_after' => '0', 'chat_gen' => '3'])['chat']);
            self::chatSetting('chat.mode', '"on"');
            self::$db->exec('RENAME TABLE chat_read TO chat_read_away');
            try {
                $f = $live(['chat' => '1', 'chat_c' => '', 'chat_after' => '0', 'chat_gen' => '3']);
                self::assertSame(['error' => 'chat_failed', 'status' => 500], $f['chat'], 'a chat part that fails never breaks the live poll (its status kept: round 2, #18)');
                self::assertArrayHasKey('here', $f, 'the live part answered as ever');
            } finally {
                self::$db->exec('RENAME TABLE chat_read_away TO chat_read');
            }
            self::assertSame(['error' => 'chat_bad', 'status' => 400], $live(['chat' => '1', 'chat_c' => 'room', 'chat_after' => '0', 'chat_gen' => '3'])['chat'],
                'the refusal keeps the status a poll of its own would have answered, so the page wipes as it would there (round 2, #18)');
            self::$db->exec("UPDATE staff_user SET email = CONCAT('gone-', id, '@cw.invalid') WHERE id = ?", [$buyer['id']]); // no longer a chat person
            self::assertSame(['error' => 'chat_not_person', 'status' => 403], $live(['chat' => '1', 'chat_c' => '', 'chat_after' => '0', 'chat_gen' => '3'])['chat']);
        } finally {
            self::$db->exec("UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = 'live.mode'", [$saved]);
        }
    }

    public function testPassiveRequestsNeverKeepAPersonSignedIn(): void
    {
        $a = $this->person('viewer', 'Ann');
        $b = $this->person('viewer', 'Ben');
        $webA = $this->in($a);
        $webB = $this->in($b);
        $sid = hash('sha256', (string) $webB->cookies['cw_session']);
        $m = $this->chatSend($webA, 'p' . $b['id'], 'Incoming', ['path' => $this->tmpFile(self::pngBytes()), 'name' => 'p.png'])['j']['msg'];
        $t = $this->chatToken($webB);
        self::$db->exec('UPDATE staff_session SET last_seen_at = NOW(6) - INTERVAL 20 MINUTE WHERE id = ?', [$sid]);
        $seen = (string) self::$db->value('SELECT last_seen_at FROM staff_session WHERE id = ?', [$sid]);
        // the poll, the people, the history, the read marker, the photo's ticket and the photo: the page's own requests move nothing
        $webB->post('/ui/chat/poll', ['csrf' => $t, 'c' => 'p' . $a['id'], 'after' => '0', 'gen' => '1']);
        $webB->get('/ui/chat/people');
        $webB->post('/ui/chat/history', ['csrf' => $t, 'c' => 'p' . $a['id'], 'gen' => '1']);
        $webB->post('/ui/chat/read', ['csrf' => $t, 'c' => 'p' . $a['id'], 'n' => '1']);
        $tk = self::json($webB->post('/ui/chat/ticket', ['csrf' => $t, 'k' => $m['f']['k'], 'v' => \CW\Chat\ChatFiles::canThumb() ? 'thumb' : '']))['tickets'];
        self::assertSame(200, $webB->get('/ui/chat/file', ['t' => (string) ($tk[$m['f']['k']] ?? '')])->status);
        self::assertSame($seen, (string) self::$db->value('SELECT last_seen_at FROM staff_session WHERE id = ?', [$sid]), 'still 20 minutes ago');
        // messages keep arriving and the page keeps polling: past the idle limit the person is signed out all the same (H2)
        self::$db->exec('UPDATE staff_session SET last_seen_at = NOW(6) - INTERVAL 31 MINUTE WHERE id = ?', [$sid]);
        $this->chatSend($webA, 'p' . $b['id'], 'Still coming');
        $out = $webB->post('/ui/chat/poll', ['csrf' => $t, 'c' => '', 'after' => '0', 'gen' => '1']);
        self::assertSame([401, '{"signed_out":true}'], [$out->status, $out->body]);
        // active=1 (a real chat gesture) and a send do move it
        $webC = $this->in($b);
        $sid2 = hash('sha256', (string) $webC->cookies['cw_session']);
        $t2 = $this->chatToken($webC);
        self::$db->exec('UPDATE staff_session SET last_seen_at = NOW(6) - INTERVAL 20 MINUTE WHERE id = ?', [$sid2]);
        $webC->post('/ui/chat/poll', ['csrf' => $t2, 'c' => '', 'after' => '0', 'gen' => '1', 'active' => '1']);
        self::assertGreaterThan(-60, (int) self::$db->value('SELECT TIMESTAMPDIFF(SECOND, NOW(6), last_seen_at) FROM staff_session WHERE id = ?', [$sid2]));
    }
}
