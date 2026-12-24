<?php

declare(strict_types=1);

namespace CW\Api\Controller;

use CW\Api\Context;
use CW\Api\Response;
use CW\Availability;
use CW\CwException;
use CW\OrdersOnlyItems;

/**
 * POST /v1/items/stock {codes: [1..200 CW item codes]} (CW-1224, docs/decisions.md HS1-HS11): per CW item code, the stock figure the three
 * websites are told for a units_per_item 1 listing of that item, for an orders_only shop (Hayati Vapes) whose own link writes its site's stock
 * (Availability::itemStock says what each entry means). The store's key; an orders_only store ONLY (Api\Kernel refuses a website first, and
 * this controller again: a website has the feed); every mode (a read: no stock moves). No lock, no idempotency row, and one thing written
 * after the answer is known: that the shop asked for these items, at most once an hour each (OrdersOnlyItems::note, CW-1313 OI2). The
 * Idempotency-Key a POST carries elsewhere is not needed here (Kernel::READ_POSTS), one sent is ignored.
 * Strict (as the other routes parse): the body must be exactly {codes: [...]} (no other key; `codes` a JSON list, never an object), with 1 to
 * MAX codes, each a string of 1-32 printable ASCII characters without a space (the commit's id rule, shorter), none twice (as sent, byte for
 * byte). Anything else: 400 bad_request naming the field, never its content. Not JSON / no body: 400 bad_json (Context::json, every route).
 */
final class ItemStockController
{
    public const MAX = 200;
    public const CODE = '/^[\x21-\x7e]{1,32}$/D';

    public function stock(Context $c): Response
    {
        if (!$c->channel->ordersOnly()) {
            // HS2 in the controller too (the kernel answers first): a website reads its figures from the feed
            throw new CwException('not_for_this_channel', 'this call is for a shop whose orders only hold and take stock in CW (orders_only)', 403);
        }
        $b = $c->json();
        // the JSON's own shape: `{"codes": {}}` decodes as an empty list and `{"codes": {"0": "x"}}` as a list (as StockPeekController)
        $o = json_decode($c->request->body(), false, 16);
        if (!$o instanceof \stdClass || array_keys(get_object_vars($o)) !== ['codes'] || array_keys($b) !== ['codes']) {
            throw new CwException('bad_request', 'the body must be {"codes": [...]} and nothing else', 400, ['field' => 'body']);
        }
        $list = $b['codes'];
        if (!is_array($o->codes) || !is_array($list) || !array_is_list($list) || $list === [] || count($list) > self::MAX) {
            throw new CwException('bad_request', 'codes must be a list of 1-' . self::MAX . ' CW item codes', 400, ['field' => 'codes']);
        }
        $seen = [];
        $codes = [];
        foreach ($list as $i => $v) {
            if (!is_string($v) || preg_match(self::CODE, $v) !== 1) {
                throw new CwException('bad_request', "codes[{$i}] must be a CW item code (1-32 printable characters, no space)", 400, ['field' => "codes[{$i}]"]);
            }
            if (isset($seen[$v])) {
                throw new CwException('bad_request', "codes[{$i}] was already asked: each code once", 400, ['field' => "codes[{$i}]"]);
            }
            $seen[$v] = true;
            $codes[] = $v;
        }
        $answer = (new Availability($c->db))->itemStock($c->channel->id, $codes);
        // CW-1313 (OI2): which items the shop's link asks for, for the staff pages; after the answer is worked out, and never a reason to fail it.
        OrdersOnlyItems::note($c->db, $c->channel->id, array_column($answer['items'], 'item'));
        return Response::ok($answer);
    }
}
