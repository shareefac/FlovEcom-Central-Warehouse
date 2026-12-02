<?php

declare(strict_types=1);

namespace CW\Ui\Controller;

use CW\Clock;
use CW\Ops\Snapshot;
use CW\Ui\Context;
use CW\Ui\Html;
use CW\Ui\HtmlResponse;
use CW\Ui\ReservationViews;
use CW\Ui\SalesViews;
use CW\Ui\StockViews;
use CW\Ui\UiRequest;
use CW\Ui\Words;

/**
 * Stock › Sales › Dispatch (pack D, docs/decisions.md PD6, PD7, PD9-PD12): READ ONLY, for the people who look at sales (sales.view). A board
 * (docs/decisions.md W10): the list chosen in the Show menu, its rows grouped (late / on time; a day of sending; sending undone).
 *
 *   /ui/stock/sales/dispatch   for every store or one: five figures (orders and units waiting to ship; the late ones, paid more than
 *                              `sales.late_hours` hours ago; sent today; sent this week, from Monday, UK time; units whose sending was
 *                              undone this week) and one of four lists (`show`): waiting to ship, oldest order first (each with its
 *                              payment time, how long it has waited, Late / On time, and whether its sending was undone before);
 *                              sent today; sent this week (newest sending first); sending undone (newest first, one row per unit).
 *                              CW-1208 (the owner, 2 Dec 2026): a waiting order of a website whose unsent items the shop refunded is
 *                              marked (SalesViews::refundsHeld): "Refunded £X ... Cancel them in the shop's admin" for whole lines,
 *                              "Part refunded £X - please check." for what CW cannot tie to a whole unsent line; R1: "Cancelled on
 *                              the shop but still held here - tell the office." for a line the shop cancelled whose unit CW still
 *                              holds (a lost cancel); above the list, for the store chosen, each kind apart and only when not zero
 *                              ("Refunded, to cancel: N orders, M items", "Part refunded, to check: K orders", "Cancelled on the
 *                              shop, still held: N orders, M items"), linking to the waiting list of the marked orders only
 *                              (`refunded=1`); nothing when there are none.
 * The stores send orders and undo a sending; nothing here changes either (a refund mark changes and frees nothing: the shop's
 * "Restock and cancel items" does, through its hook).
 * combined-0421 (the final review, Codex 9): every read of the page - the marks, the filtered ids, the rows and their units, the figures - in
 * ONE consistent snapshot (Snapshot::read: REPEATABLE READ, read only, no lock), so a unit shipped meanwhile never shows "cancel" for an item
 * already sent; the page is rendered after it.
 */
final class DispatchController
{
    public const PATH = '/ui/stock/sales/dispatch';
    /** Tests only: run right after the refund marks are read, inside the page's reads (proves they are one snapshot). */
    public static ?\Closure $afterRefunds = null;

    public function index(Context $ctx): HtmlResponse
    {
        $data = Snapshot::read($ctx->db, fn (): array => $this->read($ctx));
        return $ctx->page('sales_dispatch', $data, 200, ['title' => Words::MENU['sales_dispatch']]);
    }

