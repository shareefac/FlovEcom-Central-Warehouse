<?php

declare(strict_types=1);

namespace CW\Chat;

use CW\Db;

/**
 * The owner's 12 months (choice 5; PLAN 1.7, 6.7; the plan review's H8, H9; lessons 14, 36, 43): the nightly part of Ops\Housekeeping.
 *
 *   rows     in chunks, one transaction each: the file names of messages sent more than KEEP_MONTHS ago are queued in chat_file_gone, then
 *            those messages go (their file rows by cascade). This runs EVEN WHEN THE FOLDER IS MISSING: the names wait in the queue. The
 *            conversations touched have their unread counters counted again. Conversation rows and read markers stay (a few dozen rows).
 *   holds    space reservations older than an hour (a crashed upload's) go, and download tickets older than an hour (ChatTickets).
 *   files    only when the folder passes ChatFiles::check (its own realpath, the owner's only, clear of every other store, marked with this
 *            schema): each queued name is unlinked (a name already gone counts) and leaves the queue; one that cannot be unlinked stays, its
 *            tries counted, for the next night. Then the orphan sweep: chat- names and .part files older than a day that no row names.
 * Reads ids, dates and stored names only, never a text or a file's name. A dry run counts and changes nothing. The time limit is the
 * housekeeping's own, checked before every chunk.
 */
final class ChatRetention
{
    /**
     * @param \Closure(): int $tick the monotonic clock (ns)
     * @return array{chat_messages: array{cutoff: string, removed: int, done: bool}, chat_files: array{cutoff: string, removed: int, done: bool, kept_reason?: string}}
     */
    public static function run(Db $db, int $chunk, int $deadline, \Closure $tick, bool $dryRun, ?string $dir = null): array
    {
        $cut = (string) $db->value('SELECT NOW(6) - INTERVAL ' . ChatPolicy::KEEP_MONTHS . ' MONTH');
        $old = 'created_at < NOW(6) - INTERVAL ' . ChatPolicy::KEEP_MONTHS . ' MONTH';
        $dir ??= ChatFiles::dir();
        if ($dryRun) {
            $why = ChatFiles::check($db, $dir);
            $waiting = (int) $db->value('SELECT COUNT(*) FROM chat_file_gone');
            $files = (int) $db->value('SELECT COUNT(*) + COUNT(f.thumb_as) FROM chat_file f JOIN chat_message m ON m.id = f.message_id WHERE m.' . $old);
            return ['chat_messages' => ['cutoff' => $cut, 'removed' => (int) $db->value('SELECT COUNT(*) FROM chat_message WHERE ' . $old), 'done' => true],
                'chat_files' => ['cutoff' => $cut, 'removed' => $waiting + $files, 'done' => true]
                    + ($why === null ? [] : ['kept_reason' => self::reason($why, $waiting + $files)])];
        }
        $removed = 0;
        $done = true;
        $touched = [];
        while (true) {
            if ($tick() >= $deadline) {
                $done = false;
                break;
            }
            $rows = $db->all('SELECT id, conversation_id FROM chat_message WHERE ' . $old . ' ORDER BY created_at, id LIMIT ' . max(1, $chunk));
            if ($rows === []) {
                break;
            }
            $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
            foreach ($rows as $r) {
                $touched[(int) $r['conversation_id']] = true;
            }
            $in = implode(', ', array_fill(0, count($ids), '?'));
            $removed += $db->transaction(static function (Db $db) use ($ids, $in): int {
                // the names first (durable, lesson 14), then the rows; a file row goes with its message (ON DELETE CASCADE)
                $db->exec("INSERT INTO chat_file_gone (stored_as, bytes, queued_at, tries) SELECT f.stored_as, f.size_bytes, NOW(6), 0 FROM chat_file f "
                    . "WHERE f.message_id IN ({$in}) ON DUPLICATE KEY UPDATE tries = chat_file_gone.tries", $ids);
                $db->exec("INSERT INTO chat_file_gone (stored_as, bytes, queued_at, tries) SELECT f.thumb_as, f.thumb_bytes, NOW(6), 0 FROM chat_file f "
                    . "WHERE f.message_id IN ({$in}) AND f.thumb_as IS NOT NULL ON DUPLICATE KEY UPDATE tries = chat_file_gone.tries", $ids);
                return $db->exec("DELETE FROM chat_message WHERE id IN ({$in})", $ids);
            });
            if (count($rows) < $chunk) {
                break;
            }
        }
        foreach (array_keys($touched) as $conv) {
            ChatStore::recount($db, $conv);
        }
        $db->exec('DELETE FROM chat_upload WHERE made_at < NOW(6) - INTERVAL ' . ChatPolicy::RESERVATION_MINUTES . ' MINUTE');
        ChatTickets::purge($db, $chunk, $tick, $deadline);

        $why = ChatFiles::check($db, $dir);
        if ($why !== null) {
            $waiting = (int) $db->value('SELECT COUNT(*) FROM chat_file_gone');
            return ['chat_messages' => ['cutoff' => $cut, 'removed' => $removed, 'done' => $done],
                'chat_files' => ['cutoff' => $cut, 'removed' => 0, 'done' => $waiting === 0, 'kept_reason' => self::reason($why, $waiting)]];
        }
        $unlinked = 0;
        $filesDone = true;
        $after = '';
        while (true) {
            if ($tick() >= $deadline) {
                $filesDone = false;
                break;
            }
            $names = array_map('strval', $db->column('SELECT stored_as FROM chat_file_gone WHERE stored_as > ? ORDER BY stored_as LIMIT ' . max(1, $chunk), [$after]));
            if ($names === []) {
                break;
            }
            $after = (string) end($names);
            $gone = ChatFiles::drop($dir, $names);
            if ($gone !== []) {
                $in = implode(', ', array_fill(0, count($gone), '?'));
                $db->exec("DELETE FROM chat_file_gone WHERE stored_as IN ({$in})", $gone);
                $unlinked += count($gone);
            }
            $kept = array_values(array_diff($names, $gone));
            if ($kept !== []) {
                $in = implode(', ', array_fill(0, count($kept), '?'));
                $db->exec("UPDATE chat_file_gone SET tries = LEAST(tries + 1, 65535) WHERE stored_as IN ({$in})", $kept);
            }
        }
        // the orphan sweep: streamed, in batches, within the same time limit, never a name still queued (M14)
        $swept = $filesDone ? ChatFiles::sweep($db, $dir, time(), $tick, $deadline) : ['removed' => 0, 'done' => false];
        $unlinked += $swept['removed'];
        $waiting = (int) $db->value('SELECT COUNT(*) FROM chat_file_gone');
        return ['chat_messages' => ['cutoff' => $cut, 'removed' => $removed, 'done' => $done],
            'chat_files' => ['cutoff' => $cut, 'removed' => $unlinked, 'done' => $filesDone && $swept['done'] && $waiting === 0]
                + ($waiting === 0 ? [] : ['kept_reason' => $waiting . ' file(s) could not be removed yet: tried again next night'])];
    }

    private static function reason(string $why, int $waiting): string
    {
        return ($why === 'chat_folder_unmarked' ? 'the chat folder has no marker for this database' : 'the chat folder is missing or not safe to use')
            . ': nothing was deleted from it; ' . $waiting . ' file(s) wait';
    }
}
