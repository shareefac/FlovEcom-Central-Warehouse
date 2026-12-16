<?php

declare(strict_types=1);

namespace CW\Tests\Support;

use CW\Chat\ChatFiles;

/**
 * Base of the staff chat's screen tests (CW-1271): the real /ui kernel, chat.mode on, a chat folder of the test's own (CW_CHAT_DIR, 0700,
 * marked for this schema and marked as this test's own: removed by name only, lessons 36, 43, 58), and helpers to sign people in, post with
 * the session's token, send messages and read the JSON answers. chat.mode is put back off after every test (IntegrationTestCase does too).
 */
abstract class ChatTestCase extends OwnerViewTestCase
{
    protected string $chatDir = '';
    private string $runMark = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->runMark = bin2hex(random_bytes(8));
        $this->chatDir = rtrim(sys_get_temp_dir(), '/') . '/cw-chat-test-' . TestDb::name() . '-' . $this->runMark;
        self::assertTrue(mkdir($this->chatDir, 0700), 'the test\'s own chat folder');
        chmod($this->chatDir, 0700);
        $this->chatDir = (string) realpath($this->chatDir);
        file_put_contents($this->chatDir . '/' . ChatFiles::MARKER, TestDb::name());
        file_put_contents($this->chatDir . '/.cw-chat-test', $this->runMark);
        putenv('CW_CHAT_DIR=' . $this->chatDir);
        ChatFiles::$gd = null;
        self::chatSetting('chat.mode', '"on"');
        self::$log = [];
    }

    protected function tearDown(): void
    {
        putenv('CW_CHAT_DIR');
        ChatFiles::$gd = null;
        self::$db->exec("UPDATE app_setting SET value_json = CASE setting_key WHEN 'chat.mode' THEN CAST('\"off\"' AS JSON) WHEN 'chat.max_chars' THEN CAST('2000' AS JSON) "
            . "WHEN 'chat.poll_seconds' THEN CAST('15' AS JSON) WHEN 'chat.open_seconds' THEN CAST('4' AS JSON) WHEN 'chat.hidden_seconds' THEN CAST('60' AS JSON) "
            . "ELSE CAST('5000' AS JSON) END WHERE setting_key LIKE 'chat.%'");
        $this->removeOwnFolder();
        foreach ($this->tmpFiles as $f) {
            @unlink($f);
        }
        $this->tmpFiles = [];
        parent::tearDown();
    }

    /** Removes the test's own chat folder: only when its run marker is ours, only the names the chat makes and the two markers (lesson 36). */
    private function removeOwnFolder(): void
    {
        $dir = $this->chatDir;
        if ($dir === '' || !is_dir($dir) || @file_get_contents($dir . '/.cw-chat-test') !== $this->runMark) {
            return;
        }
        foreach (scandir($dir) ?: [] as $f) {
            if (preg_match('/^chat-[0-9a-f]{32}(-t)?(\.part)?$/D', $f) === 1 || $f === ChatFiles::MARKER || $f === '.cw-chat-test') {
                @unlink($dir . '/' . $f);
            }
        }
        @rmdir($dir);
    }

    protected static function chatSetting(string $key, string $json): void
    {
        self::$db->exec('UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = ?', [$json, $key]);
    }

    /** A staff account (made-up name) that is a chat person. @param string|list<string> $roles @return array<string, mixed> */
    protected function person(string|array $roles, string $name): array
    {
        $u = $this->uiUser($roles);
        self::$db->exec('UPDATE staff_user SET display_name = ? WHERE id = ?', [$name, $u['id']]);
        return $u + ['name' => $name];
    }

    /** Signed in (Home lands on /ui/ for everyone; the business owner's Home sends him on, which the sign-in does not follow). */
    protected function in(array $user): KernelBrowser
    {
        return $this->signIn($user, $this->browser());
    }

    /** The session's token from a page every signed-in person may open (their own account page). */
    protected function chatToken(KernelBrowser $web): string
    {
        $r = $web->get('/ui/password');
        self::assertSame(200, $r->status, $r->describe());
        $t = $r->form('/ui/logout')['csrf'] ?? '';
        self::assertNotSame('', $t);
        return $t;
    }

    /** @param array<string, string> $form */
    protected function chatPost(KernelBrowser $web, string $path, array $form = []): UiResponse
    {
        return $web->post($path, $form + ['csrf' => $this->chatToken($web)]);
    }

    /** @return array<string, mixed> the JSON body (fails when it is not JSON) */
    protected static function json(UiResponse $r): array
    {
        self::assertStringStartsWith('application/json', (string) $r->header('content-type'), $r->describe());
        $j = json_decode($r->body, true);
        self::assertIsArray($j, $r->body);
        return $j;
    }

    /**
     * Sends a message through the real route. @param array{path: string, name: string}|null $file @return array{r: UiResponse, j: array<string, mixed>}
     */
    protected function chatSend(KernelBrowser $web, string $c, string $text, ?array $file = null, ?string $key = null, string $mentions = ''): array
    {
        $form = ['csrf' => $this->chatToken($web), 'c' => $c, 'k' => $key ?? bin2hex(random_bytes(16)), 'text' => $text, 'mentions' => $mentions];
        $r = $file === null ? $web->post('/ui/chat/send', $form) : $web->postMultipart('/ui/chat/send', $form, ['file' => $file]);
        return ['r' => $r, 'j' => self::json($r)];
    }

    /** @return array<string, mixed> */
    protected function chatPoll(KernelBrowser $web, ?string $c = null, int $after = 0, int $gen = 1): array
    {
        $r = $this->chatPost($web, '/ui/chat/poll', ['c' => $c ?? '', 'after' => (string) $after, 'gen' => (string) $gen]);
        self::assertSame(200, $r->status, $r->describe());
        return self::json($r);
    }

    /**
     * A chat file as the page gets it (CW-1271 H5): a single-use download ticket asked by a POST (the file's token in the body, never a URL),
     * then the GET of that ticket. A file the person may not open gets no ticket: the GET then asks with a made-up one (the same 404).
     */
    protected function fetchFile(KernelBrowser $web, string $token, bool $thumb = false): UiResponse
    {
        $r = $this->chatPost($web, '/ui/chat/ticket', ['k' => $token, 'v' => $thumb ? 'thumb' : '']);
        $ticket = $r->status === 200 ? (self::json($r)['tickets'][$token] ?? null) : null;
        return $web->get('/ui/chat/file', ['t' => is_string($ticket) ? $ticket : bin2hex(random_bytes(16))]);
    }

    /** A made-up file in the test's temporary folder (never customer data). */
    protected function tmpFile(string $bytes, string $suffix = ''): string
    {
        $p = (string) tempnam(sys_get_temp_dir(), 'cw-chat-up-');
        file_put_contents($p, $bytes);
        $this->tmpFiles[] = $p;
        return $p;
    }

    /** @var list<string> */
    protected array $tmpFiles = [];


    /** A small made-up PDF. */
    protected static function pdfBytes(): string
    {
        return "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[]/Count 0>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";
    }

    /** A made-up PNG photo (GD when there, else a fixed 1x1 PNG). */
    protected static function pngBytes(int $w = 40, int $h = 30): string
    {
        if (function_exists('imagecreatetruecolor')) {
            $im = imagecreatetruecolor($w, $h);
            ob_start();
            imagepng($im);
            return (string) ob_get_clean();
        }
        return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    }

    /** The visible people of a person's people answer. @return list<int> */
    protected function peopleIds(KernelBrowser $web): array
    {
        $r = $web->get('/ui/chat/people');
        self::assertSame(200, $r->status, $r->describe());
        return array_map(static fn (array $p): int => (int) $p['id'], self::json($r)['people']);
    }
}