    /** @return array<string, mixed> the page's data, read in the caller's snapshot */
    private function read(Context $ctx): array
    {
        $req = $ctx->req;
        $views = new SalesViews($ctx->db);
        $set = SalesViews::settings($ctx->db);
        $stores = (new ReservationViews($ctx->db))->stores();
        $store = ReviewController::store($stores, $req->param('channel'));
        $show = in_array($req->param('show'), SalesViews::SHOWS, true) ? (string) $req->param('show') : 'waiting';
        $storeIds = array_column($stores, 'id');
        $chosen = $store === null ? $storeIds : [(int) $store['id']];
        $now = Clock::now();
        $since = SalesViews::since($now);
        $cutoff = Clock::db($now->modify('-' . $set['late_hours'] . ' hours'));

        // CW-1208: the waiting orders of the chosen websites that the shop refunded (one read for the count, the marks and the filter).
        $refunds = $views->refundsHeld($views->siteStores($chosen), $now);
        if (self::$afterRefunds !== null) {
            (self::$afterRefunds)();
        }
        $refundOnly = $show === 'waiting' && $req->param('refunded') === '1';

        $counts = $views->waitingCounts($storeIds);
        $mine = array_intersect_key($counts, array_flip($chosen));
        $late = $views->late($mine, $cutoff, $set['scan_max']);
        $today = $views->sentFigures($chosen, $since['today']);
        $week = $views->sentFigures($chosen, $since['week']);
        $undoneWeek = $views->undoneSince($chosen, $since['week']);
        $sum = static fn (array $per, string $k): int => array_sum(array_map(static fn (array $x): int => (int) $x[$k], $per));
        $figures = [
            'waiting' => $sum($mine, 'orders'), 'waiting_units' => $sum($mine, 'units'),
            'late' => $sum($late, 'late'), 'late_capped' => in_array(true, array_column($late, 'capped'), true),
            'today' => $sum($today, 'orders'), 'today_units' => $sum($today, 'units'),
            'week' => $sum($week, 'orders'), 'week_units' => $sum($week, 'units'),
            'undone' => array_sum($undoneWeek),
        ];

        $code = $store === null ? null : (string) $store['code'];
        $base = ['channel' => $code, 'show' => $show === 'waiting' ? null : $show, 'refunded' => $refundOnly ? '1' : null];
        $names = array_column($stores, 'name', 'id');
        $list = match ($show) {
            'waiting' => $this->waitingList($ctx, $views, $chosen, $names, $set, $base, $refunds, $refundOnly),
            'today', 'week' => $this->sentList($ctx, $views, $chosen, $names, $since[$show], $set, $base),
            default => $this->undoneList($ctx, $views, $chosen, $names, $set, $base),
        };
        // The Show menu (docs/decisions.md W10): the four lists, the one shown chosen; a GET form of `show`, as the links were.
        $shows = [];
        foreach (SalesViews::SHOWS as $s) {
            // Each list's count beside its name (RD-B8: a list shows no figures strip; the strip's waiting, today, week and undone).
            $shows[] = ['value' => $s, 'label' => Words::DISPATCH['show_' . $s], 'count' => (int) ($figures[$s] ?? 0), 'current' => $show === $s];
        }
        return [
            'channel' => $code,
            'storeItems' => ReviewController::storeItems($stores, self::PATH, ['show' => $base['show']], $code,
                array_map(static fn (array $c): int => $c['orders'], $counts), true),
            'figures' => $figures,
            'lateHours' => $set['late_hours'],
            'lateCapped' => $figures['late_capped'] ? Words::say('DISPATCH', 'late_capped', $set['scan_max']) : null,
            'shows' => $shows,
            'show' => $show,
            'refundHeld' => self::refundHeld($refunds),
            'refundOnly' => $refundOnly,
            'refundLink' => ['href' => Html::url(self::PATH, ['channel' => $code, 'refunded' => $refundOnly ? null : '1']),
                'word' => Words::DISPATCH[$refundOnly ? 'refund_all' : 'refund_only']],
        ] + $list;
    }

