<?php

declare(strict_types=1);

/**
 * CW-1259 tester worker: one process = one DB connection. Reads a JSON job on stdin ({kind: TRD|TRB, op: post|reverse, staff, id, version})
 * and prints one JSON line: ok + the record, or the refusal's code, or a crash.
 */

use CW\Caller;
use CW\CwException;
use CW\Documents\DocumentHandlers;
use CW\Documents\Documents;
use CW\Handovers\Handovers;
use CW\Tests\Support\TestDb;

require dirname(__DIR__, 3) . '/vendor/autoload.php';
date_default_timezone_set('UTC');

$job = json_decode((string) stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$db = TestDb::connect();
$docs = new Documents($db, DocumentHandlers::all($db));
$svc = $job['kind'] === 'TRB' ? Handovers::takebacks($db, $docs) : new Handovers($db, $docs);
$who = Caller::staff((int) $job['staff']);
$t = hrtime(true);
try {
    $d = match ($job['op']) {
        'post' => $svc->post($who, (int) $job['id'], (int) $job['version']),
        'reverse' => $svc->reverse($who, (int) $job['id'], 'entered_in_error', null),
    };
    echo json_encode(['ok' => true, 'id' => $d->id, 'status' => $d->status, 'number' => $d->number, 'ms' => intdiv(hrtime(true) - $t, 1_000_000)]), "\n";
} catch (CwException $e) {
    echo json_encode(['ok' => false, 'code' => $e->errorCode, 'http' => $e->httpStatus, 'ms' => intdiv(hrtime(true) - $t, 1_000_000)]), "\n";
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'crash' => get_class($e) . ': ' . substr($e->getMessage(), 0, 300)]), "\n";
}
