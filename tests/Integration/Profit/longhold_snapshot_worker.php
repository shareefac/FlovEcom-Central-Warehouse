<?php

declare(strict_types=1);

/**
 * Timing-test worker for DL92 (spawned by RoyalMailLongHoldTest while a Royal Mail store holds its order guards with a long hold): a shop's
 * snapshot of one of the bill's orders, then one run of the money job, on this slot's test schema. Reads a JSON job on stdin: {channel, ref,
 * body}. (1) The API's intake (OrderSnapshots::accept, source api, in range only), on a connection of its own as a web request's; (2) the money
 * job's run (applyQueued) on another connection set as bin/apply_order_snapshots.php sets it (row waits and guard waits of
 * QUEUE_LOCK_WAIT_SEC). Prints one JSON line: {accept, accept_ms, apply, apply_ms}.
 */

use CW\Profit\OrderSnapshots;
use CW\Tests\Support\TestDb;

require dirname(__DIR__, 3) . '/vendor/autoload.php';
date_default_timezone_set('UTC');

$job = json_decode((string) fgets(STDIN), true, 512, JSON_THROW_ON_ERROR);
$api = TestDb::connect();
$t = microtime(true);
$a = (new OrderSnapshots($api))->accept((int) $job['channel'], (string) $job['ref'], (array) $job['body'], 'api', true);
$acceptMs = (int) round((microtime(true) - $t) * 1000);
$money = TestDb::connect();
$money->exec('SET SESSION innodb_lock_wait_timeout = ' . OrderSnapshots::QUEUE_LOCK_WAIT_SEC);
$t = microtime(true);
$q = (new OrderSnapshots($money, null, null, OrderSnapshots::QUEUE_LOCK_WAIT_SEC))->applyQueued();
$applyMs = (int) round((microtime(true) - $t) * 1000);
fwrite(STDOUT, json_encode(['accept' => $a['result'], 'accept_ms' => $acceptMs, 'apply' => $q, 'apply_ms' => $applyMs], JSON_THROW_ON_ERROR) . "\n");
