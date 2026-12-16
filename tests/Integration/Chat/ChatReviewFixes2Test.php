<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Chat;

use CW\Chat\ChatFiles;
use CW\Chat\ChatPolicy;
use CW\Chat\ChatPoll;
use CW\Chat\ChatRetention;
use CW\Chat\ChatStore;
use CW\CwException;
use CW\Tests\Support\ChatTestCase;
use CW\Ui\Controller\ChatController;

/**
 * CW-1271 fix round 2: Codex astra's targeted re-read of f2bebc85 (review_final/astra_reread.txt; the lead's FINAL_DECISIONS.md, its last
 * section), the server's half, written red first: #4/#16 (H6) the Office check reads the main part, knows its relationship exactly and
 * refuses a DOCTYPE in any encoding and a type declared twice; #6 raw lists cut before they are split; #13 a sender's allowance taken before any
 * file work; #14 the sweep, the folder look-up and the ticket purge keep to their time and memory; #15 a failed send queues the file it could
 * not remove; #21 the panel's height; #22 the 12 months' cut from the database; #23 no referrer from any answer of the file route. (#5: the
 * race tests in ChatRaceTest; #18: ChatPollTest; the page's half: tools/chat/js/run_chat.js.)
 */
final class ChatReviewFixes2Test extends ChatTestCase
{
    private const CT = 'http://schemas.openxmlformats.org/package/2006/content-types';
    private const REL = 'http://schemas.openxmlformats.org/package/2006/relationships';
    private const OFFICE_DOC = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument';
    private const STRICT_DOC = 'http://purl.oclc.org/ooxml/officeDocument/relationships/officeDocument';
    private const WB = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml';
    private const DOC = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml';
    private const SML = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const WML = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    protected function tearDown(): void
    {
        ChatController::$beforeSend = null;
        ChatFiles::$freeSpace = null;
        parent::tearDown();
    }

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

    /** UTF-16 (little end first, with its mark) of an XML text that says so. */
    private static function utf16(string $xml): string
    {
        return "\xFF\xFE" . mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8');
    }

    /**
     * A workbook package (made up): its parts list, its package relationship, its main part; each can be given.
     *
     * @param array{ct?: string, types?: string, rels?: string, relType?: string, main?: string, parts?: array<string, string>} $o
     */
    private function pkg(array $o = []): string
    {
        $ct = $o['ct'] ?? ('<?xml version="1.0" encoding="UTF-8"?><Types xmlns="' . self::CT . '">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="' . self::WB . '"/>' . ($o['types'] ?? '') . '</Types>');
        $rels = $o['rels'] ?? ('<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="' . self::REL . '"><Relationship Id="rId1" Type="'
            . ($o['relType'] ?? self::OFFICE_DOC) . '" Target="xl/workbook.xml"/></Relationships>');
        $main = $o['main'] ?? '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="' . self::SML . '"><sheets/></workbook>';
        return $this->zip(['[Content_Types].xml' => $ct, '_rels/.rels' => $rels, 'xl/workbook.xml' => $main] + ($o['parts'] ?? []));
    }

    /** A document package (made up) with $body inside its main part. */
    private function docx(string $body = '<w:p/>'): string
    {
        return $this->zip(['[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="' . self::CT . '">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/word/document.xml" ContentType="' . self::DOC . '"/></Types>',
            '_rels/.rels' => '<?xml version="1.0"?><Relationships xmlns="' . self::REL . '"><Relationship Id="rId1" Type="' . self::OFFICE_DOC . '" Target="word/document.xml"/></Relationships>',
            'word/document.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:w="' . self::WML . '"><w:body>' . $body . '</w:body></w:document>']);
    }

