<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Chat;

use CW\Chat\ChatFiles;
use CW\CwException;
use CW\Tests\Support\ChatTestCase;
use CW\Tests\Support\TestDb;
use CW\Ui\Controller\ChatController;

/**
 * CW-1271 PLAN 2.5-2.7, 7.3 (ChatFilesTest; B1's pinned finfo strings, lesson 60): each allowed type by its bytes, every ZIP opened and
 * checked, the refusals in words, the folder's checks, the download's headers and name, a changed or linked file never served, a lost commit
 * answer keeps its file, thumbnails and a photo too big for one. Every file is made up here.
 */
final class ChatFilesTest extends ChatTestCase
{
    protected function tearDown(): void
    {
        ChatController::$afterSend = null;
        ChatController::$beforeSend = null;
        parent::tearDown();
    }

    private const CT_HEAD = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>';
    private const WB = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml';
    private const DOC = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml';

    /** A made-up ZIP: entries in the order given (name => bytes). @param array<string, string> $entries */
    private function zip(array $entries): string
    {
        $p = $this->tmpFile('');
        @unlink($p);
        $z = new \ZipArchive();
        self::assertTrue($z->open($p, \ZipArchive::CREATE) === true);
        foreach ($entries as $name => $bytes) {
            $z->addFromString($name, $bytes);
        }
        $z->close();
        return $p;
    }

    /** A main part as Office writes its root (CW-1271 fix round 2, H6: the main part is read; its root and namespace must be its type's). */
    private const WB_ROOT = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheets/></workbook>';
    private const DOC_ROOT = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body/></w:document>';

    private const RELS = '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';

    /** The package's own relationship to its main part, as Office writes it. */
    private static function rootRels(string $target): string
    {
        return self::RELS . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="' . $target . '"/></Relationships>';
    }

    /** A workbook as Excel orders it ([Content_Types].xml first), with extra types and parts. @param array<string, string> $parts */
    private function workbook(string $main = self::WB, string $types = '', array $parts = [], bool $libreOrder = false): string
    {
        $ct = self::CT_HEAD . '<Override PartName="/xl/workbook.xml" ContentType="' . $main . '"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>' . $types . '</Types>';
        $wbRels = self::RELS . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>';
        $base = ['_rels/.rels' => self::rootRels('xl/workbook.xml'), 'xl/workbook.xml' => self::WB_ROOT, 'xl/worksheets/sheet1.xml' => '<worksheet/>'];
        $entries = $libreOrder ? ['xl/_rels/workbook.xml.rels' => $wbRels] + $base + $parts + ['[Content_Types].xml' => $ct]
            : ['[Content_Types].xml' => $ct] + $base + ['xl/_rels/workbook.xml.rels' => $wbRels] + $parts;
        return $this->zip($entries);
    }

    public function testEachAllowedTypeByItsBytes(): void
    {
        $w = new \OpenSpout\Writer\XLSX\Writer();
        $openspout = $this->tmpFile('');
        $w->openToFile($openspout);
        $w->addRow(\OpenSpout\Common\Entity\Row::fromValues(['Made-up', 4]));
        $w->close();
        $cases = [
            'openspout xlsx' => [$openspout, 'a.xlsx', 'file', ChatFiles::XLSX],
            'Excel order' => [$this->workbook(), 'b.xlsx', 'file', ChatFiles::XLSX],
            'LibreOffice order' => [$this->workbook(self::WB, '<Default Extension="vml" ContentType="application/vnd.openxmlformats-officedocument.vmlDrawing"/>'
                . '<Override PartName="/xl/comments1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.comments+xml"/>',
                ['xl/comments1.xml' => '<comments/>', 'xl/drawings/vmlDrawing1.vml' => '<xml/>'], true), 'c.xlsx', 'file', ChatFiles::XLSX],
            'docx' => [$this->zip(['[Content_Types].xml' => self::CT_HEAD . '<Override PartName="/word/document.xml" ContentType="' . self::DOC . '"/></Types>',
                '_rels/.rels' => self::rootRels('word/document.xml'), 'word/document.xml' => self::DOC_ROOT]), 'd.docx', 'file', ChatFiles::DOCX],
            'pdf' => [$this->tmpFile(self::pdfBytes()), 'e.pdf', 'file', 'application/pdf'],
            'csv' => [$this->tmpFile("code,qty\nCW-000123,4\n"), 'f.csv', 'file', 'text/csv'],
            'txt' => [$this->tmpFile("A made-up note.\n"), 'g.txt', 'file', 'text/plain'],
            'png' => [$this->tmpFile(self::pngBytes()), 'h.png', 'photo', 'image/png'],
        ];
        if (function_exists('imagejpeg')) {
            $im = imagecreatetruecolor(20, 10);
            ob_start();
            imagejpeg($im);
            $cases['jpeg'] = [$this->tmpFile((string) ob_get_clean()), 'i.jpg', 'photo', 'image/jpeg'];
            ob_start();
            imagewebp($im);
            $cases['webp'] = [$this->tmpFile((string) ob_get_clean()), 'j.webp', 'photo', 'image/webp'];
        }
        foreach ($cases as $what => [$path, $name, $kind, $mime]) {
            $c = ChatFiles::classify($path, $name);
            self::assertSame([$kind, $mime], [$c['kind'], $c['mime']], $what);
        }
        self::assertSame('text/plain', (string) (new \finfo(FILEINFO_MIME_TYPE))->file($cases['csv'][0]), 'B1: finfo calls a CSV plain text');
    }