    /**
     * CW-1208 R1 (the lead, 2 Dec 2026: never "3 orders, 0 items"): the lines above the list, each kind apart and only when it is not zero:
     * "Refunded, to cancel: N orders, M items" (the orders with lines refunded in full and still held, and those items), "Part refunded,
     * to check: K orders", "Cancelled on the shop, still held: N orders, M items" (the lost cancels); [] when there are none.
     *
     * @param array<int, array{channel_id: int, full_pence: int, full_items: int, check_pence: int, lost_items: int}> $refunds
     * @return list<string>
     */
    public static function refundHeld(array $refunds): array
    {
        $orders = static fn (int $n): string => $n === 1 ? Words::DISPATCH['refund_orders_one'] : Words::say('DISPATCH', 'refund_orders_many', $n);
        $items = static fn (int $n): string => $n === 1 ? Words::DISPATCH['refund_items_one'] : Words::say('DISPATCH', 'refund_items_many', $n);
        $of = static fn (string $k): array => array_filter($refunds, static fn (array $r): bool => $r[$k] > 0);
        $out = [];
        if (($cancel = $of('full_items')) !== []) {
            $out[] = Words::say('DISPATCH', 'refund_cancel_count', $orders(count($cancel)), $items(array_sum(array_column($cancel, 'full_items'))));
        }
        if (($check = $of('check_pence')) !== []) {
            $out[] = Words::say('DISPATCH', 'refund_check_count', $orders(count($check)));
        }
        if (($lost = $of('lost_items')) !== []) {
            $out[] = Words::say('DISPATCH', 'refund_lost_count', $orders(count($lost)), $items(array_sum(array_column($lost, 'lost_items'))));
        }
        return $out;
    }

    /**
     * CW-1208: the marks of one waiting order (none when the shop refunded or cancelled nothing of what it still waits for): its whole
     * refunded lines, then what CW cannot tie to a whole unsent line, then (R1) its lines the shop cancelled while CW holds their units.
     * Money as the screens show it (£64.52).
     *
     * @param array{channel_id: int, full_pence: int, full_items: int, check_pence: int, lost_items: int}|null $r
     * @return list<array{kind: string, text: string}>
     */
    public static function refundMarks(?array $r): array
    {
        if ($r === null) {
            return [];
        }
        $out = [];
        if ($r['full_items'] > 0) {
            $money = Html::money(\CW\Profit\ProfitViews::gbp($r['full_pence']));
            $out[] = ['kind' => 'full', 'text' => $r['full_items'] === 1 ? Words::say('DISPATCH', 'refund_full_one', $money)
                : Words::say('DISPATCH', 'refund_full_many', $money, $r['full_items'])];
        }
        if ($r['check_pence'] > 0) {
            $out[] = ['kind' => 'check', 'text' => Words::say('DISPATCH', 'refund_check', Html::money(\CW\Profit\ProfitViews::gbp($r['check_pence'])))];
        }
        if ($r['lost_items'] > 0) {
            $out[] = ['kind' => 'lost', 'text' => Words::DISPATCH['refund_lost']];
        }
        return $out;
    }

    /** How long ago a payment was, in words: "under an hour", "1 hour", "26 hours", "3 days" (two days or more). */
    public static function age(string $paidAt, ?\DateTimeImmutable $now = null): string
    {
        $sec = max(0, (int) round(Clock::diff(Clock::fromDb($paidAt), $now ?? Clock::now())));
        $hours = intdiv($sec, 3600);
        return match (true) {
            $hours < 1 => Words::DISPATCH['under_hour'],
            $hours === 1 => Words::DISPATCH['hours_one'],
            $hours < 48 => Words::say('DISPATCH', 'hours_many', $hours),
            default => Words::say('DISPATCH', 'days_many', intdiv($hours, 24)),
        };
    }

    /** Whether a paid order not sent is late: paid more than $hours hours ago (`sales.late_hours`). */
    public static function isLate(string $paidAt, int $hours, ?\DateTimeImmutable $now = null): bool
    {
        return $paidAt < Clock::db(($now ?? Clock::now())->modify('-' . $hours . ' hours'));
    }

