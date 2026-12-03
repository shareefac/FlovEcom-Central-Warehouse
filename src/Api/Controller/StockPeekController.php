<?php

declare(strict_types=1);

namespace CW\Api\Controller;

use CW\Api\Context;
use CW\Api\Response;
use CW\Availability;
use CW\CwException;

/**
 * POST /v1/stock/peek {variant_ids: [1..200 ids]} (the swap release, docs/decisions.md SW21-SW23): per variant of the calling store, what CW
 * holds on the shelf and on its way, in LISTING units, for the shop admin's packing screen ("can this item be on the shelf?"). The store's key,
 * every store mode (a read; no stock moves), never an orders_only store (Api\Kernel). No lock, no write, no idempotency row: the Idempotency-Key
 * a POST carries elsewhere is not needed here (Kernel::READ_POSTS), one sent is ignored. Strict: the body must be {variant_ids: [...]} with 1 to
 * MAX ids, each a whole number or a string of 1-64 printable characters (as GET /v1/availability takes them); a variant twice is answered once.
 */
final class StockPeekController
{
    public const MAX = 200;

    public function peek(Context $c): Response
    {
        $b = $c->json();
        $raw = $c->request->body();
        // `{"variant_ids": {}}` decodes as an empty list: refused as one (the JSON's own shape, as SnapshotBody::checkJsonShapes)
        $o = json_decode($raw, false, 16);
        if (!$o instanceof \stdClass || !property_exists($o, 'variant_ids') || !is_array($o->variant_ids)) {
            throw new CwException('bad_request', 'variant_ids must be a list of 1-' . self::MAX . ' variant ids', 400, ['field' => 'variant_ids']);
        }
        $list = $b['variant_ids'] ?? null;
        if (!is_array($list) || !array_is_list($list) || $list === [] || count($list) > self::MAX) {
            throw new CwException('bad_request', 'variant_ids must be a list of 1-' . self::MAX . ' variant ids', 400, ['field' => 'variant_ids']);
        }
        $ids = [];
        foreach ($list as $i => $v) {
            if (is_int($v) && $v >= 0) {
                $v = (string) $v;
            }
            if (!is_string($v) || strlen($v) > 64 || preg_match('/^[\x21-\x7e]+$/D', $v) !== 1) {
                throw new CwException('bad_request', "variant_ids[{$i}] must be a variant id (digits, or 1-64 printable characters)", 400, ['field' => "variant_ids[{$i}]"]);
            }
            $ids[$v] = true;
        }
        return Response::ok(['variants' => (new Availability($c->db))->peek($c->channel->id, array_map('strval', array_keys($ids)))]);
    }
}
