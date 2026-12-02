<?php

declare(strict_types=1);

namespace CW\Api\Controller;

use CW\Api\Context;
use CW\Api\Response;
use CW\Clock;
use CW\CwException;
use CW\Profit\SaleDiscounts;

/**
 * POST /v1/order-discounts (CW-1204 F2, docs/decisions.md PC12): a shop's back-fill of its orders' points spent and coupon codes (connector
 * 0.4.21, bin/snapshot_sweep.php --discounts). Writes ONLY the discount tables (sale_discount, sale_discount_entry): never a money table,
 * never an order snapshot, never the money job's queue (SaleDiscounts::backfill). A website's key only (an orders_only shop: 403 from the
 * kernel); any store mode (display data). Body: {"orders": [{"order_ref": "...", "discounts": [<the snapshot list's entries>],
 * "as_of": "<UTC time the shop read it>"}, ...]}, 1 to SaleDiscounts::BACKFILL_MAX_ORDERS orders (else 400 bad_request, nothing written);
 * at most MAX_BYTES. Answer 200: {"results": [{"order_ref", "result": written|skipped_newer|unknown_order|bad, "field"?}], "written": n,
 * "skipped_newer": n, "unknown_order": n, "bad": n}. ONE call at a time per shop (a second while one runs: 429 busy, Retry-After 2): with
 * the batch cap that bounds the work a shop can ask for. Needs an Idempotency-Key like every POST; nothing is stored under it (the same
 * call again writes the same rows).
 */
final class OrderDiscountsController
{
    /** The largest body: 200 orders of up to 20 entries each, with room. */
    public const MAX_BYTES = 1048576;

    public function post(Context $c): Response
    {
        $c->request->body(self::MAX_BYTES);
        $json = $c->json();
        $orders = $json['orders'] ?? null;
        if (!is_array($orders) || !array_is_list($orders) || $orders === [] || count($orders) > SaleDiscounts::BACKFILL_MAX_ORDERS) {
            throw new CwException('bad_request', 'orders must be a list of 1 to ' . SaleDiscounts::BACKFILL_MAX_ORDERS . ' orders', 400, ['field' => 'orders']);
        }
        $lock = 'cw_order_discounts:' . sha1(($c->db->settings->database ?? '') . ':' . (string) $c->channel->id);
        if ((int) $c->db->value('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) {
            return Response::error(429, 'busy', 'another back-fill call of this shop is being worked: send the next one after it')->withHeader('Retry-After', '2');
        }
        try {
            $results = SaleDiscounts::backfill($c->db, $c->channel->id, $orders, Clock::now());
        } finally {
            try {
                $c->db->value('SELECT RELEASE_LOCK(?)', [$lock]);
            } catch (\Throwable) {
                // the connection is gone: MySQL released it with the session
            }
        }
        $n = array_count_values(array_column($results, 'result'));
        return Response::ok(['results' => $results, 'written' => $n['written'] ?? 0, 'skipped_newer' => $n['skipped_newer'] ?? 0,
            'unknown_order' => $n['unknown_order'] ?? 0, 'bad' => $n['bad'] ?? 0]);
    }
}
