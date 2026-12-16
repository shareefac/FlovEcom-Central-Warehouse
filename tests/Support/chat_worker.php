<?php

declare(strict_types=1);

/**
 * The staff chat's race worker (CW-1271, PLAN 7.3 ChatRaceTest; the WorkerPool / worker.php pattern): one process = one connection. Reads a
 * JSON job on stdin, waits for the common start, runs its ops in order, prints one JSON line. Ops:
 *   send     {me, c, text, key}: ChatStore::send as the route runs it (the same key again: the stored message, when its fingerprint matches)
 *   watch    {me, c, seconds}: polls the conversation the way a page does (revision after its cursor, in a snapshot) and lists every revision seen
 *   reserve  {me, bytes, cap_mb, dir}: ChatFiles::reserve
 *   hold     {ids, seconds}: holds those staff rows FOR UPDATE that long in one transaction (as staff administration does), then commits
 */

use CW\Chat\ChatAccess;
use CW\Chat\ChatFiles;
use CW\Chat\ChatPoll;
use CW\Chat\ChatStore;
use CW\CwException;
use CW\Db;
use CW\Tests\Support\TestDb;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
date_default_timezone_set('UTC');

$job = json_decode((string) stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$db = TestDb::connect();
$store = new ChatStore($db, str_repeat('k', 32));
if (isset($job['start'])) {
    @time_sleep_until((float) $job['start']);
}
$out = [];
foreach ($job['ops'] as $op) {
    try {
        switch ($op['op']) {
            case 'send':
                $fp = $store->fingerprint((string) $op['c'], (string) $op['text'], null);
                try {
                    $r = $store->send((int) $op['me'], (string) $op['c'], (string) $op['text'], null, (string) $op['key'], [], $fp);
                    $out[] = ['op' => 'send', 'status' => 200, 'no' => $r['no'], 'rev' => $r['rev'], 'conv' => $r['conversation'], 'pub' => $r['pub']];
                } catch (\Throwable $e) {
                    $row = ChatAccess::keyed($db, (int) $op['me'], (string) $op['key']);
                    $m = $row !== null && hash_equals($row['request_fp'], $fp) ? ChatAccess::message($db, (int) $op['me'], $row['pub']) : null;
                    if ($m !== null) {
                        $out[] = ['op' => 'send', 'status' => 200, 'replayed' => true, 'no' => (int) $m['msg_no'], 'rev' => (int) $m['rev'], 'pub' => (string) $m['pub']];
                        break;
                    }
                    throw $e;
                }
                break;
            case 'watch':
                $seen = [];
                $after = 0;
                $until = microtime(true) + (float) $op['seconds'];
                $last = false;
                while (true) {
                    $conv = ChatAccess::conversation($db, (int) $op['me'], (string) $op['c']);
                    if ($conv !== null) {
                        do {
                            $rows = ChatPoll::snapshot($db, static fn (): array => ChatAccess::after($db, (int) $op['me'], $conv['id'], $after, 100));
                            foreach (array_slice($rows, 0, 100) as $r) {
                                $seen[] = (int) $r['rev'];
                                $after = (int) $r['rev'];
                            }
                        } while (count($rows) > 100);
                    }
                    if ($last) {
                        break;
                    }
                    if (microtime(true) >= $until) {
                        $last = true; // one more read after the senders are done
                        usleep(300_000);
                        continue;
                    }
                    usleep(20_000);
                }
                $out[] = ['op' => 'watch', 'status' => 200, 'seen' => $seen];
                break;
            case 'reserve':
                $id = ChatFiles::reserve($db, (string) $op['dir'], (int) $op['me'], (int) $op['bytes'], (int) $op['cap_mb']);
                usleep(200_000);
                $out[] = ['op' => 'reserve', 'status' => 200, 'id' => $id];
                break;
            case 'hold':
                $db->transaction(static function (Db $db) use ($op): void {
                    $ids = array_map('intval', $op['ids']);
                    $db->all('SELECT id FROM staff_user WHERE id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ') ORDER BY id FOR UPDATE', $ids);
                    usleep((int) ((float) $op['seconds'] * 1_000_000));
                });
                $out[] = ['op' => 'hold', 'status' => 200];
                break;
            default:
                throw new \InvalidArgumentException('unknown op');
        }
    } catch (CwException $e) {
        $out[] = ['op' => $op['op'], 'status' => $e->httpStatus, 'error' => $e->errorCode];
    } catch (\Throwable $e) {
        $out[] = ['op' => $op['op'], 'status' => 500, 'error' => get_class($e) . ': ' . $e->getMessage()];
    }
}
echo json_encode(['results' => $out, 'deadlocks' => Db::deadlockRetries()], JSON_THROW_ON_ERROR), "\n";