    /**
     * Waiting to ship, oldest order first, after the order `after`.
     *
     * @param list<int> $stores
     * @param array<int, string> $names
     * @param array{page: int, late_hours: int} $set
     * @param array<string, ?string> $base
     * @param array<int, array{channel_id: int, full_pence: int, full_items: int, check_pence: int, lost_items: int}> $refunds by order id, oldest first
     * @return array<string, mixed>
     */
    private function waitingList(Context $ctx, SalesViews $views, array $stores, array $names, array $set, array $base, array $refunds, bool $refundOnly): array
    {
        $after = UiRequest::id($ctx->req->param('after'));
        if ($refundOnly) {
            // CW-1208: the marked orders only, oldest first, by the same key (they were read whole: a few at most).
            $ids = array_values(array_filter(array_keys($refunds), static fn (int $id): bool => $after === null || $id > $after));
            $page = ['ids' => array_slice($ids, 0, $set['page']), 'next' => count($ids) > $set['page'] ? $ids[$set['page'] - 1] : null];
        } else {
            $page = $views->waiting($stores, $after, $set['page']);
        }
        $orders = $views->rows($page['ids']);
        $refs = [];
        foreach ($orders as $r) {
            $refs[(int) $r['channel_id']][] = (string) $r['ref'];
        }
        $undone = [];
        foreach ($refs as $store => $list) {
            $undone[$store] = $views->undoneOrders($store, $list);
        }
        $rows = [];
        foreach ($orders as $r) {
            $paid = $r['committed_at'] === null ? null : (string) $r['committed_at'];
            $isLate = $paid !== null && self::isLate($paid, $set['late_hours']);
            $notes = [];
            if (isset($undone[(int) $r['channel_id']][(string) $r['ref']])) {
                $notes[] = Words::DISPATCH['was_undone'];
            }
            if ($r['unlinked'] > 0) {
                $notes[] = $r['unlinked'] === 1 ? Words::DISPATCH['unlinked_one'] : Words::say('DISPATCH', 'unlinked_many', (int) $r['unlinked']);
            }
            $rows[] = ['href' => SalesController::PATH . '/' . (int) $r['id'], 'ref' => (string) $r['ref'], 'store' => (string) ($names[$r['channel_id']] ?? ''),
                'paid' => $paid, 'waited' => $paid === null ? '' : self::age($paid), 'group' => $isLate ? 'late' : 'on_time', 'tone' => Words::tone('DISPATCH_CHIP', $isLate ? 'late' : 'on_time'),
                'chipWord' => Words::DISPATCH_CHIP[$isLate ? 'late' : 'on_time'], 'units' => (int) $r['by_state']['allocated'], 'note' => implode(' · ', $notes),
                'refund' => self::refundMarks($refunds[(int) $r['id']] ?? null)];
        }
        // The board's groups (docs/decisions.md W10): the late ones, then the ones on time, oldest first in each.
        $groups = [];
        foreach (['late', 'on_time'] as $g) {
            $in = array_values(array_filter($rows, static fn (array $row): bool => $row['group'] === $g));
            if ($in !== []) {
                $groups[] = ['id' => 'g-' . $g, 'name' => Words::DISPATCH_CHIP[$g], 'tone' => Words::tone('DISPATCH_CHIP', $g), 'rows' => $in];
            }
        }
        return ['groups' => $groups,
            'next_link' => $page['next'] === null ? null : Html::url(self::PATH, $base + ['after' => $page['next']]),
            'next_word' => Words::DISPATCH['later'], 'start_link' => $after === null ? null : Html::url(self::PATH, $base),
            'none' => $refundOnly ? [Words::DISPATCH['none_refunded'], Words::DISPATCH['none_refunded_text']] : [Words::DISPATCH['none_waiting'], Words::DISPATCH['none_waiting_text']],
            'extra' => null];
    }

