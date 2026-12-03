<?php

declare(strict_types=1);

/**
 * Concurrency-test worker of the swap release (spawned by SwapMoneyTest): this slot's test schema. Reads a JSON job on stdin {channel, ref, body,
 * start}, waits until `start` (microtime: both workers begin at the same moment) and stores the snapshot as the bulk files do (accept + the money
 * work at once: OrderSnapshots::store), with CW's clock on 3 Dec 2026. Last line: JSON {result} or {error}.
 */

use CW\Profit\OrderSnapshots;
use CW\Tests\Support\TestDb;

require dirname(__DIR__, 3) . '/vendor/autoload.php';
date_default_timezone_set('UTC');

$job = json_decode((string) fgets(STDIN), true, 512, JSON_THROW_ON_ERROR);
$db = TestDb::connect();
@time_sleep_until((float) $job['start']);
try {
    $r = (new OrderSnapshots($db, static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-03 18:00:00', new \DateTimeZone('UTC'))))
        ->store((int) $job['channel'], (string) $job['ref'], $job['body'], 'bulk');
    fwrite(STDOUT, json_encode(['result' => $r['result']], JSON_THROW_ON_ERROR) . "\n");
} catch (\Throwable $e) {
    fwrite(STDOUT, json_encode(['error' => get_class($e) . ': ' . $e->getMessage()], JSON_THROW_ON_ERROR) . "\n");
}
