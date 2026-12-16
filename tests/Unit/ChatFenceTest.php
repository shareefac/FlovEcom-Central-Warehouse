<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * CW-1271 PLAN 3.2, 3.3 (the plan review's L1): nothing else reads the chat. Only src/Chat, the migration 0105 and the tests name the six
 * chat tables; only ChatAccess selects a message's text or a file's name; src/Chat is used only by the named integration points (the chat's
 * routes and, through ChatController::livePart, the live poll's chat part; the nightly clean-up; the page frame; and the shared link rule as
 * ChatLinks' source).
 */
final class ChatFenceTest extends TestCase
{
    private const TABLES = '/\bchat_(conversation|message|file|read|upload|file_gone|ticket)\b/';
    /** The files outside src/Chat that may name CW\Chat, and why. */
    private const USERS = [
        'src/Ui/Controller/ChatController.php' => 'the chat\'s routes',
        'src/Ops/Housekeeping.php' => 'the nightly 12-month clean-up',
        'src/Ui/Context.php' => 'the page frame draws the bubble',
    ];

    /** @return list<string> */
    private static function files(string $dir): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            if ($f->isFile() && in_array($f->getExtension(), ['php', 'sql', 'sh', 'js'], true)) {
                $out[] = $f->getPathname();
            }
        }
        sort($out);
        return $out;
    }

    /** PHP source without its comments (what runs, not what the docblocks say). */
    private static function code(string $src): string
    {
        $out = '';
        foreach (token_get_all($src) as $t) {
            if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $out .= is_array($t) ? $t[1] : $t;
        }
        return $out;
    }

    public function testOnlyTheChatNamesItsTables(): void
    {
        $root = dirname(__DIR__, 2);
        $named = [];
        foreach (['src', 'bin', 'migrations', 'deploy', 'public', 'tools'] as $top) {
            foreach (self::files($root . '/' . $top) as $f) {
                $rel = substr($f, strlen($root) + 1);
                if (preg_match(self::TABLES, (string) file_get_contents($f)) === 1) {
                    $named[] = $rel;
                }
            }
        }
        $outside = array_values(array_filter($named, static fn (string $f): bool => !str_starts_with($f, 'src/Chat/') && $f !== 'migrations/0105_staff_chat.sql'));
        self::assertSame([], $outside, 'only src/Chat and 0105 name the chat tables');
        self::assertContains('src/Chat/ChatAccess.php', $named);
    }

    public function testOnlyChatAccessSelectsTheTextOrAFilesName(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (self::files($root . '/src/Chat') as $f) {
            $code = (string) file_get_contents($f);
            $selects = preg_match('/SELECT[^;]*\b(m\.body|f\.name|\bbody\b(?!\s*=)|\bname\b)[^;]*FROM\s+chat_(message|file)/is', $code) === 1;
            if (basename($f) === 'ChatAccess.php') {
                self::assertTrue($selects, 'ChatAccess reads them');
                continue;
            }
            foreach (preg_split('/\n/', $code) ?: [] as $line) {
                if (preg_match('/SELECT/i', $line) === 1 && preg_match('/chat_(message|file)\b/', $line) === 1) {
                    self::assertDoesNotMatchRegularExpression('/\b(m\.)?body\b|\bf\.name\b|SELECT[^\'"]*\bname\b/i', $line, basename($f) . ': ' . trim($line));
                }
            }
        }
    }

    public function testOnlyTheNamedPlacesUseTheChat(): void
    {
        $root = dirname(__DIR__, 2);
        $users = [];
        foreach (['src', 'bin', 'public', 'tools'] as $top) {
            foreach (self::files($root . '/' . $top) as $f) {
                $rel = substr($f, strlen($root) + 1);
                if (!str_starts_with($rel, 'src/Chat/') && preg_match('/CW\\\\Chat\\\\/', (string) file_get_contents($f)) === 1) {
                    $users[] = $rel;
                }
            }
        }
        $allowed = array_keys(self::USERS);
        sort($allowed);
        // the B1 probe (a dev tool, never run by CW) prints what ChatFiles::classify says
        self::assertSame($allowed, array_values(array_diff($users, ['tools/chat/b1_probe.php'])), 'only the named integration points use src/Chat');
        self::assertStringContainsString('ChatController::livePart($ctx)', (string) file_get_contents($root . '/src/Ui/Controller/LiveController.php'),
            'the live poll\'s chat part, through the chat\'s routes');
        // the shared link rule is the chat's source, never the other way round
        self::assertStringNotContainsString('CW\\Chat', (string) file_get_contents($root . '/src/Ui/DocLinks.php'));
        self::assertStringContainsString('DocLinks::path(', (string) file_get_contents($root . '/src/Chat/ChatLinks.php'));
        self::assertStringContainsString('DocLinks::path(', (string) file_get_contents($root . '/src/Ui/Controller/ReviewsController.php'));
    }

    public function testNoChatActionWritesAnAuditRowOrAFormOnceKey(): void
    {
        $root = dirname(__DIR__, 2);
        foreach ([...self::files($root . '/src/Chat'), $root . '/src/Ui/Controller/ChatController.php'] as $f) {
            $code = self::code((string) file_get_contents($f));
            self::assertStringNotContainsString('Audit::', $code, basename($f));
            self::assertStringNotContainsString('audit_log', $code, basename($f));
            self::assertStringNotContainsString('FormOnce', $code, basename($f));
            self::assertStringNotContainsString('Idempotency', $code, basename($f));
        }
    }
}
