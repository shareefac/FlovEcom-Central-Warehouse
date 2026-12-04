<?php

declare(strict_types=1);

namespace CW\Ui\Controller;

use CW\CwException;
use CW\Db;
use CW\Expenses\ExpenseAccess;
use CW\Expenses\ExpenseMoney;
use CW\Profit\PaypalCodes;
use CW\Profit\PaypalFees;
use CW\Profit\PaypalLooks;
use CW\Profit\ProfitViews;
use CW\OpResult;
use CW\Ui\Context;
use CW\Ui\FormOnce;
use CW\Ui\Html;
use CW\Ui\HtmlResponse;
use CW\Ui\Words;

/**
 * Profit › PayPal to look at (CW-1177, 0094; docs/decisions.md PPF82): the PayPal rows CW flags ("needs a look"), the newest first, each with
 * when, PayPal's own name of its type, money in or out, the fee, why CW flags it and PayPal's whole transaction id (the owner searches PayPal
 * with it). A row of money going out with no fee (PaypalFees::closable) gets a note box and two buttons, Business cost and Not business, for
 * a person with the Expenses job (expenses.edit, checked again by PaypalFees inside its transaction); every other row says the CW team looks
 * at it. The rows closed by a person are listed below with Open again. Finance and the business owner look (profit.view). The two POSTs need
 * BOTH permissions (round 1, R4): expenses.edit at the router, profit.view here before anything else (a person who cannot see the page never
 * acts on it, nor gets its lists in an answer). One effect per form (round 1, R12): a hidden form_key; the same form sent again replays the
 * first answer (FormOnce::stored, then the work in its own transactions, then FormOnce::run stores the 303). They answer 303 back to the page
 * with a notice of a fixed list; a refusal shows the page again with its words.
 */
final class PaypalLooksController
{
    public const PATH = '/ui/profit/paypal';
    public const PERM_VIEW = 'profit.view';
    public const PERM_EDIT = ExpenseAccess::PERM_EDIT;
    private const NOTICES = ['closed_business', 'closed_not_business', 'reopened'];

    public function list(Context $ctx): HtmlResponse
    {
        $n = (string) ($ctx->req->param('notice') ?? '');
        return $this->page($ctx, 200, null, in_array($n, self::NOTICES, true) ? $n : null);
    }

    /** POST {id}/close: choice (business_cost | not_business), note, seen (the row's version the page showed), form_key. */
    public function close(Context $ctx): HtmlResponse
    {
        if (!$ctx->me()->can(self::PERM_VIEW)) {
            return self::noView($ctx);
        }
        $id = $ctx->id();
        $choice = self::text($ctx, 'choice');
        try {
            $note = self::note($ctx);
            $seen = self::seen($ctx);
            $request = ['row' => $id, 'choice' => $choice, 'note' => $note, 'seen' => $seen];
            $done = FormOnce::stored($ctx, 'ui.paypal.close', $request);
            if ($done === null) {
                (new PaypalFees($ctx->db))->closeLook($ctx->caller(), $id, $seen, $choice, $note);
                $to = Html::url(self::PATH, ['notice' => $choice === 'business_cost' ? 'closed_business' : 'closed_not_business']);
                $done = FormOnce::run($ctx, 'ui.paypal.close', $request, static fn (Db $db): OpResult => OpResult::of(303, ['redirect' => $to]));
            }
        } catch (CwException $e) {
            return ExpensesController::deniedWrite($e) ? ExpensesController::denied($ctx, $e) : $this->page($ctx, $e->httpStatus, $e, null, 'close');
        }
        return FormOnce::redirect($done);
    }

    /** POST {id}/reopen: seen (the row's version the page showed), form_key. */
    public function reopen(Context $ctx): HtmlResponse
    {
        if (!$ctx->me()->can(self::PERM_VIEW)) {
            return self::noView($ctx);
        }
        $id = $ctx->id();
        try {
            $seen = self::seen($ctx);
            $request = ['row' => $id, 'seen' => $seen];
            $done = FormOnce::stored($ctx, 'ui.paypal.reopen', $request);
            if ($done === null) {
                (new PaypalFees($ctx->db))->reopenLook($ctx->caller(), $id, $seen);
                $to = Html::url(self::PATH, ['notice' => 'reopened']);
                $done = FormOnce::run($ctx, 'ui.paypal.reopen', $request, static fn (Db $db): OpResult => OpResult::of(303, ['redirect' => $to]));
            }
        } catch (CwException $e) {
            return ExpensesController::deniedWrite($e) ? ExpensesController::denied($ctx, $e) : $this->page($ctx, $e->httpStatus, $e, null, 'reopen');
        }
        return FormOnce::redirect($done);
    }

    /** The plain refusal of a POST by a person whose jobs do not show the page (round 1, R4): never its lists, nothing done. */
    private static function noView(Context $ctx): HtmlResponse
    {
        return $ctx->error(403, 'role_not_allowed', Words::PROFIT['pp_err_no_view']);
    }