    /** #4, #16 (H6): the main part is read (root and namespace of its type), the relationship known exactly, any DOCTYPE and any double declaration refused. */
    public function testH6TheMainPartIsReadTheRelationshipIsExactAndNoDoctypeInAnyEncoding(): void
    {
        self::assertSame(ChatFiles::XLSX, ChatFiles::classify($this->pkg(), 'clean.xlsx')['mime']);
        self::assertSame(ChatFiles::XLSX, ChatFiles::classify($this->pkg(['relType' => self::STRICT_DOC,
            'main' => '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://purl.oclc.org/ooxml/spreadsheetml/main"/>']), 'strict.xlsx')['mime'], 'strict Open XML');
        self::assertSame(ChatFiles::XLSX, ChatFiles::classify($this->pkg(['ct' => self::utf16('<?xml version="1.0" encoding="UTF-16"?><Types xmlns="' . self::CT . '">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="' . self::WB . '"/></Types>')]), 'utf16.xlsx')['mime'], 'a parts list in UTF-16 is fine');
        self::assertSame(ChatFiles::DOCX, ChatFiles::classify($this->docx(), 'd.docx')['mime']);
        $big = $this->docx('<w:p><w:r><w:t>' . bin2hex(random_bytes(1_600_000)) . '</w:t></w:r></w:p>');
        self::assertSame(ChatFiles::DOCX, ChatFiles::classify($big, 'big.docx')['mime'], 'a long document (3 MB of text) is read only as far as its root');
        $doctype = '<!DOCTYPE x [<!ENTITY a "made up">]>';
        $cases = [
            'an empty main part' => $this->pkg(['main' => '']),
            'a main part that is not XML' => $this->pkg(['main' => 'made up words']),
            'the root of a document in a workbook' => $this->pkg(['main' => '<?xml version="1.0"?><document xmlns="' . self::WML . '"/>']),
            'a workbook root with no namespace' => $this->pkg(['main' => '<workbook/>']),
            'a workbook root in another namespace' => $this->pkg(['main' => '<workbook xmlns="urn:made-up"/>']),
            'a relationship that only ends like the main one' => $this->pkg(['relType' => 'http://example.com/made-up/officeDocument']),
            'the main relationship in another case' => $this->pkg(['relType' => 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/OfficeDocument']),
            'a DOCTYPE in the main part' => $this->pkg(['main' => '<?xml version="1.0" encoding="UTF-8"?>' . $doctype . '<workbook xmlns="' . self::SML . '"/>']),
            'a DOCTYPE in the main part, in UTF-16' => $this->pkg(['main' => self::utf16('<?xml version="1.0" encoding="UTF-16"?>' . $doctype . '<workbook xmlns="' . self::SML . '"/>')]),
            'a DOCTYPE in the parts list, in UTF-16' => $this->pkg(['ct' => self::utf16('<?xml version="1.0" encoding="UTF-16"?>' . $doctype . '<Types xmlns="' . self::CT . '">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="' . self::WB . '"/></Types>')]),
            'a DOCTYPE in the relationships, in UTF-16' => $this->pkg(['rels' => self::utf16('<?xml version="1.0" encoding="UTF-16"?>' . $doctype . '<Relationships xmlns="' . self::REL
                . '"><Relationship Id="rId1" Type="' . self::OFFICE_DOC . '" Target="xl/workbook.xml"/></Relationships>')]),
            'a parts list in Latin-1' => $this->pkg(['ct' => '<?xml version="1.0" encoding="ISO-8859-1"?><Types xmlns="' . self::CT . '">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="' . self::WB . '"/></Types>']),
            'a Default declared twice' => $this->pkg(['types' => '<Default Extension="XML" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>']),
            'an Override declared twice' => $this->pkg(['types' => '<Override PartName="xl/workbook.xml" ContentType="' . self::WB . '"/>']),
        ];
        foreach ($cases as $what => $path) {
            try {
                ChatFiles::classify($path, 'x.xlsx');
                self::fail("{$what}: refused");
            } catch (CwException $e) {
                self::assertContains($e->errorCode, ['chat_type', 'chat_type_macro'], $what);
            }
        }
    }

    /** #6: a raw list is cut at its limit while it is read: 200,000 ids or tokens are never all split into memory. */
    public function testRawListsAreCutAtTheirLimitBeforeTheyAreSplit(): void
    {
        $raw = implode(',', range(1, 200_000));
        memory_reset_peak_usage();
        $base = memory_get_usage();
        $ids = ChatStore::ids($raw);
        $peak = memory_get_peak_usage() - $base;
        self::assertSame(range(1, 20), $ids);
        self::assertLessThan(262_144, $peak, 'the mention ids were cut while read, not after an array of 200,000');
        $tokens = rtrim(str_repeat(str_repeat('a', 32) . ',', 100_000), ',');
        memory_reset_peak_usage();
        $base = memory_get_usage();
        $first = ChatPolicy::split($tokens, 40);
        $peak = memory_get_peak_usage() - $base;
        self::assertCount(40, $first);
        self::assertLessThan(262_144, $peak, 'the ticket tokens too');
        self::assertSame(['3', '7'], ChatPolicy::split(' 3 , ,7,', 40), 'trimmed, empty pieces dropped');
        self::assertSame([], ChatPolicy::split(null, 40));
    }

    /**
     * #13: a sender's allowance is taken before any file work: at the minute's 29th send, two uploads at once: the second is refused before it
     * copies anything, and the first goes in.
     */
    public function testTwoUploadsAtTheMinutesLastSendOnlyOneDoesTheFileWork(): void
    {
        $a = $this->person('viewer', 'Ann');
        $web = $this->in($a);
        $web2 = $this->in($a);
        $store = new ChatStore(self::$db, str_repeat('k', 32));
        for ($i = 0; $i < ChatPolicy::FLOOD_PER_MINUTE - 1; $i++) {
            $store->send($a['id'], 'team', "n {$i}", null, bin2hex(random_bytes(16)), [], str_repeat("\0", 32));
        }
        $second = null;
        $filesWhileSecond = -1;
        ChatController::$beforeSend = function () use ($web2, &$second, &$filesWhileSecond): void {
            ChatController::$beforeSend = null;
            $before = count(glob($this->chatDir . '/chat-*') ?: []);
            $second = $this->chatSend($web2, 'team', '', ['path' => $this->tmpFile(self::pdfBytes() . "% second\n"), 'name' => 'b.pdf']);
            $filesWhileSecond = count(glob($this->chatDir . '/chat-*') ?: []) - $before;
        };
        $first = $this->chatSend($web, 'team', '', ['path' => $this->tmpFile(self::pdfBytes()), 'name' => 'a.pdf']);
        self::assertIsArray($second);
        self::assertSame([429, 'chat_flood'], [$second['r']->status, $second['j']['error'] ?? null], 'the second upload: refused');
        self::assertSame(0, $filesWhileSecond, 'the second upload copied nothing');
        self::assertSame(200, $first['r']->status, $first['r']->describe());
        self::assertSame(ChatPolicy::FLOOD_PER_MINUTE, (int) self::$db->value('SELECT COUNT(*) FROM chat_message WHERE sender_id = ?', [$a['id']]));
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM chat_upload'), 'no allowance left behind');
    }

    /** #13: an allowance is given back when its send fails (a refused file), so the minute's last send still goes. */
    public function testAnAllowanceIsGivenBackWhenItsSendFails(): void
    {
        $a = $this->person('viewer', 'Ann');
        $web = $this->in($a);
        $store = new ChatStore(self::$db, str_repeat('k', 32));
        for ($i = 0; $i < ChatPolicy::FLOOD_PER_MINUTE - 1; $i++) {
            $store->send($a['id'], 'team', "n {$i}", null, bin2hex(random_bytes(16)), [], str_repeat("\0", 32));
        }
        $bad = $this->chatSend($web, 'team', '', ['path' => $this->tmpFile("#!/bin/sh\necho made-up\n"), 'name' => 'x.sh']);
        self::assertSame([415, 'chat_type'], [$bad['r']->status, $bad['j']['error'] ?? null]);
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM chat_upload'));
        self::assertSame(200, $this->chatSend($web, 'team', 'the last of the minute')['r']->status);
        self::assertSame(429, $this->chatSend($web, 'team', 'one too many')['r']->status);
    }

    /** #14: the sweep looks at the clock as it reads the folder, not only after 500 names it may take: a long run of old .part files stops in time. */
    public function testTheSweepLooksAtTheClockWhateverItFinds(): void
    {
        for ($i = 0; $i < 200; $i++) {
            $f = $this->chatDir . '/chat-' . bin2hex(random_bytes(16)) . '.part';
            file_put_contents($f, 'x');
            touch($f, time() - 2 * 86400);
        }
        $calls = 0;
        $r = ChatFiles::sweep(self::$db, $this->chatDir, time(), static function () use (&$calls): int {
            return ++$calls <= 1 ? 0 : 10; // in time at the start, out of time from then on
        }, 5);
        self::assertFalse($r['done']);
        self::assertLessThan(200, $r['removed'], 'stopped once out of time');
        self::assertNotSame([], glob($this->chatDir . '/chat-*.part') ?: [], 'the rest waits for the next night');
    }

    /** #14: the folder is read as a stream when a name's state must be looked up (never the whole listing in memory). */
    public function testAMissingNameIsLookedUpWithoutListingTheWholeFolder(): void
    {
        for ($i = 0; $i < 5000; $i++) {
            touch($this->chatDir . '/chat-' . bin2hex(random_bytes(16)));
        }
        $missing = 'chat-' . str_repeat('0', 32);
        memory_reset_peak_usage();
        $base = memory_get_usage();
        $gone = ChatFiles::drop($this->chatDir, [$missing]);
        $peak = memory_get_peak_usage() - $base;
        self::assertSame([$missing], $gone, 'listed and not there: gone');
        self::assertLessThan(131_072, $peak, 'the 5,000 names were never held at once');
        $kept = 'chat-' . str_repeat('1', 32);
        mkdir($this->chatDir . '/' . $kept, 0700); // a name unlink cannot take
        try {
            self::assertSame([], ChatFiles::drop($this->chatDir, [$kept]));
        } finally {
            rmdir($this->chatDir . '/' . $kept);
        }
    }

    /** #14: old tickets go in timed chunks: out of time, none are deleted; in time, all of them. */
    public function testOldTicketsArePurgedInTimedChunks(): void
    {
        $a = $this->person('viewer', 'Ann');
        $run = bin2hex(random_bytes(4));
        for ($chunk = 0; $chunk < 5; $chunk++) {
            $rows = [];
            $params = [];
            for ($i = 0; $i < 500; $i++) {
                $rows[] = '(UNHEX(SHA2(?, 256)), ?, ?, 0, NOW(6) - INTERVAL 2 HOUR, NOW(6) - INTERVAL 2 HOUR)';
                array_push($params, $run . '-' . $chunk . '-' . $i, $a['id'], str_repeat('a', 32));
            }
            self::$db->exec('INSERT INTO chat_ticket (ticket_hash, staff_user_id, file_token, thumb, expires_at, created_at) VALUES ' . implode(', ', $rows), $params);
        }
        ChatRetention::run(self::$db, 1000, 1000, static fn (): int => 5000, false, $this->chatDir); // out of time from the start
        self::assertSame(2500, (int) self::$db->value('SELECT COUNT(*) FROM chat_ticket'), 'out of time: no unbounded delete');
        self::assertSame(0, ChatRetention::run(self::$db, 1000, (int) hrtime(true) + 60_000_000_000, static fn (): int => (int) hrtime(true), false, $this->chatDir)['chat_messages']['removed']);
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM chat_ticket'));
    }

    /** #15: a send that fails after its file was stored, whose file cannot be unlinked: the name and its bytes are queued before the reservation goes. */
    public function testAFailedSendQueuesTheFileItCouldNotRemove(): void
    {
        $a = $this->person('viewer', 'Ann');
        $web = $this->in($a);
        $parked = null;
        ChatController::$beforeSend = function () use (&$parked): void {
            ChatController::$beforeSend = null;
            $files = glob($this->chatDir . '/chat-*') ?: [];
            $parked = (string) ($files[0] ?? '');
            // the stored name becomes one unlink cannot remove (a folder holding a file)
            unlink($parked);
            mkdir($parked, 0700);
            file_put_contents($parked . '/x', 'x');
            throw new \RuntimeException('the send fails after its file was stored');
        };
        try {
            $r = $this->chatSend($web, 'team', 'with a file', ['path' => $this->tmpFile(self::pdfBytes()), 'name' => 'a.pdf']);
            self::assertSame(500, $r['r']->status);
            self::assertNotNull($parked);
            self::assertSame([['stored_as' => basename((string) $parked), 'bytes' => strlen(self::pdfBytes())]],
                array_map(static fn (array $g): array => ['stored_as' => (string) $g['stored_as'], 'bytes' => (int) $g['bytes']],
                    self::$db->all('SELECT stored_as, bytes FROM chat_file_gone')), 'queued with its bytes: still counted, unlinked later');
            self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM chat_upload'), 'the reservation then goes');
        } finally {
            if (is_string($parked) && $parked !== '' && is_dir($parked)) {
                @unlink($parked . '/x');
                @rmdir($parked);
            }
        }
    }

    /** #21: the panel's height leaves room for the lift (a floating bar never pushes its header off the screen). */
    public function testThePanelsHeightLeavesRoomForTheLift(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 3) . '/public/ui/assets/app.css');
        self::assertSame(1, preg_match('/^\.chat-panel \{([^}]*)\}/m', $css, $m));
        self::assertMatchesRegularExpression('/(^|;)\s*height:[^;]*var\(--chat-lift, 0px\)/', $m[1]);
        self::assertMatchesRegularExpression('/max-height:[^;]*var\(--chat-lift, 0px\)/', $m[1]);
    }

