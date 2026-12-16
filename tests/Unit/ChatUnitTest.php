<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use CW\Chat\ChatAccess;
use CW\Chat\ChatErrors;
use CW\Chat\ChatFiles;
use CW\Chat\ChatLinks;
use CW\Chat\ChatPolicy;
use CW\Chat\ChatStore;
use CW\CwException;
use CW\Settings;
use CW\Ui\Kernel;
use CW\Ui\Route;
use CW\Ui\Words;
use PHPUnit\Framework\TestCase;

/**
 * CW-1271 PLAN 7.2: the chat's rules that need no database: the owner's constants, the text cleaning, the names a page may give, the link
 * prefixes against the router, the sniff table and the download names, the error boundary, the routes and the words.
 */
final class ChatUnitTest extends TestCase
{
    public function testTheOwnersChoicesAreConstantsNeverSettings(): void
    {
        self::assertSame(12, ChatPolicy::KEEP_MONTHS, 'the owner\'s 12 months (choice 5)');
        self::assertSame(10, ChatPolicy::EDIT_MINUTES, 'the owner\'s 10 minutes (choice 6)');
        self::assertTrue(ChatPolicy::LIMITED_IN_CHAT, 'Q1: "Yes, include Salman"');
        self::assertFalse(ChatPolicy::SEAL, 'Q2: "No, keep plain"');
        foreach (array_keys(Settings::RULES) as $key) {
            self::assertDoesNotMatchRegularExpression('/^chat\.(keep|edit|retention|months|minutes)/', $key, 'no setting changes them');
        }
        self::assertSame(['chat.mode', 'chat.max_chars', 'chat.poll_seconds', 'chat.open_seconds', 'chat.hidden_seconds', 'chat.files_max_mb'], array_keys(ChatPolicy::SETTINGS));
        foreach (ChatPolicy::RANGES as $key => [$min, $max]) {
            self::assertSame(['min' => $min, 'max' => $max], array_intersect_key(Settings::RULES[$key], ['min' => 0, 'max' => 0]), $key);
            self::assertGreaterThanOrEqual($min, ChatPolicy::SETTINGS[$key]);
            self::assertLessThanOrEqual($max, ChatPolicy::SETTINGS[$key]);
        }
        self::assertSame(['in' => ['off', 'on']], Settings::RULES['chat.mode']);
        self::assertSame('m.created_at > NOW(6) - INTERVAL 12 MONTH', ChatPolicy::keepSql('m.created_at'));
        self::assertSame('created_at > NOW(6) - INTERVAL 10 MINUTE', ChatPolicy::editSql('created_at'));
        // a stored value outside its rule reads as its default; anything but "on" is off
        $s = ChatPolicy::settingsFrom(['chat.mode' => '"ON"', 'chat.max_chars' => '99999', 'chat.open_seconds' => '"4"', 'chat.poll_seconds' => '20']);
        self::assertSame(['off', 2000, 4, 20], [$s['mode'], $s['max_chars'], $s['open'], $s['poll']]);
    }

