<?php

declare(strict_types=1);

namespace CW\Ui\Controller;

use CW\Chat\ChatAccess;
use CW\Chat\ChatErrors;
use CW\Chat\ChatFiles;
use CW\Chat\ChatLinks;
use CW\Chat\ChatPeople;
use CW\Chat\ChatPoll;
use CW\Chat\ChatPolicy;
use CW\Chat\ChatStore;
use CW\Chat\ChatTickets;
use CW\Chat\ChatView;
use CW\CwException;
use CW\Ui\Context;
use CW\Ui\HtmlResponse;
use CW\Ui\Route;
use CW\Ui\Router;
use CW\Ui\UiRequest;
use CW\Ui\Words;

/**
 * The staff chat's routes (CW-1271; PLAN section 2's table; docs/decisions.md CH1-CH40). Every route is open to every signed-in person
 * (Route::ANY: the chat asks no job; the business owner's job too, by the owner's Q1: Kernel::LIMITED_ANY lists them by hand) and answers
 * JSON (names and numbers, never words: the page holds them), except the file, which is the file. Every POST carries the session's token and
 * passes the same-origin check, as any other. Signed out (or during the forced password change) every chat route answers 401
 * {"signed_out": true}, never a redirect, so no chat address ever goes into the sign-in page's back= (Kernel::guarded).
 *
 *   POST /ui/chat/poll      passive  the poll (ChatPoll::answer)
 *   GET  /ui/chat/people    passive  the people for the list and the @ picker (ChatPeople::listFor)
 *   POST /ui/chat/history   passive  a conversation opened, or "Show earlier"
 *   POST /ui/chat/send               text and/or one file (multipart), the page's key, the mention ids
 *   POST /ui/chat/edit               my message's new text, within the 10 minutes, with the revision the page shows
 *   POST /ui/chat/delete             my message, within the 10 minutes
 *   POST /ui/chat/read      passive  the highest number shown in an open conversation
 *   POST /ui/chat/ticket    passive  single-use download tickets for files (their tokens in the body: H5 of the final review)
 *   GET  /ui/chat/file?t=   passive  a file or its thumbnail, by a single-use ticket (the only chat address with a query)
 *   POST /ui/chat/go                 a CW number's page ({"to": path}), checked against the reader's permission
 *
 * Passive (the plan review's H2): what the page sends by itself never keeps a person signed in; only a send, an edit, a delete or a link
 * (and the poll's active=1 after a real chat gesture, at most once a minute) does. chat.mode off: every JSON route answers {"mode": "off"}
 * and does nothing; the file route 404 (M1). Anything not visible answers exactly as no such thing (404). Every action runs inside
 * ChatErrors::run (no message text, value or exception chain reaches the log: M3).
 */
final class ChatController
{
    public const PATH = '/ui/chat';
    /** The routes: [method, path, passive]. Kernel::LIMITED_ANY names each by hand. */
    public const ROUTES = [['POST', '/ui/chat/poll', true], ['GET', '/ui/chat/people', true], ['POST', '/ui/chat/history', true], ['POST', '/ui/chat/send', false],
        ['POST', '/ui/chat/edit', false], ['POST', '/ui/chat/delete', false], ['POST', '/ui/chat/read', true], ['POST', '/ui/chat/ticket', true],
        ['GET', '/ui/chat/file', true], ['POST', '/ui/chat/go', false]];
    private const C = '/^(team|p[1-9][0-9]{0,9})$/D';
    /** Tests only: runs right after a send's commit, as if its answer were lost there (M5); and right before it (a racing twin). */
    public static ?\Closure $afterSend = null;
    public static ?\Closure $beforeSend = null;

    public static function routes(Router $r): void
    {
        $c = new self();
        $handlers = ['/ui/chat/poll' => $c->poll(...), '/ui/chat/people' => $c->people(...), '/ui/chat/history' => $c->history(...), '/ui/chat/send' => $c->send(...),
            '/ui/chat/edit' => $c->edit(...), '/ui/chat/delete' => $c->delete(...), '/ui/chat/read' => $c->read(...), '/ui/chat/ticket' => $c->ticket(...),
            '/ui/chat/file' => $c->file(...),
            '/ui/chat/go' => $c->go(...)];
        foreach (self::ROUTES as [$method, $path, $passive]) {
            $r->add($method, $path, Route::ANY, $handlers[$path], $passive);
        }
    }

