<?php

declare(strict_types=1);

namespace CW\Api\Controller;

use CW\Api\Context;
use CW\Api\Response;
use CW\Clock;
use CW\Profit\OrderSnapshots;

/**
 * GET /v1/snapshot-queue (CW-1204 R1 #8, Codex round 1): CW's money queue as the shops' discounts back-fills read it before they queue more
 * (connector 0.4.21, bin/snapshot_sweep.php --discounts): how many snapshots wait for the money job, how old the oldest is, and backfill_ok
 * (OrderSnapshots::queueState: below its depth and age limits, shared by the three shops, so new orders keep their headroom). Read only, in any
 * store mode (it moves nothing), a store's key; the same answer for every store.
 */
final class SnapshotQueueController
{
    public function show(Context $c): Response
    {
        return Response::ok(OrderSnapshots::queueState($c->db, Clock::now()));
    }
}
