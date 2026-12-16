<?php

declare(strict_types=1);

namespace CW\Chat;

use CW\CwException;
use CW\Db;

/**
 * The chat's error boundary (PLAN 2.10; the plan review's M3). The kernel logs an exception's message and its whole chain of previous
 * exceptions (Ui\Kernel::describe), and a database error's message can quote the values of the statement (a duplicate key's value, a
 * check that failed): private text must never reach the log that way. So every way into src/Chat (each controller action, the live poll's
 * chat part, the housekeeping part) runs inside run(), which turns EVERY Throwable into a CwException carrying a code only: no message
 * text of the cause, no values and NO previous exception. A lock wait or a deadlock (1205, 1213) becomes 503 chat_busy (the page tries
 * again); a chat refusal keeps its own code and status; anything else is 500 chat_failed. The log line names the place, the code, the
 * cause's class and its MySQL error number: never what was sent.
 */
final class ChatErrors
{
    private const BUSY = [1205, 1213];

    /**
     * @template T
     * @param \Closure(): T $fn
     * @param (\Closure(string): void)|null $log where the one code-only line goes (the kernel's log with the request id)
     * @return T
     */
    public static function run(string $where, \Closure $fn, ?\Closure $log = null): mixed
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            $safe = self::safe($e);
            if ($safe->httpStatus >= 500 && $log !== null) {
                $mysql = Db::driverCode($e);
                $log('chat ' . preg_replace('/[^a-z_.\/]/', '', $where) . ' ' . $safe->errorCode . ' ' . (new \ReflectionClass($e))->getShortName()
                    . ($mysql === null ? '' : ' mysql=' . $mysql));
            }
            throw $safe;
        }
    }

    /** The code-only exception for $e (no message of the cause, no previous). */
    public static function safe(\Throwable $e): CwException
    {
        if ($e instanceof CwException && str_starts_with($e->errorCode, 'chat_') && preg_match('/^chat_[a-z_]{1,40}$/D', $e->errorCode) === 1) {
            $detail = array_intersect_key($e->detail, ['retry' => true]);
            return new CwException($e->errorCode, '', $e->httpStatus, $detail);
        }
        $mysql = Db::driverCode($e);
        if ($mysql !== null && in_array($mysql, self::BUSY, true)) {
            return new CwException('chat_busy', '', 503);
        }
        return new CwException('chat_failed', '', 500);
    }

    /** A chat refusal: a code (Words::CHAT_ERROR) and a status; the message is never shown (the page says the code's words). */
    public static function refuse(string $code, int $status): CwException
    {
        return new CwException($code, '', $status);
    }
}