    public function poll(Context $ctx): HtmlResponse
    {
        return $this->answer($ctx, 'poll', static function (array $s, int $me) use ($ctx): array {
            return ChatPoll::answer($ctx->db, $me, self::pollIn($ctx->req->field('c'), $ctx->req->field('after'), $ctx->req->field('gen')), $s);
        });
    }

    public function people(Context $ctx): HtmlResponse
    {
        return $this->answer($ctx, 'people', static fn (array $s, int $me): array => ['me' => $me, 'people' => ChatPeople::listFor($ctx->db, $me)]);
    }

    public function history(Context $ctx): HtmlResponse
    {
        return $this->answer($ctx, 'history', static function (array $s, int $me) use ($ctx): array {
            $c = self::c($ctx->req->field('c'));
            $before = $ctx->req->field('before');
            $before = $before === null || $before === '' ? null : (UiRequest::id($before) ?? throw ChatErrors::refuse('chat_bad', 400));
            return ChatPoll::history($ctx->db, $me, $c, $before, self::int($ctx->req->field('gen')));
        });
    }

    public function send(Context $ctx): HtmlResponse
    {
        return $this->answer($ctx, 'send', function (array $s, int $me) use ($ctx): array {
            $req = $ctx->req;
            $c = self::c($req->field('c'));
            $key = ChatStore::key($req->field('k')) ?? throw ChatErrors::refuse('chat_bad', 400);
            $text = ChatStore::clean($req->field('text') ?? '', $s['max_chars']);
            $up = $req->file('file');
            if ($up !== null) {
                if (in_array($up['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $up['size'] > ChatPolicy::MAX_FILE_BYTES) {
                    throw ChatErrors::refuse('chat_file_big', 413);
                }
                if ($up['error'] !== UPLOAD_ERR_OK || $up['path'] === '' || !is_file($up['path'])) {
                    throw ChatErrors::refuse('chat_file_failed', 400);
                }
            }
            if ($text === '' && $up === null) {
                throw ChatErrors::refuse('chat_empty', 400);
            }
            if ($c !== 'team' && ChatAccess::pair($me, $c) === null) {
                throw ChatErrors::refuse('chat_not_found', 404);
            }
            $store = new ChatStore($ctx->db, $ctx->chatKey());
            $file = null;
            $slot = null;
            $allowance = null;
            $dir = ChatFiles::dir();
            try {
                // the upload's place first: no file is even hashed outside the two places (the final review's M17)
                if ($up !== null) {
                    $slot = ChatFiles::slot($ctx->db) ?? throw ChatErrors::refuse('chat_busy', 503);
                }
                // One effect per send (2.2): the same key again is the same message (a double click, a retry after a lost answer), looked up by
                // its key alone before any work, so only a replay is hashed before the sender's allowance (the re-read's #13); the same key
                // with something else is refused; a message past its 12 months is never shown again (M12).
                $prev = ChatAccess::keyed($ctx->db, $me, $key);
                if ($prev !== null) {
                    $fp = $store->fingerprint($c, $text, $up === null ? null : (string) hash_file('sha256', $up['path'], true));
                    return ['msg' => self::sent($ctx, $prev, $fp, $me)];
                }
                // the sender's allowance, taken before any work on the file: the minute's sends and those still on their way stay under the
                // limit, so two uploads at the minute's last send never both hash and copy their file (the re-read's #13); given back below
                // when the send fails
                $allowance = ChatStore::allow($ctx->db, $me);
                $fp = $store->fingerprint($c, $text, $up === null ? null : (string) hash_file('sha256', $up['path'], true));
                if ($up !== null) {
                    if (ChatFiles::check($ctx->db, $dir) !== null) {
                        throw ChatErrors::refuse('chat_folder', 503);
                    }
                    $kind = ChatFiles::classify($up['path'], $up['name']);
                    $size = (int) filesize($up['path']);
                    // the file's bytes held on the allowance's own row: the message's transaction deletes the one row
                    ChatFiles::reserve($ctx->db, $dir, $me, $size + ($kind['kind'] === 'photo' ? 262_144 : 0), $s['files_max_mb'], $allowance);
                    $put = ChatFiles::put($dir, $up['path']);
                    $thumb = $kind['kind'] === 'photo' ? ChatFiles::thumbnail($dir, $dir . '/' . $put['name'], $kind['mime']) : null;
                    $file = $put + ['thumb' => $thumb, 'mime' => $kind['mime'], 'kind' => $kind['kind'], 'orig' => \CW\Files\FileStore::cleanName($up['name']),
                        'reservation' => $allowance, 'token' => bin2hex(random_bytes(16))];
                }
                try {
                    if (self::$beforeSend !== null) {
                        (self::$beforeSend)(); // tests: the same key sent at the same moment by another request; a person switched off meanwhile
                    }
                    // the mention ids as sent: the send filters them under its locks (M21)
                    $store->send($me, $c, $text, $file, $key, $c === 'team' ? $req->field('mentions') : null, $fp, $allowance);
                    $allowance = null; // gone with the message
                    if (self::$afterSend !== null) {
                        (self::$afterSend)(); // tests: the commit's answer lost (M5)
                    }
                } catch (\Throwable $e) {
                    // A commit whose answer is lost (M5): the row is looked for before the file is touched. There with THIS file (its token):
                    // it was sent, the file is kept. There with another (the same key sent twice at once: the other request's): the same
                    // message, this file goes. Not there: the file goes. The look-up fails too: the file stays for the orphan sweep, its
                    // reservation for the clean-up (RESERVATION_MINUTES).
                    $known = true;
                    try {
                        $row = ChatAccess::keyed($ctx->db, $me, $key);
                        $shown = $row !== null && hash_equals($row['request_fp'], $fp) ? ChatAccess::message($ctx->db, $me, $row['pub']) : null;
                    } catch (\Throwable) {
                        $row = null;
                        $shown = null;
                        $known = false;
                    }
                    $mine = $shown !== null && $file !== null && ($shown['f_token'] ?? null) === $file['token'];
                    if ($file !== null && $known && !$mine && !self::dropFile($ctx, $dir, $file)) {
                        $allowance = null; // its file could not be queued: the reservation stays (the clean-up takes it)
                    }
                    if (!$known) {
                        $allowance = null;
                    }
                    if ($shown !== null) {
                        return ['msg' => ChatView::message($shown, $me, ChatPeople::labels($ctx->db))];
                    }
                    throw $e;
                }
            } finally {
                if ($allowance !== null) {
                    try {
                        ChatFiles::unreserve($ctx->db, $allowance); // a send that failed gives its allowance back (#13)
                    } catch (\Throwable) {
                        // the clean-up takes it after RESERVATION_MINUTES
                    }
                }
                if ($slot !== null) {
                    ChatFiles::release($ctx->db, $slot);
                }
            }
            $row = ChatAccess::keyed($ctx->db, $me, $key) ?? throw ChatErrors::refuse('chat_failed', 500);
            return ['msg' => self::sent($ctx, $row, $fp, $me)];
        });
    }

    /**
     * My message sent with a key, as the page gets it: the same fingerprint or 409 chat_key_reused; past its 12 months 409 chat_gone (its
     * content is read only through ChatAccess::message, which keeps the rule: M12).
     *
     * @param array{pub: string, request_fp: string, live: bool} $row
     * @return array<string, mixed>
     */
    private static function sent(Context $ctx, array $row, string $fp, int $me): array
    {
        if (!hash_equals($row['request_fp'], $fp)) {
            throw ChatErrors::refuse('chat_key_reused', 409);
        }
        $m = $row['live'] ? ChatAccess::message($ctx->db, $me, $row['pub']) : null;
        return $m === null ? throw ChatErrors::refuse('chat_gone', 409) : ChatView::message($m, $me, ChatPeople::labels($ctx->db));
    }

    public function edit(Context $ctx): HtmlResponse
    {
        return $this->answer($ctx, 'edit', static function (array $s, int $me) use ($ctx): array {
            $pub = (string) $ctx->req->field('m');
            $rev = self::int($ctx->req->field('r'));
            (new ChatStore($ctx->db, $ctx->chatKey()))->edit($me, $pub, $rev, $ctx->req->field('text') ?? '', $ctx->req->field('mentions'), $s['max_chars']);
            $row = ChatAccess::message($ctx->db, $me, $pub) ?? throw ChatErrors::refuse('chat_not_found', 404);
            return ['msg' => ChatView::message($row, $me, ChatPeople::labels($ctx->db))];
        });
    }

    public function delete(Context $ctx): HtmlResponse
    {
        return $this->answer($ctx, 'delete', static function (array $s, int $me) use ($ctx): array {
            $pub = (string) $ctx->req->field('m');
            $done = (new ChatStore($ctx->db, $ctx->chatKey()))->delete($me, $pub, self::int($ctx->req->field('r')));
            // the file's names were queued with the delete; unlinked now when the folder is safe (else the nightly run retries them)
            if ($done['names'] !== [] && ChatFiles::check($ctx->db) === null) {
                ChatFiles::forget($ctx->db, ChatFiles::drop(ChatFiles::dir(), $done['names']));
            }
            $row = ChatAccess::message($ctx->db, $me, $pub) ?? throw ChatErrors::refuse('chat_not_found', 404);
            return ['msg' => ChatView::message($row, $me, ChatPeople::labels($ctx->db))];
        });
    }

    public function read(Context $ctx): HtmlResponse
    {
        return $this->answer($ctx, 'read', static function (array $s, int $me) use ($ctx): array {
            $conv = ChatAccess::conversation($ctx->db, $me, self::c($ctx->req->field('c'))) ?? throw ChatErrors::refuse('chat_not_found', 404);
            $left = (new ChatStore($ctx->db, $ctx->chatKey()))->read($me, $conv['id'], self::int($ctx->req->field('n')));
            return ['me' => $me, 'unread' => $left];
        });
    }

    public function go(Context $ctx): HtmlResponse
    {
        return $this->answer($ctx, 'go', static function (array $s, int $me) use ($ctx): array {
            $to = ChatLinks::go($ctx->db, $ctx->me(), trim((string) $ctx->req->field('n')));
            return $to === null ? throw ChatErrors::refuse('chat_not_found', 404) : ['to' => $to];
        });
    }

    /**
     * POST /ui/chat/ticket (passive; the final review's H5): single-use download tickets for files the reader may open (k: up to 40 tokens,
     * comma-separated; v=thumb for their thumbnails): {"tickets": {token: ticket}}; a file not visible gets none, exactly as a made-up one.
     */
    public function ticket(Context $ctx): HtmlResponse
    {
        return $this->answer($ctx, 'ticket', static function (array $s, int $me) use ($ctx): array {
            // the field read only as far as its first MAX_PER_ASK pieces (the re-read's #6)
            $tokens = array_values(array_filter(ChatPolicy::split($ctx->req->field('k'), ChatTickets::MAX_PER_ASK), static fn (string $t): bool => preg_match('/^[0-9a-f]{32}$/D', $t) === 1));
            return ['tickets' => (object) ChatTickets::mint($ctx->db, $me, $tokens, $ctx->req->field('v') === 'thumb')];
        });
    }

    /**
     * GET /ui/chat/file?t=<ticket>: the file (or the thumbnail) a single-use ticket of this person names (H5: the file's own token is never an
     * address), checked again: the message visible, not deleted, under 12 months; a hardened download (attachment, CSP sandbox; the kernel adds
     * nosniff and no-store; no referrer), a regular file of its recorded size and sha256 only. No ticket, another person's, used, expired, a
     * file deleted meanwhile ("This file was deleted"), chat.mode off: the same 404 page.
     */
    public function file(Context $ctx): HtmlResponse
    {
        try {
            return ChatErrors::run('file', function () use ($ctx): HtmlResponse {
                if (ChatPolicy::settings($ctx->db)['mode'] !== 'on' || !ChatPeople::is($ctx->db, $ctx->me()->id)) {
                    throw ChatErrors::refuse('chat_not_found', 404);
                }
                $t = ChatTickets::take($ctx->db, $ctx->me()->id, (string) $ctx->req->param('t')) ?? throw ChatErrors::refuse('chat_not_found', 404);
                $f = ChatAccess::file($ctx->db, $ctx->me()->id, $t['token']) ?? throw ChatErrors::refuse('chat_not_found', 404);
                $thumb = $t['thumb'];
                if ($thumb && ($f['thumb_as'] === null || $f['thumb_sha256'] === null || $f['thumb_bytes'] === null)) {
                    throw ChatErrors::refuse('chat_not_found', 404);
                }
                $dir = ChatFiles::dir();
                if (ChatFiles::check($ctx->db, $dir) !== null) {
                    throw ChatErrors::refuse('chat_folder', 503);
                }
                if ($thumb) {
                    $bytes = ChatFiles::read($dir, (string) $f['thumb_as'], (int) $f['thumb_bytes'], (string) $f['thumb_sha256']);
                    $res = FilesController::download($bytes, 'image/jpeg', ChatFiles::downloadName($f['name'], 'jpg'));
                } else {
                    $bytes = ChatFiles::read($dir, $f['stored_as'], $f['size'], $f['sha256']);
                    $res = FilesController::download($bytes, $f['mime'], ChatFiles::downloadName($f['name'], ChatFiles::TYPES[$f['mime']]['ext'] ?? 'bin'));
                }
                return $res->withHeader('Referrer-Policy', 'no-referrer');
            }, static fn (string $m) => $ctx->log($m));
        } catch (CwException $e) {
            if ($e->errorCode === 'chat_file_bad') {
                $ctx->log('chat file chat_file_bad'); // a changed or non-regular file: never served (M15)
            }
            $code = in_array($e->errorCode, ['chat_not_found', 'chat_gone_file'], true) ? 'chat_not_found' : $e->errorCode;
            return $ctx->error($e->httpStatus === 404 ? 404 : $e->httpStatus, $code, Words::CHAT_ERROR[$code] ?? Words::CHAT_ERROR['chat_failed']);
        }
    }

    /**
     * The chat's part of a live draft page's poll (PLAN 2.11, 4.6; LiveController::beat): the poll's answer, {"mode": "off"}, or
     * {"error": code, "status": the status the poll's own route would have answered} (logged by its code), never an exception: a chat part that fails never breaks the live poll. It runs after the live
     * part has finished, on the request's connection, only when no transaction is open on it (ChatPoll::snapshot; lesson 62; CH13).
     *
     * @return array<string, mixed>
     */
    public static function livePart(Context $ctx): array
    {
        try {
            return ChatErrors::run('live', static function () use ($ctx): array {
                $s = ChatPolicy::settings($ctx->db);
                if ($s['mode'] !== 'on') {
                    return ['mode' => 'off'];
                }
                $me = $ctx->me()->id;
                if (!ChatPeople::is($ctx->db, $me)) {
                    return ['error' => 'chat_not_person', 'status' => 403];
                }
                return ChatPoll::answer($ctx->db, $me, self::pollIn($ctx->req->field('chat_c'), $ctx->req->field('chat_after'), $ctx->req->field('chat_gen')), $s);
            }, static fn (string $m) => $ctx->log($m));
        } catch (CwException $e) {
            // with the status its own poll would have answered: the page applies the same rule to both (the re-read's #18)
            return ['error' => $e->errorCode, 'status' => $e->httpStatus];
        }
    }

    /**
     * Runs a JSON action: chat.mode off answers {"mode": "off"}; a person who is not a chat person 403; a refusal {"error": code} with its
     * status (the page says the code's words); anything else 500 chat_failed / 503 chat_busy, logged by code only.
     *
     * @param \Closure(array{mode: string, max_chars: int, poll: int, open: int, hidden: int, files_max_mb: int}, int): array<string, mixed> $fn
     */
    private function answer(Context $ctx, string $where, \Closure $fn): HtmlResponse
    {
        try {
            $out = ChatErrors::run($where, static function () use ($ctx, $fn): array {
                $s = ChatPolicy::settings($ctx->db);
                if ($s['mode'] !== 'on') {
                    return ['mode' => 'off'];
                }
                $me = $ctx->me()->id;
                if (!ChatPeople::is($ctx->db, $me)) {
                    throw ChatErrors::refuse('chat_not_person', 403);
                }
                return $fn($s, $me);
            }, static fn (string $m) => $ctx->log($m));
            return $ctx->json($out);
        } catch (CwException $e) {
            return $ctx->json(['error' => $e->errorCode], $e->httpStatus);
        }
    }

    /** @return array{c: ?string, after: int, gen: int} */
    private static function pollIn(?string $c, ?string $after, ?string $gen): array
    {
        return ['c' => $c === null || $c === '' ? null : self::c($c), 'after' => self::int($after), 'gen' => self::int($gen)];
    }

    private static function c(?string $c): string
    {
        return $c !== null && preg_match(self::C, $c) === 1 ? $c : throw ChatErrors::refuse('chat_bad', 400);
    }

    private static function int(?string $v): int
    {
        return $v !== null && preg_match('/^(0|[1-9][0-9]{0,17})$/D', $v) === 1 ? (int) $v : 0;
    }

    /**
     * A file stored for a send that did not go in: unlinked; a name that could not be (and its bytes) waits in the queue of names to unlink,
     * still counted against the cap, BEFORE the reservation goes (the re-read's #15). False when even that failed (the reservation then stays
     * for the clean-up, the file for the orphan sweep).
     *
     * @param array{name: string, bytes: int, thumb: ?array{name: string, bytes: int}, reservation: int, token: string} $file
     */
    private static function dropFile(Context $ctx, string $dir, array $file): bool
    {
        try {
            $sizes = [$file['name'] => $file['bytes']] + ($file['thumb'] === null ? [] : [$file['thumb']['name'] => $file['thumb']['bytes']]);
            $gone = ChatFiles::drop($dir, array_keys($sizes));
            ChatFiles::queue($ctx->db, array_diff_key($sizes, array_flip($gone)));
            ChatFiles::unreserve($ctx->db, $file['reservation']);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