    /** #22: where the 12 months begin is the database's own sum (on 29 February MySQL says 28 February a year before, PHP 1 March). */
    public function testTheTwelveMonthsCutIsTheDatabasesOwn(): void
    {
        $a = $this->person('viewer', 'Ann');
        self::$db->exec("SET timestamp = UNIX_TIMESTAMP('2028-02-29 12:00:00')");
        try {
            $now = (int) self::$db->value('SELECT UNIX_TIMESTAMP()');
            $want = (int) self::$db->value('SELECT UNIX_TIMESTAMP(NOW(6) - INTERVAL ' . ChatPolicy::KEEP_MONTHS . ' MONTH)');
            $p = ChatPoll::answer(self::$db, $a['id'], ['c' => null, 'after' => 0, 'gen' => 1], ChatPolicy::settings(self::$db));
            $h = ChatPoll::history(self::$db, $a['id'], 'team', null, 1);
        } finally {
            self::$db->exec('SET timestamp = DEFAULT');
        }
        self::assertSame($want, $p['cut']);
        self::assertSame($want, $h['cut']);
        self::assertNotSame((new \DateTimeImmutable('@' . $now))->modify('-12 months')->getTimestamp(), $want, 'PHP\'s own sum would differ on this day');
    }

    /**
     * Live 16 Dec 2026 (chat.mode on 16:06 UK): staff whose session idle limit is 30 days (session.idle_minutes 43200) got 2,592,000,000 ms as
     * the page's privacy time, above the longest timer a browser keeps (2^31 - 1 ms): the browser fired it at once and the chat wiped itself
     * before its first poll. The privacy time is capped at that longest timer; a usual limit is unchanged.
     */
    public function testThePrivacyTimeNeverPassesTheBrowsersLongestTimer(): void
    {
        $u = $this->person('buyer', 'Bea');
        $who = new \CW\Auth\StaffIdentity((int) $u['id'], 'bea@cw.test', 'Bea', ['buyer'], false, str_repeat('a', 64));
        self::assertSame(1_800_000, \CW\Chat\ChatWidget::frame(self::$db, $who, 1800)['privacy_ms'] ?? null, 'the usual 30 minutes, unchanged');
        self::assertSame(86_400_000, \CW\Chat\ChatWidget::frame(self::$db, $who, 1440 * 60)['privacy_ms'] ?? null, 'a day, unchanged');
        self::assertSame(2_147_483_647, \CW\Chat\ChatWidget::frame(self::$db, $who, 43_200 * 60)['privacy_ms'] ?? null, '30 days: the longest timer');
        $saved = (string) self::$db->value("SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = 'session.idle_minutes'");
        self::$db->exec("UPDATE app_setting SET value_json = CAST('43200' AS JSON) WHERE setting_key = 'session.idle_minutes'");
        try {
            $page = $this->in($u)->get('/ui/');
            self::assertSame(200, $page->status);
            self::assertSame(1, preg_match('/data-chat-privacy-ms="([0-9]+)"/', $page->body, $m), 'the widget is drawn');
            self::assertLessThanOrEqual(2_147_483_647, (int) $m[1], 'the page never gets a privacy time a browser fires at once');
        } finally {
            self::$db->exec('UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = \'session.idle_minutes\'', [$saved]);
        }
    }

    /** #23: every answer of the file route keeps the ticket out of the next page's referrer, a refusal too. */
    public function testEveryAnswerOfTheFileRouteSaysNoReferrer(): void
    {
        $a = $this->person('viewer', 'Ann');
        $web = $this->in($a);
        foreach (['an unknown ticket' => bin2hex(random_bytes(16)), 'not a ticket' => 'made-up'] as $what => $t) {
            $r = $web->get('/ui/chat/file', ['t' => $t]);
            self::assertSame(404, $r->status, $what);
            self::assertSame(['no-referrer'], $r->headerValues('referrer-policy'), $what);
        }
        self::chatSetting('chat.mode', '"off"');
        $r = $web->get('/ui/chat/file', ['t' => bin2hex(random_bytes(16))]);
        self::assertSame(['no-referrer'], $r->headerValues('referrer-policy'), 'chat.mode off');
        self::chatSetting('chat.mode', '"on"');
        $r = $this->browser()->get('/ui/chat/file', ['t' => bin2hex(random_bytes(16))]);
        self::assertSame(401, $r->status);
        self::assertSame(['no-referrer'], $r->headerValues('referrer-policy'), 'signed out');
    }
}
