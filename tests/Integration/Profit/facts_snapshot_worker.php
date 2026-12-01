<?php

declare(strict_types=1);

/**
 * CW-1198 F2 (E4) concurrency-test worker: ONE order snapshot stored on a connection of its own (this slot's test schema), spawned by
 * OwnerDayFactsTest while another connection holds a daily facts' lock. Reads a JSON job on stdin: {channel, ref, body}. Prints "started",
 * then, when the snapshot is stored, a JSON line {result, ms} (or {error, ms}).
 */

use CW\Profit\OrderSnapshots;
use CW\Tests\Support\TestDb;

require dirname(__DIR__, 3) . '/vendor/autoload.php';
date_default_timezone_set('UTC');

$job = json_decode((string) fgets(STDIN), true, 512, JSON_THROW_ON_ERROR);
$db = TestDb::connect();
fwrite(STDOUT, "started\n");
fflush(STDOUT);
$t = microtime(true);
try {
    $r = (new OrderSnapshots($db))->store((int) $job['channel'], (string) $job['ref'], $job['body'], 'api');
    fwrite(STDOUT, json_encode(['result' => $r['result'], 'ms' => (int) round((microtime(true) - $t) * 1000)], JSON_THROW_ON_ERROR) . "\n");
} catch (\Throwable $e) {
    fwrite(STDOUT, json_encode(['error' => get_class($e) . ': ' . $e->getMessage(), 'ms' => (int) round((microtime(true) - $t) * 1000)], JSON_THROW_ON_ERROR) . "\n");
}