    public function testTheTextIsCleaned(): void
    {
        self::assertSame("line one\nline two\twith tab", ChatStore::clean("  line one\r\nline two\twith tab\x07  ", 2000));
        self::assertSame('invoicefdp.bat', ChatStore::clean("invoice\u{202E}fdp.bat", 2000), 'bidi overrides out (I36)');
        self::assertSame('ab', ChatStore::clean("a\u{2066}b\u{2069}", 2000), 'isolates out');
        $family = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}";
        self::assertSame($family . ' سلام é', ChatStore::clean($family . ' سلام é', 2000), 'emoji with ZWJ, Urdu/Arabic, accents kept');
        self::assertSame(str_repeat('é', 200), ChatStore::clean(str_repeat('é', 200), 200), 'counted in characters');
        foreach (["\xC3\x28" => 'chat_text_bad', str_repeat('a', 201) => 'chat_text_long'] as $bad => $code) {
            try {
                ChatStore::clean($bad, 200);
                self::fail($code);
            } catch (CwException $e) {
                self::assertSame([$code, 400], [$e->errorCode, $e->httpStatus]);
            }
        }
        self::assertSame(str_repeat('a', 32), ChatStore::key(str_repeat('a', 32)));
        foreach (['', str_repeat('a', 31), str_repeat('A', 32), str_repeat('g', 32), null] as $bad) {
            self::assertNull(ChatStore::key($bad));
        }
    }

    public function testAPageNamesOnlyItsOwnChats(): void
    {
        self::assertSame([3, 7], ChatAccess::pair(7, 'p3'));
        self::assertSame([3, 7], ChatAccess::pair(3, 'p7'));
        foreach (['p7', 'p0', 'p-1', 'team', 'p3,4', 'p07', 'p99999999999', 'x3'] as $bad) {
            self::assertNull(ChatAccess::pair(7, $bad), $bad);
        }
        self::assertSame('p3', ChatAccess::nameOf(['kind' => 'private', 'user_lo' => 3, 'user_hi' => 7], 7));
        self::assertSame('p7', ChatAccess::nameOf(['kind' => 'private', 'user_lo' => 3, 'user_hi' => 7], 3));
        self::assertSame('team', ChatAccess::nameOf(['kind' => 'team', 'user_lo' => null, 'user_hi' => null], 3));
        // the one visibility fragment, positional (F13: a named parameter is bound once)
        self::assertSame("(c.kind = 'team' OR c.user_lo = ? OR c.user_hi = ?)", ChatAccess::VIS);
    }

    public function testMentionsAreKeptByIdOnlyWhileTheirLabelIsInTheText(): void
    {
        $labels = [3 => 'Sam (sam1)', 4 => 'Sam (sam2)', 5 => 'Rasheed', 6 => 'Old', 1 => 'Me'];
        $eligible = [1, 3, 4, 5];
        self::assertSame([4, 5], ChatStore::mentions('5,4,4,9,6', '@Sam (sam2) and @rasheed and @Old', $labels, $eligible, 1), 'by id, once, only chat persons');
        self::assertSame([], ChatStore::mentions('3', 'Sam without the at', $labels, $eligible, 1));
        self::assertSame([], ChatStore::mentions('1', '@Me', $labels, $eligible, 1), 'never myself');
        self::assertSame([], ChatStore::mentions('x,,3;', '', $labels, $eligible, 1));
        self::assertSame([3], ChatStore::mentions([3, 3], '@Sam (sam1)', $labels, $eligible, 1), 'ids given as a list too');
        self::assertSame([3, 7], ChatStore::ids(' 3,7,3,0,x,07 '));
    }

    public function testTheLinkPrefixesMatchThePagesTheyOpen(): void
    {
        $k = new Kernel(static fn () => throw new \LogicException(), static fn (): ?string => null, static function (string $m): void {
        });
        $r = $k->router();
        foreach (ChatLinks::TYPES as $type => $perm) {
            [$route] = $r->match('GET', \CW\Ui\DocLinks::path($type, 5, null));
            self::assertSame($perm, $route->access, "{$type}: the permission of the page it opens");
        }
        [$route] = $r->match('GET', '/ui/items/5');
        self::assertSame(ChatLinks::ITEM_PERM, $route->access);
        self::assertSame('/ui/purchasing/orders/4', \CW\Ui\DocLinks::path('PO', 9, 4), 'a reversal opens the order it cancels');
        foreach (['PO-000123', 'GRN-0001234567', 'CW-000001'] as $ok) {
            self::assertSame(1, preg_match(ChatLinks::NUMBER, $ok), $ok);
        }
        foreach (['PO-00012', 'po-000123', 'PO-000123x', 'https://x/PO-000123', 'PO-12345678901'] as $bad) {
            self::assertSame(0, preg_match(ChatLinks::NUMBER, $bad), $bad);
        }
    }

    public function testTheDownloadNameKeepsItsSafeSuffix(): void
    {
        self::assertSame('Delivery 14.pdf', ChatFiles::downloadName('Delivery 14.pdf', 'pdf'));
        self::assertSame('photo.jpeg', ChatFiles::downloadName('photo.jpeg', 'jpg'));
        self::assertSame('notes.html.txt', ChatFiles::downloadName('notes.html', 'txt'));
        self::assertSame('a.xlsm.xlsx', ChatFiles::downloadName('../../a.xlsm', 'xlsx'));
        $long = str_repeat('é', 126) . 'abcd.html'; // 252 + 9 = 261 bytes: cut by cleanName to 255, ending ".h"
        $name = ChatFiles::downloadName($long, 'pdf');
        self::assertStringEndsWith('.pdf', $name, 'the safe suffix survives the cut (H12)');
        self::assertLessThanOrEqual(255, strlen($name));
        self::assertTrue(mb_check_encoding($name, 'UTF-8'), 'cut on a character boundary');
        self::assertSame($name, \CW\Files\FileStore::cleanName($name), 'and the download header\'s own clean keeps it');
        self::assertStringContainsString(".pdf\"; filename*=UTF-8''", \CW\Ui\Controller\FilesController::disposition($name));
        // every allowed type has its own suffix (never FileStore's ".bin": F17)
        foreach (ChatFiles::TYPES as $mime => $t) {
            self::assertMatchesRegularExpression('/^(jpg|png|webp|pdf|xlsx|docx|csv|txt)$/', $t['ext'], $mime);
            self::assertTrue(Words::has('CHAT', 'type_' . $t['ext']), $t['ext']);
        }
    }

    public function testTheErrorBoundaryKeepsOnlyACode(): void
    {
        $cause = new \PDOException("SQLSTATE[23000]: Duplicate entry 'Private words 4471' for key");
        $wrapped = new \RuntimeException('outer with secret 4471', 0, $cause);
        $log = [];
        try {
            ChatErrors::run('send', static fn () => throw $wrapped, static function (string $m) use (&$log): void {
                $log[] = $m;
            });
            self::fail('thrown');
        } catch (CwException $e) {
            self::assertSame(['chat_failed', 500, '', null], [$e->errorCode, $e->httpStatus, $e->getMessage(), $e->getPrevious()]);
        }
        self::assertSame(['chat send chat_failed RuntimeException'], $log);
        $busy = new \PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded');
        $busy->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded; try restarting transaction'];
        self::assertSame(['chat_busy', 503], [ChatErrors::safe($busy)->errorCode, ChatErrors::safe($busy)->httpStatus]);
        $own = new CwException('chat_person_off', 'words', 409, ['secret' => 'x']);
        $safe = ChatErrors::safe($own);
        self::assertSame(['chat_person_off', 409, '', []], [$safe->errorCode, $safe->httpStatus, $safe->getMessage(), $safe->detail]);
        self::assertSame('chat_failed', ChatErrors::safe(new CwException('not_found', 'x', 404))->errorCode, 'only the chat\'s own refusals keep their code');
    }

    public function testTheRoutesAreOpenToAllPassiveExactlyWhereThePageSendsByItselfAndListedForTheOwnersJob(): void
    {
        $k = new Kernel(static fn () => throw new \LogicException(), static fn (): ?string => null, static function (string $m): void {
        });
        $chat = [];
        foreach ($k->router()->routes() as $route) {
            if (str_starts_with($route->pattern, '/ui/chat')) {
                $chat[$route->method . ' ' . $route->pattern] = [$route->access, $route->passive];
            }
        }
        self::assertSame(['POST /ui/chat/poll' => [Route::ANY, true], 'GET /ui/chat/people' => [Route::ANY, true], 'POST /ui/chat/history' => [Route::ANY, true],
            'POST /ui/chat/send' => [Route::ANY, false], 'POST /ui/chat/edit' => [Route::ANY, false], 'POST /ui/chat/delete' => [Route::ANY, false],
            'POST /ui/chat/read' => [Route::ANY, true], 'POST /ui/chat/ticket' => [Route::ANY, true], 'GET /ui/chat/file' => [Route::ANY, true],
            'POST /ui/chat/go' => [Route::ANY, false]], $chat);
        foreach (array_keys($chat) as $key) {
            self::assertContains($key, Kernel::LIMITED_ANY, "{$key}: Q1 yes, listed by hand");
        }
    }

    public function testEveryRefusalHasItsWordsAndNoWordIsACode(): void
    {
        $src = '';
        foreach (glob(dirname(__DIR__, 2) . '/src/Chat/*.php') ?: [] as $f) {
            $src .= (string) file_get_contents($f);
        }
        $src .= (string) file_get_contents(dirname(__DIR__, 2) . '/src/Ui/Controller/ChatController.php');
        preg_match_all("/refuse\\('(chat_[a-z_]+)'/", $src, $m);
        foreach (array_unique($m[1]) as $code) {
            if ($code !== 'chat_gone_file') {
                self::assertArrayHasKey($code, Words::CHAT_ERROR, $code);
            }
        }
        foreach ([...Words::CHAT, ...Words::CHAT_ERROR] as $code => $text) {
            self::assertDoesNotMatchRegularExpression('/\b[a-z]+_[a-z_]+\b/', $text, (string) $code);
        }
        foreach (array_keys(ChatPolicy::SETTINGS) as $key) {
            self::assertArrayHasKey($key, Words::SETTING, $key);
            self::assertArrayHasKey($key, Words::SETTING_HELP, $key);
            self::assertSame('Staff chat', Words::settingTopic($key), $key);
        }
        self::assertSame('Team room', Words::CHAT['team']);
        self::assertSame('Message deleted', Words::CHAT['deleted']);
        self::assertSame('edited', Words::CHAT['edited']);
    }
}
