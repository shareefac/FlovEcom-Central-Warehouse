<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Chat;

use CW\Chat\ChatFiles;
use CW\Chat\ChatRetention;
use CW\CwException;
use CW\Tests\Support\ChatTestCase;
use CW\Ui\Controller\ChatController;

/**
 * CW-1271, the final review of b3a581b7 (Codex astra, review_final/astra_final.txt; the lead's FINAL_DECISIONS.md), the server's half, written
 * red first: H5 download tickets, H6 the Office check, M11-M17, M20, M21, L24, L25. (The page's half: tools/chat/js/run_chat.js.)
 */
final class ChatReviewFixesTest extends ChatTestCase
{
    protected function tearDown(): void
    {
        ChatController::$beforeSend = null;
        ChatFiles::$freeSpace = null;
        parent::tearDown();
    }

    /** H5: no stable file token in any address: a single-use, per-person ticket of 60 seconds, asked by a POST. */
    public function testH5FilesAreServedOnlyBySingleUseTicketsOfTheirOwnPerson(): void
    {
        $a = $this->person('viewer', 'Ann');
        $b = $this->person('viewer', 'Ben');
        $webA = $this->in($a);
        $webB = $this->in($b);
        $m = $this->chatSend($webA, 'p' . $b['id'], 'a file', ['path' => $this->tmpFile(self::pdfBytes()), 'name' => 'p.pdf'])['j']['msg'];
        $token = $m['f']['k'];
        self::assertSame(404, $webB->get('/ui/chat/file', ['t' => $token])->status, 'the file\'s own token is no address');
        $r = $this->chatPost($webB, '/ui/chat/ticket', ['k' => $token, 'v' => '']);
        $ticket = self::json($r)['tickets'][$token] ?? '';
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $ticket);
        self::assertNotSame($token, $ticket);
        self::assertSame(404, $webA->get('/ui/chat/file', ['t' => $ticket])->status, 'another person\'s ticket opens nothing (and is not used up)');
        $f = $webB->get('/ui/chat/file', ['t' => $ticket]);
        self::assertSame([200, self::pdfBytes()], [$f->status, $f->body]);
        self::assertContains('no-referrer', $f->headerValues('referrer-policy'));
        self::assertNotContains('same-origin', $f->headerValues('referrer-policy'), 'the file\'s own policy, never the page\'s');
        self::assertSame(404, $webB->get('/ui/chat/file', ['t' => $ticket])->status, 'used once');
        $old = self::json($this->chatPost($webB, '/ui/chat/ticket', ['k' => $token, 'v' => '']))['tickets'][$token];
        self::$db->exec('UPDATE chat_ticket SET expires_at = NOW(6) - INTERVAL 1 SECOND');
        self::assertSame(404, $webB->get('/ui/chat/file', ['t' => $old])->status, 'past its 60 seconds');
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM chat_ticket WHERE ticket_hash = UNHEX(?)', [$old]), 'only its hash is kept');
        // many at once (a conversation's photos), each its own; the answer is a POST body, the passive kind
        $tk = self::json($this->chatPost($webB, '/ui/chat/ticket', ['k' => $token . ',' . str_repeat('a', 32), 'v' => '']))['tickets'];
        self::assertSame([$token], array_keys($tk), 'a made-up token: no ticket, no word');
        $sid = hash('sha256', (string) $webB->cookies['cw_session']);
        $t = $this->chatToken($webB);
        self::$db->exec('UPDATE staff_session SET last_seen_at = NOW(6) - INTERVAL 20 MINUTE WHERE id = ?', [$sid]);
        $seen = (string) self::$db->value('SELECT last_seen_at FROM staff_session WHERE id = ?', [$sid]);
        $webB->post('/ui/chat/ticket', ['csrf' => $t, 'k' => $token, 'v' => '']);
        self::assertSame($seen, (string) self::$db->value('SELECT last_seen_at FROM staff_session WHERE id = ?', [$sid]), 'passive');
        // the nightly clean-up takes old tickets
        self::$db->exec('UPDATE chat_ticket SET created_at = NOW(6) - INTERVAL 2 HOUR, expires_at = NOW(6) - INTERVAL 2 HOUR');
        ChatRetention::run(self::$db, 1000, (int) hrtime(true) + 60_000_000_000, static fn (): int => (int) hrtime(true), false, $this->chatDir);
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM chat_ticket'));
    }

    private const CT = 'http://schemas.openxmlformats.org/package/2006/content-types';
    private const REL = 'http://schemas.openxmlformats.org/package/2006/relationships';
    private const OFFICE_DOC = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument';
    private const WB = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml';

    /** @param array<string, string> $entries */
    private function zip(array $entries): string
    {
        $p = $this->tmpFile('');
        @unlink($p);
        $z = new \ZipArchive();
        self::assertTrue($z->open($p, \ZipArchive::CREATE) === true);
        foreach ($entries as $n => $b) {
            $z->addFromString($n, $b);
        }
        $z->close();
        return $p;
    }

    /** A clean workbook, plus extra content types, parts and the workbook's relationships. @param array<string, string> $parts */
    private function workbookPkg(string $types = '', array $parts = [], string $wbRels = '', string $prefix = ''): string
    {
        $q = $prefix === '' ? '' : $prefix . ':';
        $ct = '<?xml version="1.0" encoding="UTF-8"?><' . $q . 'Types xmlns' . ($prefix === '' ? '' : ':' . $prefix) . '="' . self::CT . '">'
            . '<' . $q . 'Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><' . $q . 'Default Extension="xml" ContentType="application/xml"/>'
            . '<' . $q . 'Override PartName="/xl/workbook.xml" ContentType="' . self::WB . '"/>'
            . '<' . $q . 'Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . $types . '</' . $q . 'Types>';
        return $this->zip(['[Content_Types].xml' => $ct, '_rels/.rels' => '<?xml version="1.0"?><Relationships xmlns="' . self::REL . '"><Relationship Id="rId1" Type="'
            . self::OFFICE_DOC . '" Target="xl/workbook.xml"/></Relationships>', 'xl/workbook.xml' => '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"/>', 'xl/worksheets/sheet1.xml' => '<worksheet/>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0"?><Relationships xmlns="' . self::REL . '"><Relationship Id="rId1" '
            . 'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>' . $wbRels . '</Relationships>'] + $parts);
    }

    /** H6: namespaces read properly, every relationship read, active and embedded parts refused wherever they are, one real main part. */
    public function testH6TheOfficeCheckReadsNamespacesRelationshipsAndEveryPart(): void
    {
        self::assertSame(ChatFiles::XLSX, ChatFiles::classify($this->workbookPkg(), 'clean.xlsx')['mime']);
        self::assertSame(ChatFiles::XLSX, ChatFiles::classify($this->workbookPkg('', [], '', 'ct'), 'prefixed.xlsx')['mime'], 'a prefixed declaration is read');
        $ole = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 504);
        $cases = [
            'a macro type under a prefixed declaration' => [$this->workbookPkg('<ct:Override PartName="/xl/odd.bin" ContentType="application/vnd.ms-office.vbaProject"/>', ['xl/odd.bin' => $ole], '', 'ct'), 'chat_type_macro'],
            'an OLE object at an ordinary name' => [$this->workbookPkg('<Override PartName="/xl/media/image9.png" ContentType="application/vnd.openxmlformats-officedocument.oleObject"/>',
                ['xl/media/image9.png' => $ole]), 'chat_type_macro'],
            'an embedded object by its relationship only' => [$this->workbookPkg('<Default Extension="dat" ContentType="application/octet-stream"/>', ['xl/zz/x.dat' => $ole],
                '<Relationship Id="rId9" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/oleObject" Target="zz/x.dat"/>'), 'chat_type_macro'],
            'an attached template far away' => [$this->workbookPkg('', [], '<Relationship Id="rId9" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/attachedTemplate" '
                . 'Target="file:///c:/t.dotm" TargetMode="External"/>'), 'chat_type_macro'],
            'an image linked from outside' => [$this->workbookPkg('', [], '<Relationship Id="rId9" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" '
                . 'Target="https://example.invalid/x.png" TargetMode="External"/>'), 'chat_type_macro'],
            'an ActiveX control at an odd name' => [$this->workbookPkg('<Override PartName="/xl/ctl/a.xml" ContentType="application/vnd.ms-office.activeX+xml"/>', ['xl/ctl/a.xml' => '<ax/>']),
                'chat_type_macro'],
            'a type outside the allowed list' => [$this->workbookPkg('<Override PartName="/xl/x.js" ContentType="application/javascript"/>', ['xl/x.js' => 'alert(1)']), 'chat_type'],
            'a part with no type' => [$this->workbookPkg('', ['xl/mystery.zzz' => 'x']), 'chat_type'],
            'an embedded workbook' => [$this->workbookPkg('<Override PartName="/xl/inner.xlsx" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"/>',
                ['xl/inner.xlsx' => 'PK']), 'chat_type_macro'],
        ];
        foreach ($cases as $what => [$path, $code]) {
            try {
                ChatFiles::classify($path, 'x.xlsx');
                self::fail("{$what}: refused");
            } catch (CwException $e) {
                self::assertSame($code, $e->errorCode, $what);
            }
        }
        // the main part is the one the package's relationship names, of the main type
        $wrong = $this->zip(['[Content_Types].xml' => '<?xml version="1.0"?><Types xmlns="' . self::CT . '"><Default Extension="xml" ContentType="application/xml"/>'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Override PartName="/xl/workbook.xml" ContentType="' . self::WB . '"/></Types>',
            '_rels/.rels' => '<?xml version="1.0"?><Relationships xmlns="' . self::REL . '"><Relationship Id="rId1" Type="' . self::OFFICE_DOC . '" Target="xl/other.xml"/></Relationships>',
            'xl/workbook.xml' => '<w/>', 'xl/other.xml' => '<o/>']);
        try {
            ChatFiles::classify($wrong, 'x.xlsx');
            self::fail('the package names another main part');
        } catch (CwException $e) {
            self::assertSame('chat_type', $e->errorCode);
        }
    }

    /** M11, L25: labels never depend on the reader's private chats; every message carries its author's label. */
    public function testM11L25LabelsAreTheSameForEveryoneAndMessagesNameTheirAuthor(): void
    {
        $sam = $this->person('viewer', 'Sam');
        $oldSam = $this->person('viewer', 'Sam');
        $ann = $this->person('viewer', 'Ann');
        $ben = $this->person('viewer', 'Ben');
        $webOld = $this->in($oldSam);
        $this->chatSend($webOld, 'p' . $ann['id'], 'hi Ann');
        $this->chatSend($webOld, 'team', 'old team words');
        self::$db->exec('UPDATE staff_user SET is_active = 0 WHERE id = ?', [$oldSam['id']]);
        $label = fn (array $who): string => (string) array_column(self::json($this->in($who)->get('/ui/chat/people'))['people'], 'name', 'id')[$sam['id']];
        self::assertSame($label($ann), $label($ben), 'Ann (who chatted with the former Sam) and Ben see the same label');
        $h = self::json($this->chatPost($this->in($ben), '/ui/chat/history', ['c' => 'team', 'gen' => '1']));
        self::assertSame('old team words', $h['msgs'][0]['t']);
        self::assertStringStartsWith('Sam', (string) ($h['msgs'][0]['who'] ?? ''), 'a former person\'s team message keeps its author\'s name');
    }

    /** M12: a replayed send key never brings back a message past its 12 months. */
    public function testM12AReplayNeverReturnsAnExpiredMessage(): void
    {
        $a = $this->person('viewer', 'Ann');
        $web = $this->in($a);
        $key = bin2hex(random_bytes(16));
        $this->chatSend($web, 'team', 'Old words', null, $key);
        self::$db->exec('UPDATE chat_message SET created_at = NOW(6) - INTERVAL 13 MONTH');
        $r = $this->chatSend($web, 'team', 'Old words', null, $key);
        self::assertNotSame(200, $r['r']->status);
        self::assertStringNotContainsString('Old words', $r['r']->body);
    }

    /** M13: the poll says where the 12 months end and every message its time, so a page left open drops what expired. */
    public function testM13ThePollCarriesTheExpiryBoundary(): void
    {
        $a = $this->person('viewer', 'Ann');
        $web = $this->in($a);
        $m = $this->chatSend($web, 'team', 'now')['j']['msg'];
        self::assertIsInt($m['ts'] ?? null);
        $p = $this->chatPoll($web, 'team');
        self::assertIsInt($p['cut'] ?? null);
        self::assertGreaterThan($p['cut'], $m['ts']);
        self::assertEqualsWithDelta(time() - 365 * 86400, $p['cut'], 3 * 86400);
    }

    /** M14: the orphan sweep keeps to the clean-up's time limit, and never takes a name still queued. */
    public function testM14TheSweepKeepsToTheTimeLimit(): void
    {
        $orphans = [];
        for ($i = 0; $i < 3; $i++) {
            $orphans[] = $f = $this->chatDir . '/chat-' . str_repeat(dechex(10 + $i), 32);
            file_put_contents($f, 'x');
            touch($f, time() - 2 * 86400);
        }
        $r = ChatRetention::run(self::$db, 1000, 1000, static fn (): int => 5000, false, $this->chatDir); // out of time from the start
        self::assertFalse($r['chat_files']['done']);
        foreach ($orphans as $f) {
            self::assertFileExists($f, 'out of time: nothing swept');
        }
        $queued = $this->chatDir . '/chat-' . str_repeat('f', 32);
        file_put_contents($queued, 'x');
        touch($queued, time() - 2 * 86400);
        self::$db->exec('INSERT INTO chat_file_gone (stored_as, bytes) VALUES (?, 1)', ['chat-' . str_repeat('f', 32)]);
        ChatRetention::run(self::$db, 1000, (int) hrtime(true) + 60_000_000_000, static fn (): int => (int) hrtime(true), false, $this->chatDir);
        foreach ($orphans as $f) {
            self::assertFileDoesNotExist($f);
        }
        self::assertFileDoesNotExist($queued, 'taken by the queue\'s own timed loop');
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM chat_file_gone'));
    }

    /** M15: a folder its owner cannot enter, a marker that is a link, and an unsure unlink are never taken as fine. */
    public function testM15UnsafeFolderStatesKeepTheirWork(): void
    {
        chmod($this->chatDir, 0600);
        try {
            self::assertSame('chat_folder', ChatFiles::check(self::$db, $this->chatDir), 'no way into the folder');
        } finally {
            chmod($this->chatDir, 0700);
        }
        $marker = $this->chatDir . '/' . ChatFiles::MARKER;
        $real = $this->tmpFile(\CW\Tests\Support\TestDb::name());
        unlink($marker);
        symlink($real, $marker);
        try {
            self::assertSame('chat_folder_unmarked', ChatFiles::check(self::$db, $this->chatDir), 'a marker that is a link');
        } finally {
            unlink($marker);
            file_put_contents($marker, \CW\Tests\Support\TestDb::name());
        }
        // a name whose state cannot be read is kept in the queue (here: a file in a folder the check refuses to touch)
        $name = 'chat-' . str_repeat('9', 32);
        self::assertSame([], ChatFiles::drop('/no/such/chat/folder/' . bin2hex(random_bytes(4)), [$name]), 'the folder itself is not there: unsure, kept');
    }

    /** M16: free space counts the uploads on their way and the files waiting to be unlinked. */
    public function testM16FreeSpaceCountsOutstandingWrites(): void
    {
        $a = $this->person('viewer', 'Ann');
        ChatFiles::$freeSpace = static fn (): float => (float) (2_147_483_648 + 15 * 1_048_576);
        $first = ChatFiles::reserve(self::$db, $this->chatDir, $a['id'], 10 * 1_048_576, 5000);
        self::assertGreaterThan(0, $first);
        try {
            ChatFiles::reserve(self::$db, $this->chatDir, $a['id'], 10 * 1_048_576, 5000);
            self::fail('the second would breach the 2 GiB floor once both are written');
        } catch (CwException $e) {
            self::assertSame('chat_store_full', $e->errorCode);
        }
        ChatFiles::$freeSpace = null;
        self::$db->exec('DELETE FROM chat_upload');
        self::$db->exec('INSERT INTO chat_file_gone (stored_as, bytes) VALUES (?, ?)', ['chat-' . str_repeat('e', 32), 100 * 1_048_576]);
        try {
            ChatFiles::reserve(self::$db, $this->chatDir, $a['id'], 1_048_576, 100);
            self::fail('a file waiting to be unlinked still takes its room');
        } catch (CwException $e) {
            self::assertSame('chat_store_full', $e->errorCode);
        }
    }

    /** M17: a sender over the minute's limit is refused before any file work; the limit holds across rooms. */
    public function testM17TheFloodGuardComesBeforeTheFileWork(): void
    {
        $a = $this->person('viewer', 'Ann');
        $web = $this->in($a);
        $store = new \CW\Chat\ChatStore(self::$db, str_repeat('k', 32));
        for ($i = 0; $i < 30; $i++) {
            $store->send($a['id'], 'team', "n {$i}", null, bin2hex(random_bytes(16)), [], str_repeat("\0", 32));
        }
        $r = $this->chatSend($web, 'team', '', ['path' => $this->tmpFile(self::pdfBytes()), 'name' => 'x.pdf']);
        self::assertSame([429, 'chat_flood'], [$r['r']->status, $r['j']['error'] ?? null]);
        self::assertSame([], glob($this->chatDir . '/chat-*') ?: [], 'no file was copied');
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM chat_upload'));
    }

    /** M20: a passive post whose token is refused never extends the session, even saying active=1. */
    public function testM20ARefusedTokenNeverExtendsASession(): void
    {
        $a = $this->person('viewer', 'Ann');
        $web = $this->in($a);
        $sid = hash('sha256', (string) $web->cookies['cw_session']);
        self::$db->exec('UPDATE staff_session SET last_seen_at = NOW(6) - INTERVAL 20 MINUTE WHERE id = ?', [$sid]);
        $seen = (string) self::$db->value('SELECT last_seen_at FROM staff_session WHERE id = ?', [$sid]);
        $r = $web->post('/ui/chat/poll', ['csrf' => 'not-the-token', 'c' => '', 'after' => '0', 'gen' => '1', 'active' => '1']);
        self::assertSame(403, $r->status);
        self::assertSame($seen, (string) self::$db->value('SELECT last_seen_at FROM staff_session WHERE id = ?', [$sid]), 'not moved');
        $t = $this->chatToken($web);
        self::$db->exec('UPDATE staff_session SET last_seen_at = NOW(6) - INTERVAL 20 MINUTE WHERE id = ?', [$sid]);
        $web->post('/ui/chat/poll', ['csrf' => $t, 'c' => '', 'after' => '0', 'gen' => '1', 'active' => '1']);
        self::assertGreaterThan(-60, (int) self::$db->value('SELECT TIMESTAMPDIFF(SECOND, NOW(6), last_seen_at) FROM staff_session WHERE id = ?', [$sid]),
            'a good token with active=1 still does');
    }

    /** M21: a person switched off while the send waits is not mentioned (checked again under the lock). */
    public function testM21MentionsAreCheckedAgainInsideTheTransaction(): void
    {
        $a = $this->person('viewer', 'Ann');
        $b = $this->person('viewer', 'Ben');
        $web = $this->in($a);
        ChatController::$beforeSend = static function () use ($b): void {
            ChatController::$beforeSend = null;
            self::$db->exec("UPDATE staff_user SET totp_state = 'reset' WHERE id = ?", [$b['id']]);
        };
        $m = $this->chatSend($web, 'team', '@Ben look', null, null, (string) $b['id'])['j']['msg'];
        self::assertNull(self::$db->value('SELECT mentions FROM chat_message WHERE pub = ?', [$m['p']]));
        self::assertSame(0, (int) self::$db->value('SELECT COALESCE(SUM(notify_seq), 0) FROM chat_read WHERE staff_user_id = ?', [$b['id']]));
    }

    /** L24: correcting a typo keeps the message's mentions (an edit has its own picks; the stored ones stay while their label does). */
    public function testL24AnEditKeepsItsValidMentions(): void
    {
        $a = $this->person('viewer', 'Ann');
        $b = $this->person('viewer', 'Ben');
        $web = $this->in($a);
        $m = $this->chatSend($web, 'team', '@Ben lok here', null, null, (string) $b['id'])['j']['msg'];
        $e = self::json($this->chatPost($web, '/ui/chat/edit', ['m' => $m['p'], 'r' => (string) $m['r'], 'text' => '@Ben look here', 'mentions' => '']));
        self::assertSame('@Ben look here', $e['msg']['t']);
        self::assertSame('[' . $b['id'] . ']', (string) self::$db->value('SELECT CAST(mentions AS CHAR) FROM chat_message WHERE pub = ?', [$m['p']]));
        $e2 = self::json($this->chatPost($web, '/ui/chat/edit', ['m' => $m['p'], 'r' => (string) $e['msg']['r'], 'text' => 'look here', 'mentions' => '']));
        self::assertSame('look here', $e2['msg']['t']);
        self::assertNull(self::$db->value('SELECT mentions FROM chat_message WHERE pub = ?', [$m['p']]), 'the label gone: the mention goes');
    }
}