    /** The note as sent: none, or text; anything else (a list from a hand-made form) is refused, never dropped (round 1, R13). */
    private static function note(Context $ctx): ?string
    {
        $raw = $ctx->req->post['note'] ?? null;
        if ($raw !== null && !is_string($raw)) {
            throw new CwException('paypal_bad_note', 'the note is not text', 422, ['field' => 'note', 'why' => 'not_text']);
        }
        return $raw;
    }

    /** @param string $action the press refused (close | reopen): its own words where "done" is (round 1b, N1) */
    private function page(Context $ctx, int $status, ?CwException $error, ?string $notice, string $action = 'close'): HtmlResponse
    {
        $p = PaypalLooks::page($ctx->db, ProfitViews::today());
        $look = array_map(static fn (array $r): array => self::facts($r) + ['why' => Words::PAYPAL_LOOK[(string) $r['look_reason']] ?? '',
            'closable' => PaypalFees::closable($r), 'due' => (int) $r['due'] === 1], $p['look']);
        $closed = array_map(static fn (array $r): array => self::facts($r) + ['why' => Words::PAYPAL_LOOK[(string) $r['look_reason_at']] ?? '',
            'choice' => Words::PROFIT[(string) $r['choice'] === 'business_cost' ? 'pp_business' : 'pp_not_business'], 'note' => $r['note'] === null ? '' : (string) $r['note'],
            'who' => (string) ($r['made_by_name'] ?? ''), 'made_at' => (string) $r['made_at']], $p['closed']);
        return $ctx->page('profit_paypal', ['look' => $look, 'more' => $p['more'], 'older' => $p['older'], 'closed' => $closed, 'closedMore' => $p['closed_more'],
            'page' => PaypalLooks::PAGE, 'canEdit' => $ctx->me()->can(self::PERM_EDIT), 'notice' => $notice, 'error' => $error === null ? null : self::plain($error, $action)],
            $status, ['title' => Words::MENU['profit_paypal']]);
    }

    /** @param array<string, mixed> $r @return array<string, mixed> what both lists show of a row */
    private static function facts(array $r): array
    {
        $amount = (int) $r['amount_pence'];
        $fee = (int) $r['fee_pence'];
        return ['id' => (int) $r['id'], 'txn_id' => (string) $r['txn_id'], 'when' => (string) $r['initiated_at'], 'version' => (int) $r['version'],
            'type' => PaypalCodes::name((string) $r['event_code']) ?? Words::say('PROFIT', 'pp_type_unknown', (string) $r['event_code']),
            'money' => Words::say('PROFIT', $amount < 0 ? 'pp_money_out' : 'pp_money_in', self::money($amount, (string) $r['currency'])),
            'fee' => $fee === 0 ? Words::PROFIT['pp_no_fee'] : self::money($fee, (string) ($r['fee_currency'] ?? $r['currency']))];
    }

    /** An amount without its sign (the words say in or out): pounds as the pages write them, another currency by its code. */
    private static function money(int $pence, string $currency): string
    {
        return $currency === 'GBP' ? ExpenseMoney::gbp(abs($pence)) : $currency . ' ' . number_format(abs($pence) / 100, 2);
    }

    /** A refusal in the page's words (never a code, never the service's own text). */
    private static function plain(CwException $e, string $action): string
    {
        return match ($e->errorCode) {
            'busy' => Words::PROFIT['pp_err_busy'],
            // round 1b: closed before (N2: a press that found the payment already closed); open again's own "done" (N1); close's
            'changed_meanwhile' => Words::PROFIT[match (true) {
                ($e->detail['why'] ?? '') === 'already_closed' => 'pp_err_already_closed',
                $action === 'reopen' => 'pp_err_changed_reopen',
                default => 'pp_err_changed',
            }],
            'paypal_not_closable' => Words::PROFIT['pp_err_not_closable'],
            'paypal_not_closed' => Words::PROFIT['pp_err_not_closed'],
            'paypal_bad_choice' => Words::PROFIT['pp_err_choice'],
            'paypal_bad_note' => Words::PROFIT[match ($e->detail['why'] ?? '') {
                'long' => 'pp_err_note_long',
                'not_text' => 'pp_err_note_text',
                default => 'pp_err_note_bad',
            }],
            'paypal_row_due' => Words::PROFIT['pp_err_due'],
            'not_found' => Words::PROFIT['pp_err_not_found'],
            'paypal_no_shops' => Words::PROFIT['pp_err_no_shops'],
            'bad_form' => Words::ERROR['bad_form'],
            'bad_form_key', 'idempotency_key_reused' => Words::error($e->errorCode),
            default => Words::PROFIT['pp_err_other'],
        };
    }

    private static function text(Context $ctx, string $field): string
    {
        $v = $ctx->req->field($field);
        return is_string($v) ? $v : '';
    }

    private static function seen(Context $ctx): int
    {
        $s = self::text($ctx, 'seen');
        if (preg_match('/^[1-9]\d{0,8}$/D', $s) !== 1) {
            throw new CwException('bad_form', Words::ERROR['bad_form'], 400);
        }
        return (int) $s;
    }
}
