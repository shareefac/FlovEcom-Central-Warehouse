<?php

declare(strict_types=1);

namespace CW\Ui\Controller;

use CW\Counts\CountSheets;
use CW\Counts\CountToday;
use CW\CwException;
use CW\Documents\Documents;
use CW\Ui\Context;
use CW\Ui\Html;
use CW\Ui\HtmlResponse;
use CW\Ui\Router;
use CW\Ui\UiRequest;
use CW\Ui\Words;

/**
 * Inventory › Counts › Count today (the swap release, docs/decisions.md SW18-SW20; DESIGN D4): the owner's count list (CW\Counts\CountToday).
 *
 *   Not found on the shelf   the open not_on_shelf marks, newest first: the item (its page), the warehouse, CW's shelf figure and what is on its
 *                            way there now, times reported, the first and the last report (when, the shop, the order: its Profit page), and for
 *                            the people who count a link to count it (a count sheet) and, under More, "Clear" with a note.
 *   Below zero now           the items CW holds below zero at a selling warehouse (stock_balance; the old negative_on_hand marks are not read).
 *
 * Who: documents.view looks; doc.CNT.post clears (the POST route; checked again by CountToday under the row's lock, never admin). A clear goes
 * back to the page with its line; a refusal draws the page again with the words, nothing changed. No script. Plain words: Words::COUNT_TODAY.
 */
final class CountTodayController
{
    public const PATH = '/ui/stock/count-today';

    public static function routes(Router $r): void
    {
        $c = new self();
        $r->add('GET', self::PATH, 'documents.view', $c->index(...));
        $r->add('POST', self::PATH . '/{id}/clear', 'doc.' . CountSheets::TYPE . '.post', $c->clear(...));
    }

    public function index(Context $ctx, int $status = 200, ?CwException $error = null, ?array $typed = null): HtmlResponse
    {
        $svc = new CountToday($ctx->db);
        $marks = $svc->marks();
        $below = $svc->belowZero();
        $canCount = Documents::mayPost($ctx->me()->roles, CountSheets::TYPE);
        $canProfit = $ctx->me()->can('profit.view');
        $typedId = isset($typed['id']) ? (int) $typed['id'] : null;
        $onPage = false;
        $rows = [];
        foreach ($marks['rows'] as $m) {
            $mine = $typedId === $m['id'];
            $onPage = $onPage || $mine;
            $report = static function (?array $r) use ($canProfit): ?array {
                if ($r === null) {
                    return null;
                }
                return $r + ['href' => $canProfit && $r['channel_id'] !== null && $r['order_ref'] !== null
                    ? Html::url(ProfitController::PATH . '/orders/view', ['store' => (string) $r['channel_id'], 'ref' => $r['order_ref']]) : null];
            };
            $rows[] = array_merge($m, ['first' => $report($m['first']), 'last' => $report($m['last']), 'clear_action' => self::PATH . '/' . $m['id'] . '/clear',
                'typed_note' => $mine ? (string) ($typed['note'] ?? '') : '', 'clear_error' => $mine && $error !== null ? self::plain($error) : null,
                'error_code' => $mine ? $error?->errorCode : null]);
        }
        return $ctx->page('stock_count_today', [
            'rows' => $rows,
            'total' => $marks['total'],
            'shown' => $marks['total'] > count($rows) ? Words::say('COUNT_TODAY', 'shown', count($rows), $marks['total']) : null,
            'below' => $below['rows'],
            'belowShown' => $below['total'] > count($below['rows']) ? Words::say('COUNT_TODAY', 'below_shown', count($below['rows']), $below['total']) : null,
            'canCount' => $canCount,
            'countHref' => CountsController::PATH . '#new',
            'lookOnly' => $canCount ? null : Words::whoCan('doc.' . CountSheets::TYPE . '.post'),
            'noteMin' => \CW\Queues\QueueRules::NOTE_MIN,
            'noteMax' => \CW\Queues\QueueRules::NOTE_MAX,
            'error' => $error !== null && !$onPage ? self::plain($error) : null,
            'errorCode' => $error !== null && !$onPage ? $error->errorCode : null,
        ], $status, ['title' => Words::title('count_today'), 'notice' => $error === null ? self::notice($ctx) : null]);
    }

    /** POST {id}/clear: "Clear", with `note`. */
    public function clear(Context $ctx): HtmlResponse
    {
        $id = $ctx->id();
        $note = (string) ($ctx->req->field('note') ?? '');
        try {
            (new CountToday($ctx->db))->clear($ctx->caller(), $id, $note);
        } catch (CwException $e) {
            return $this->index($ctx, $e->httpStatus, $e, ['id' => $id, 'note' => mb_substr($note, 0, 600)]);
        }
        return HtmlResponse::redirect(Html::url(self::PATH, ['notice' => 'cleared', 'row' => (string) $id]));
    }

    /** A refusal in plain words (the count sheets' and the general ones). */
    public static function plain(CwException $e): string
    {
        return Words::COUNT_TODAY['error_' . $e->errorCode] ?? CountsController::plain($e);
    }

    /** The line after a clear (notice=cleared, row=<id>): the item's name. */
    private static function notice(Context $ctx): ?string
    {
        $id = UiRequest::id($ctx->req->param('row'));
        if ($ctx->req->param('notice') !== 'cleared' || $id === null) {
            return null;
        }
        $name = $ctx->db->value("SELECT s.name FROM count_review r JOIN sku s ON s.id = r.sku_id WHERE r.id = ? AND r.source = 'not_on_shelf' AND r.resolution = 'cleared'", [$id]);
        return $name === null ? null : Words::say('COUNT_TODAY', 'cleared', (string) $name);
    }
}
