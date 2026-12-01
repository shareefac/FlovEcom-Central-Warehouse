<?php

declare(strict_types=1);

namespace CW\Ui\Controller;

use CW\Clock;
use CW\CwException;
use CW\Queues\OrdersOnlyExceptions;
use CW\Ui\Context;
use CW\Ui\Html;
use CW\Ui\HtmlResponse;
use CW\Ui\Words;

/**
 * Store listings > More > Shop items not linked (CW-1145, docs/decisions.md HY5): the item codes a paid order of a shop whose orders only
 * hold and take stock (Hayati Vapes) named that CW could not link, so no stock is held for them: which shop, which order, the code, why,
 * how many units, since when. Everyone with linking.view looks (the open ones, or the closed ones with how and by whom); a matching lead or
 * a manager closes one by hand with a reason (OrdersOnlyExceptions::close, checked again there). They also close by themselves when the
 * code links or the order is cancelled.
 */
final class ShopItemsController
{
    public const PATH = '/ui/review/shop-items';
    /** The Close form's address (outside /ui/review/, whose POSTs are matching decisions for a deciding role: a manager closes too). */
    public const CLOSE = '/ui/shop-items';

    public function index(Context $ctx, int $status = 200, ?CwException $error = null): HtmlResponse
    {
        $show = $ctx->req->param('show') === 'closed' ? 'closed' : 'open';
        $may = OrdersOnlyExceptions::mayClose($ctx->me()->roles);
        $rows = [];
        foreach ((new OrdersOnlyExceptions($ctx->db))->list($show) as $r) {
            $rows[] = $r + [
                'why' => Words::of('SHOP_ITEM_WHY', $r['reason']),
                'since' => Html::when($r['first_seen_at']),
                'closed' => $r['closed_at'] === null ? null : Words::say('SHOP_ITEMS', 'closed_' . ($r['closed_how'] ?? 'person'), Html::when($r['closed_at']),
                    (string) ($r['closed_by'] ?? ''), (string) ($r['closed_note'] ?? '')),
            ];
        }
        $notice = $ctx->req->param('notice') === 'closed' ? Words::SHOP_ITEMS['notice_closed'] : null;
        return $ctx->page('shop_items', ['rows' => $rows, 'show' => $show, 'canClose' => $may, 'action' => self::PATH, 'closeAction' => self::CLOSE,
            'error' => $error === null ? null : Words::error($error->errorCode, $error->getMessage()), 'errorCode' => $error?->errorCode,
            'reasonMin' => OrdersOnlyExceptions::REASON_MIN, 'reasonMax' => OrdersOnlyExceptions::REASON_MAX,
            'lookOnly' => $may ? null : Words::SHOP_ITEMS['who_closes'], 'now' => Clock::db(Clock::now())], $status,
            ['title' => Words::title('shop_items'), 'active' => 'shop_items', 'notice' => $notice]);
    }

    /** POST /ui/shop-items/{id}/close: `reason` (10 characters or more). */
    public function close(Context $ctx): HtmlResponse
    {
        try {
            (new OrdersOnlyExceptions($ctx->db))->close($ctx->caller(), $ctx->id(), (string) ($ctx->req->field('reason') ?? ''));
        } catch (CwException $e) {
            return $this->index($ctx, $e->httpStatus, $e);
        }
        return HtmlResponse::redirect(Html::url(self::PATH, ['notice' => 'closed']));
    }
}