    public function testEveryDangerousOrUnclearFileIsRefusedInWords(): void
    {
        $ole = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 4088);
        $vba = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 504);
        $cases = [
            'xlsm' => [$this->workbook('application/vnd.ms-excel.sheet.macroEnabled.main+xml'), 'chat_type_macro'],
            'xlsx holding vbaProject.bin' => [$this->workbook(self::WB, '', ['xl/vbaProject.bin' => $vba]), 'chat_type_macro'],
            'ActiveX' => [$this->workbook(self::WB, '<Override PartName="/xl/activeX/activeX1.xml" ContentType="application/vnd.ms-office.activeX+xml"/>',
                ['xl/activeX/activeX1.xml' => '<ax/>']), 'chat_type_macro'],
            'external link' => [$this->workbook(self::WB, '', ['xl/externalLinks/externalLink1.xml' => '<externalLink/>']), 'chat_type_macro'],
            'embedded object' => [$this->workbook(self::WB, '', ['xl/embeddings/oleObject1.bin' => $vba]), 'chat_type_macro'],
            'docm' => [$this->zip(['[Content_Types].xml' => self::CT_HEAD . '<Override PartName="/word/document.xml" ContentType="application/vnd.ms-word.document.macroEnabled.main+xml"/></Types>',
                'word/document.xml' => '<w:document/>']), 'chat_type_macro'],
            'no parts list' => [$this->zip(['xl/workbook.xml' => '<workbook/>']), 'chat_type'],
            'both a workbook and a document' => [$this->zip(['[Content_Types].xml' => self::CT_HEAD . '<Override PartName="/xl/workbook.xml" ContentType="' . self::WB . '"/>'
                . '<Override PartName="/word/document.xml" ContentType="' . self::DOC . '"/></Types>', 'xl/workbook.xml' => '<w/>', 'word/document.xml' => '<d/>']), 'chat_type'],
            'a template' => [$this->workbook('application/vnd.openxmlformats-officedocument.spreadsheetml.template.main+xml'), 'chat_type'],
            'main part missing' => [$this->zip(['[Content_Types].xml' => self::CT_HEAD . '<Override PartName="/xl/workbook.xml" ContentType="' . self::WB . '"/></Types>']), 'chat_type'],
            'a name twice' => [$this->zip(['[Content_Types].xml' => self::CT_HEAD . '<Override PartName="/xl/workbook.xml" ContentType="' . self::WB . '"/></Types>',
                'xl/workbook.xml' => '<w/>', 'XL/Workbook.xml' => '<x/>']), 'chat_type'],
            'entities in the parts list' => [$this->zip(['[Content_Types].xml' => '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY a "b">]><Types/>', 'xl/workbook.xml' => '<w/>']), 'chat_type'],
            'a plain zip' => [$this->zip(['a.txt' => 'made up']), 'chat_type'],
            'an apk' => [$this->zip(['AndroidManifest.xml' => "\x03\x00", 'classes.dex' => "dex\n035"]), 'chat_type'],
            'legacy xls' => [$this->tmpFile($ole), 'chat_type_legacy'],
            'html' => [$this->tmpFile("<!doctype html><html><body><script>1</script></body></html>\n"), 'chat_type'],
            'svg' => [$this->tmpFile("<?xml version=\"1.0\"?>\n<svg xmlns=\"http://www.w3.org/2000/svg\"><script>1</script></svg>\n"), 'chat_type'],
            'heic' => [$this->tmpFile("\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic" . str_repeat("\0", 64)), 'chat_type_heic'],
            'exe' => [$this->tmpFile("MZ\x90\x00" . str_repeat("\0", 60) . "PE\0\0" . str_repeat("\0", 200)), 'chat_type'],
            'a script' => [$this->tmpFile("#!/bin/sh\necho made-up\n"), 'chat_type'],
            'a broken zip' => [$this->tmpFile("PK\x03\x04broken"), 'chat_type'],
            'a fake png' => [$this->tmpFile("\x89PNG\r\n\x1a\n" . 'not really'), 'chat_type'],
        ];
        foreach ($cases as $what => [$path, $code]) {
            try {
                ChatFiles::classify($path, 'made-up.xlsx');
                self::fail("{$what}: refused");
            } catch (CwException $e) {
                self::assertSame([$code, 415], [$e->errorCode, $e->httpStatus], $what);
                self::assertArrayHasKey($code, \CW\Ui\Words::CHAT_ERROR);
            }
        }
        // through the route: the words' code, and nothing kept
        $web = $this->in($this->person('viewer', 'Ann'));
        $r = $this->chatSend($web, 'team', '', ['path' => $this->tmpFile($ole), 'name' => 'Old.xls']);
        self::assertSame([415, 'chat_type_legacy'], [$r['r']->status, $r['j']['error']]);
        self::assertSame([], glob($this->chatDir . '/chat-*') ?: []);
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM chat_upload'));
        self::assertStringContainsString('Save it as .xlsx or .docx', \CW\Ui\Words::CHAT_ERROR['chat_type_legacy']);
    }

    public function testTheDownloadsHeadersNameAndIntegrity(): void
    {
        $a = $this->person('viewer', 'Ann');
        $web = $this->in($a);
        $name = str_repeat('é', 120) . str_repeat('n', 10) . '.html'; // 255 bytes: an unsafe suffix the cut must not keep
        self::assertSame(255, strlen($name));
        $m = $this->chatSend($web, 'team', 'a note', ['path' => $this->tmpFile("plain words\n"), 'name' => $name])['j']['msg'];
        $f = $this->fetchFile($web, $m['f']['k']);
        self::assertSame(200, $f->status);
        self::assertSame('text/plain', explode(';', (string) $f->header('content-type'))[0]);
        self::assertStringStartsWith('attachment; ', (string) $f->header('content-disposition'));
        self::assertMatchesRegularExpression('/\.txt"; filename\*=UTF-8\'\'[^ ]*\.txt$/', (string) $f->header('content-disposition'), 'the safe suffix survives (H12)');
        self::assertContains('sandbox', $f->headerValues('content-security-policy'));
        self::assertSame('nosniff', $f->header('x-content-type-options'));
        self::assertSame('no-store', $f->header('cache-control'));
        // a file changed on disk, or replaced by a link: never served (M15)
        $stored = (string) self::$db->value('SELECT stored_as FROM chat_file WHERE token = ?', [$m['f']['k']]);
        $path = $this->chatDir . '/' . $stored;
        $good = (string) file_get_contents($path);
        file_put_contents($path, strtoupper($good));
        self::assertSame(500, $this->fetchFile($web, $m['f']['k'])->status, 'same size, other bytes');
        unlink($path);
        $elsewhere = $this->tmpFile($good);
        symlink($elsewhere, $path);
        self::assertSame(500, $this->fetchFile($web, $m['f']['k'])->status, 'a link');
        unlink($path);
        self::assertSame(404, $this->fetchFile($web, $m['f']['k'])->status, 'gone from disk');
    }

    public function testTheFolderChecks(): void
    {
        $db = self::$db;
        self::assertNull(ChatFiles::check($db, $this->chatDir));
        $parent = dirname($this->chatDir);
        $link = $parent . '/cw-chat-link-' . bin2hex(random_bytes(4));
        symlink($this->chatDir, $link);
        try {
            self::assertSame('chat_folder', ChatFiles::check($db, $link), 'a link in its path');
        } finally {
            unlink($link);
        }
        // the places it keeps clear of: the Claude reader's spool, the document store, the code, a web root (configured ones: others())
        $others = ChatFiles::others();
        self::assertContains(\CW\Ai\DocumentReader::spoolDir(), $others);
        self::assertContains((string) realpath(dirname(__DIR__, 3)), $others, 'the code');
        self::assertContains('/var/www', $others);
        self::assertSame('chat_folder', ChatFiles::check($db, $this->chatDir, [$parent]), 'inside the Claude reader\'s spool (or the store)');
        self::assertSame('chat_folder', ChatFiles::check($db, $this->chatDir, [$this->chatDir . '/spool']), 'around the spool');
        self::assertSame('chat_folder', ChatFiles::check($db, $this->chatDir, [$this->chatDir]), 'the document store itself');
        self::assertNull(ChatFiles::check($db, $this->chatDir, ['/var/www', $parent . '/other-store']), 'beside another store: fine');
        self::assertSame('chat_folder', ChatFiles::check($db, dirname(__DIR__, 3) . '/src'), 'inside the code');
        self::assertSame('chat_folder', ChatFiles::check($db, '/no/such/folder'));
        chmod($this->chatDir, 0755);
        self::assertSame('chat_folder', ChatFiles::check($db, $this->chatDir), 'open to others');
        chmod($this->chatDir, 0700);
        file_put_contents($this->chatDir . '/' . ChatFiles::MARKER, 'cw_prod');
        self::assertSame('chat_folder_unmarked', ChatFiles::check($db, $this->chatDir), 'another schema\'s folder');
        unlink($this->chatDir . '/' . ChatFiles::MARKER);
        self::assertSame('chat_folder_unmarked', ChatFiles::check($db, $this->chatDir), 'no marker');
        // a folder not fit for files: text still sends, a file is refused in words
        $web = $this->in($this->person('viewer', 'Ann'));
        self::assertSame(200, $this->chatSend($web, 'team', 'text still goes')['r']->status);
        $r = $this->chatSend($web, 'team', 'with a file', ['path' => $this->tmpFile(self::pdfBytes()), 'name' => 'a.pdf']);
        self::assertSame([503, 'chat_folder'], [$r['r']->status, $r['j']['error']]);
        file_put_contents($this->chatDir . '/' . ChatFiles::MARKER, TestDb::name());
    }

    public function testALostCommitAnswerKeepsTheFileAndAFailedSendDropsIt(): void
    {
        $web = $this->in($this->person('viewer', 'Ann'));
        $calls = 0;
        ChatController::$afterSend = static function () use (&$calls): void {
            $calls++;
            throw new \PDOException('the answer of the commit was lost');
        };
        $m = $this->chatSend($web, 'team', 'Lost answer', ['path' => $this->tmpFile(self::pdfBytes()), 'name' => 'kept.pdf']);
        self::assertSame(1, $calls);
        self::assertSame(200, $m['r']->status, 'the row was there: the message as sent');
        self::assertCount(1, glob($this->chatDir . '/chat-*') ?: [], 'its file kept');
        self::assertSame(200, $this->fetchFile($web, $m['j']['msg']['f']['k'])->status);
        ChatController::$afterSend = null;
        self::$db->exec('RENAME TABLE chat_read TO chat_read_away');
        try {
            $f = $this->chatSend($web, 'team', 'Never in', ['path' => $this->tmpFile(self::pdfBytes() . ' '), 'name' => 'dropped.pdf']);
        } finally {
            self::$db->exec('RENAME TABLE chat_read_away TO chat_read');
        }
        self::assertSame(500, $f['r']->status);
        self::assertCount(1, glob($this->chatDir . '/chat-*') ?: [], 'no row: the new file went');
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM chat_upload'), 'its reservation went too');
        // the same key and file sent twice at the same moment: the twin's commit wins, this request answers the same message and drops its own copy
        $key = bin2hex(random_bytes(16));
        $pdf = $this->tmpFile(self::pdfBytes() . '  ');
        $twin = null;
        ChatController::$beforeSend = function () use ($web, $key, $pdf, &$twin): void {
            ChatController::$beforeSend = null;
            $twin = $this->chatSend($web, 'team', 'Twins', ['path' => $pdf, 'name' => 'twin.pdf'], $key);
        };
        $one = $this->chatSend($web, 'team', 'Twins', ['path' => $pdf, 'name' => 'twin.pdf'], $key);
        self::assertSame([200, 200], [$twin['r']->status, $one['r']->status]);
        self::assertSame($twin['j']['msg']['p'], $one['j']['msg']['p'], 'one message');
        self::assertCount(2, glob($this->chatDir . '/chat-*') ?: [], 'the first test file and the twin\'s: this request\'s copy went');
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM chat_upload'));
        self::assertSame(200, $this->fetchFile($web, $one['j']['msg']['f']['k'])->status);
    }

    public function testThePoolTheCapAndThumbnails(): void
    {
        $web = $this->in($this->person('viewer', 'Ann'));
        // both upload places taken elsewhere: "a moment" (503 chat_busy), nothing kept
        $other = TestDb::connect();
        foreach ([1, 2] as $i) {
            self::assertSame(1, (int) $other->value('SELECT GET_LOCK(?, 0)', [\CW\Chat\ChatPolicy::lockName($other, 'upload' . $i)]));
        }
        $r = $this->chatSend($web, 'team', '', ['path' => $this->tmpFile(self::pdfBytes()), 'name' => 'a.pdf']);
        self::assertSame([503, 'chat_busy'], [$r['r']->status, $r['j']['error']]);
        $other->value('SELECT RELEASE_ALL_LOCKS()');
        // the cap: a file that would go over it
        self::chatSetting('chat.files_max_mb', '100');
        self::$db->exec('INSERT INTO chat_upload (staff_user_id, bytes, made_at) SELECT id, 104857600, NOW(6) FROM staff_user LIMIT 1'); // the whole cap held
        $full = $this->chatSend($web, 'team', '', ['path' => $this->tmpFile(self::pdfBytes()), 'name' => 'a.pdf']);
        self::assertSame([409, 'chat_store_full'], [$full['r']->status, $full['j']['error']]);
        self::$db->exec('DELETE FROM chat_upload');
        // a photo gets a thumbnail at most 480 px (GD), served as a JPEG
        if (ChatFiles::canThumb()) {
            $m = $this->chatSend($web, 'team', '', ['path' => $this->tmpFile(self::pngBytes(1200, 900)), 'name' => 'shelf.png'])['j']['msg'];
            self::assertSame([1, 'photo'], [$m['f']['th'], $m['f']['kind']]);
            $t = $this->fetchFile($web, $m['f']['k'], true);
            self::assertSame('image/jpeg', explode(';', (string) $t->header('content-type'))[0]);
            $size = getimagesizefromstring($t->body);
            self::assertIsArray($size);
            self::assertSame([480, 360], [$size[0], $size[1]]);
        }
        // without GD (production today, CH31): no thumbnail; the photo shows as a card
        ChatFiles::$gd = false;
        $n = $this->chatSend($web, 'team', '', ['path' => $this->tmpFile(self::pngBytes(30, 20)), 'name' => 'no-gd.png'])['j']['msg'];
        self::assertSame([0, 'photo'], [$n['f']['th'], $n['f']['kind']]);
        self::assertSame(404, $this->fetchFile($web, $n['f']['k'], true)->status);
        ChatFiles::$gd = null;
        // a photo above 25 megapixels: never decoded, no thumbnail (its header says 6000 x 5000)
        $ihdr = pack('N', 6000) . pack('N', 5000) . "\x08\x02\x00\x00\x00";
        $huge = "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . $ihdr . pack('N', crc32('IHDR' . $ihdr)) . pack('N', 0) . 'IEND' . pack('N', crc32('IEND'));
        $h = $this->chatSend($web, 'team', '', ['path' => $this->tmpFile($huge), 'name' => 'huge.png'])['j']['msg'];
        self::assertSame([0, 'photo'], [$h['f']['th'], $h['f']['kind']]);
    }
}