    /**
     * Sent in the period (today or this week), newest sending first, after the order `before`.
     *
     * @param list<int> $stores
     * @param array<int, string> $names
     * @param array{page: int} $set
     * @param array<string, ?string> $base
     * @return array<string, mixed>
     */
    private function sentList(Context $ctx, SalesViews $views, array $stores, array $names, string $since, array $set, array $base): array
    {
        $before = UiRequest::id($ctx->req->param('before'));
        $page = $views->sent($stores, $since, $before, $set['page']);
        $orders = [];
        foreach ($views->rows(array_column($page['rows'], 'id')) as $r) {
            $orders[(int) $r['id']] = $r;
        }
        $rows = [];
        foreach ($page['rows'] as $s) {
            $r = $orders[$s['id']] ?? null;
            if ($r === null) {
                continue;
            }
            $rows[] = ['href' => SalesController::PATH . '/' . (int) $r['id'], 'ref' => (string) $r['ref'], 'store' => (string) ($names[$r['channel_id']] ?? ''),
                'sent' => $s['sent_at'], 'units' => $s['units'], 'now' => ReservationsController::outcome($r)[0],
                'tone' => Words::tone('RESV_GROUP', (string) $r['group']), 'chipWord' => Words::RESV_CHIP[(string) $r['group']]];
        }
        // The board's groups (docs/decisions.md W10): a group a UK day of sending, newest first (the list's own order); the status cell says
        // what the order is now (still to ship, or dealt with).
        $groups = [];
        foreach ($rows as $row) {
            $day = Html::day((string) $row['sent']);
            if ($groups === [] || $groups[count($groups) - 1]['name'] !== $day) {
                $groups[] = ['id' => 'g-day-' . (count($groups) + 1), 'name' => $day, 'tone' => 'done', 'rows' => []];
            }
            $groups[count($groups) - 1]['rows'][] = $row;
        }
        $today = $base['show'] === 'today';
        return ['groups' => $groups,
            'next_link' => $page['next'] === null ? null : Html::url(self::PATH, $base + ['before' => $page['next']]),
            'next_word' => Words::DISPATCH['earlier'], 'start_link' => $before === null ? null : Html::url(self::PATH, $base),
            'none' => [Words::DISPATCH[$today ? 'none_today' : 'none_week'], Words::DISPATCH['none_sent_text']], 'extra' => null];
    }

    /**
     * Sending undone, newest first, one row per unit, older than the ledger id `before`.
     *
     * @param list<int> $stores
     * @param array<int, string> $names
     * @param array{page: int} $set
     * @param array<string, ?string> $base
     * @return array<string, mixed>
     */
    private function undoneList(Context $ctx, SalesViews $views, array $stores, array $names, array $set, array $base): array
    {
        $before = UiRequest::id($ctx->req->param('before'));
        $page = $views->undone($stores, $before, $set['page']);
        $who = (new StockViews($ctx->db))->actors(array_values(array_unique(array_column($page['rows'], 'actor'))));
        $rows = [];
        foreach ($page['rows'] as $u) {
            $rows[] = ['href' => $u['reservation_id'] === null ? null : SalesController::PATH . '/' . $u['reservation_id'], 'ref' => $u['ref'],
                'store' => (string) ($names[$u['channel_id']] ?? ''), 'unit' => $u['unit_id'], 'at' => $u['at'],
                'who' => str_starts_with($u['actor'], 'system:') ? Words::SALE_ORDER['s_cw'] : ($who[$u['actor']] ?? $u['actor']),
                'now' => $u['state'] === null ? '' : Words::of('RESV_UNIT', $u['state']), 'tone' => $u['state'] === null ? 'waiting' : Words::tone('RESV_UNIT', $u['state'])];
        }
        // One group (docs/decisions.md W10); the status cell is what the unit is now.
        return ['groups' => $rows === [] ? [] : [['id' => 'g-undone', 'name' => Words::DISPATCH['show_undone'], 'tone' => 'needs', 'rows' => $rows]],
            'next_link' => $page['next'] === null ? null : Html::url(self::PATH, $base + ['before' => $page['next']]),
            'next_word' => Words::DISPATCH['earlier'], 'start_link' => $before === null ? null : Html::url(self::PATH, $base),
            'none' => [Words::DISPATCH['none_undone'], Words::DISPATCH['none_undone_text']], 'extra' => Words::DISPATCH['undone_unlinked']];
    }
}
