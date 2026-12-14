<?php

declare(strict_types=1);

namespace CW\Ui\Controller;

use CW\Ui\Context;
use CW\Ui\DashboardTiles;
use CW\Ui\HomeCounts;
use CW\Ui\HomeTasks;
use CW\Ui\Html;
use CW\Ui\HtmlResponse;
use CW\Ui\Words;

/**
 * /ui/: Home, the same page for everyone (the approved HM_Home and HM_Phone of 29 Oct 2026; docs/decisions.md HV1). Every signed-in person
 * lands here after the sign-in. Top to bottom:
 *
 *  1. today's date, "Good morning, <first name>" and one Find box (catalogue.view);
 *  2. "Waiting for you": the owner's checklist in tabs (31 Oct 2026; docs/decisions.md RD-H1-RD-H8): All and one tab per sidebar
 *     section that has jobs (`?jobs=<section>`, HomeTasks::checklist), one row per kind of work waiting for THIS person (Ui\HomeTasks
 *     from Ui\HomeCounts, in its order: an urgent job first, then what holds others up), each ONE link with a box, its name, ONE short
 *     line, its count and its action words, 8 rows and the rest in a fold; then the notes (no job: something the person waits for or
 *     should look at), as before;
 *  3. up to DashboardTiles::MAX small figures the person may see;
 *  4. "Coming later": the screens not built yet that the person's jobs will use (no dates), when there are any.
 *
 * The matching progress is the "By store" overview of Matching › Mapping (HV5); the menu is the sidebar's.
 */
final class DashboardController
{
    public const NOTICES = [
        'password_changed' => Words::SIGN_IN['changed'],
        'signed_in_new_code' => Words::NEW_CODE['done'],
    ];

    public function index(Context $ctx): HtmlResponse
    {
        // CW-1198 (0088; docs/decisions.md OV9; the Codex review of the plan, H1): a person whose jobs give no Home (no catalogue.view: the business
        // owner's job, or a mixed set that opens nothing) goes to the first page of their menu, decided FIRST, before any read of the warehouse page
        // (HomeCounts, HomeTasks, DashboardTiles). A person with no job at all keeps the Home that says so (as before).
        if ($ctx->me()->roles !== [] && !$ctx->me()->can('catalogue.view')) {
            return self::noHome($ctx);
        }
        $notice = self::NOTICES[$ctx->req->param('notice') ?? ''] ?? null;
        $me = $ctx->me();
        $counts = new HomeCounts($ctx);
        $home = HomeTasks::build($me->id, $me->roles, $counts->facts(HomeTasks::needs($me->roles)));
        return $ctx->page('home', [
            'greeting' => self::greeting($me->displayName),
            'checklist' => HomeTasks::checklist(array_map(self::row(...), $home['jobs']), $ctx->req->param('jobs')),
            'notes' => array_map(self::row(...), $home['notes']),
            'figures' => DashboardTiles::build($ctx, $counts),
            'later' => Words::comingLater($me->roles),
            // The approved Main artboard of 30 Oct 2026 (docs/decisions.md RD-C15): Receive a delivery and + New purchase order beside the greeting
            // (the main one magenta), each for whoever may do it; Open Approvals beside "Waiting for you"; the Stores card and the Today card.
            'receive' => $me->can('doc.GRN.post') ? '/ui/receiving/new' : null,
            'newOrder' => $me->can('doc.PO.post') ? '/ui/purchasing/orders/new' : null,
            'inbox' => InboxController::kinds($me->roles) !== [] ? InboxController::PATH : null,
            'stores' => $me->can('system.view') ? self::stores($ctx) : [],
            'today' => self::today($ctx),
        ], 200, ['title' => Words::HOME['title'], 'active' => 'home', 'notice' => $notice]);
    }

    /**
     * Home for a person with no Home (OV9): 303 to the first page of their menu (the business owner: the Dashboard), the notice of a password
     * change or a finished set-up carried along; a person with no page at all gets the plain "nothing here for you" page.
     */
    private static function noHome(Context $ctx): HtmlResponse
    {
        $menu = \CW\Ui\Sections::menu($ctx->me()->roles);
        $first = $menu[0]['items'][0] ?? null;
        if ($first === null) {
            return $ctx->error(403, 'no_pages', Words::UI['no_pages']);
        }
        $n = (string) ($ctx->req->param('notice') ?? '');
        return HtmlResponse::redirect(Html::url((string) $first['path'], $first['query'] + (isset(self::NOTICES[$n]) ? ['notice' => $n] : [])));
    }

    /**
     * The Stores card (docs/decisions.md RD-C15): each store, its mode in CW (live and watching only in green, off in grey) and when its
     * connector was last heard from, from what the Stores page reads (Ui\Queries::stores, storeLink: one heartbeat a store). CW-1266: an
     * orders_only shop in shadow says "Live (orders only)" (Words::storeMode; green as before).
     *
     * @return list<array{name: string, mode: string, tone: string, line: string}>
     */
    private static function stores(Context $ctx): array
    {
        $q = $ctx->queries();
        $out = [];
        foreach ($q->everyStore() as $s) {
            $link = $q->storeLink((int) $s['id']);
            $age = $link['age'];
            $out[] = ['name' => (string) $s['name'], 'mode' => Words::of('MODE', Words::storeMode(\CW\ChannelKind::fromRow($s), $link['mode'])),
                'tone' => $link['mode'] === 'off' ? 'off' : 'done',
                'line' => match (true) {
                    $age === null => Words::SITES['no_contact_ever'],
                    $age < 3600 => Words::say('RD_HOME', 'heard_min', intdiv($age, 60)),
                    $age < 172800 => Words::say('RD_HOME', 'heard_hours', intdiv($age, 3600)),
                    default => Words::say('RD_HOME', 'heard_days', intdiv($age, 86400)),
                }];
        }
        return $out;
    }

    /**
     * The Today card (docs/decisions.md RD-C15): only figures CW already has, each for whoever may see its page: the store orders taken today and
     * their units (the sales report's day, Reports\ReportViews::sales), the deliveries being checked (Goods received's drafts, as Home's figure
     * counts them) and the oversold records still open (Approvals' badge).
     *
     * @return list<array{label: string, value: string, href: string}>
     */
    private static function today(Context $ctx): array
    {
        $me = $ctx->me();
        $out = [];
        if ($me->can('reports.view')) {
            $day = \CW\Reports\ReportRefresh::ukDay(\CW\Clock::db(\CW\Clock::now()));
            $sales = (new \CW\Reports\ReportViews($ctx->db))->sales($day, $day, null);
            $orders = 0;
            $units = 0;
            foreach ($sales['stores'] as $x) {
                $orders += (int) $x['orders'];
                $units += (int) $x['units_sold'];
            }
            $href = Html::url('/ui/reports/sales-by-store', ['period' => 'choose', 'from' => $day, 'to' => $day]);
            $out[] = ['label' => Words::RD_HOME['orders_today'], 'value' => Html::int($orders), 'href' => $href];
            $out[] = ['label' => Words::RD_HOME['units_today'], 'value' => Html::int($units), 'href' => $href];
        }
        if ($me->can('purchasing.view')) {
            // The board's "Deliveries expected" (docs/decisions.md DG5): the purchase orders still to arrive that are due today (UK).
            $due = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/London')))->format('Y-m-d');
            $open = "'" . implode("', '", \CW\PurchaseOrders\PurchaseOrders::OPEN_STATES) . "'";
            $out[] = ['label' => Words::RD_HOME['deliveries_expected'], 'value' => Html::int((int) $ctx->db->value(
                "SELECT COUNT(*) FROM purchase_order po JOIN document d ON d.id = po.document_id WHERE po.expected_date = ? AND d.status = 'posted' "
                . "AND d.reverses_id IS NULL AND po.state IN ({$open})", [$due])), 'href' => '/ui/purchasing/orders'];
        } elseif ($me->can('receiving.view')) {
            $out[] = ['label' => Words::RD_HOME['deliveries_open'], 'value' => Html::int((int) $ctx->db->value("SELECT COUNT(*) FROM document WHERE doc_type = 'GRN' AND status = 'draft'")),
                'href' => '/ui/receiving'];
        }
        $b = $ctx->badges();
        if (array_key_exists('queue_oversold', $b)) {
            $out[] = ['label' => Words::RD_HOME['oversold'], 'value' => Html::int((int) $b['queue_oversold']), 'href' => '/ui/queues/oversold'];
        }
        return $out;
    }

    /** "Good morning, Bea": by the time of day in London (before noon, before 6 pm, after), with the first word of the person's name. */
    public static function greeting(string $displayName, ?\DateTimeImmutable $now = null): string
    {
        $hour = (int) ($now ?? new \DateTimeImmutable('now'))->setTimezone(new \DateTimeZone('Europe/London'))->format('G');
        $first = preg_split('/\s+/u', trim($displayName), -1, PREG_SPLIT_NO_EMPTY)[0] ?? '';
        $key = $hour < 12 ? 'greet_morning' : ($hour < 18 ? 'greet_afternoon' : 'greet_evening');
        return sprintf(Words::HOME[$key], $first);
    }

    /**
     * One row of "Waiting for you" from a task card: the number (a spot check's "answered/of"; "!" where the card has no number: a note
     * draws it, a job's row draws no pill) and what a screen reader hears for it (the number with its unit, or the card's state).
     *
     * @param array<string, mixed> $c a card of HomeTasks::build()
     * @return array<string, mixed>
     */
    public static function row(array $c): array
    {
        if (isset($c['progress'])) {
            $big = Html::int($c['progress'][0]) . '/' . Html::int($c['progress'][1]);
        } elseif (isset($c['count'])) {
            $big = Html::int($c['count']);
        } else {
            $big = '!';
        }
        $said = isset($c['count']) ? trim(Html::int($c['count']) . ' ' . (string) ($c['unit'] ?? '')) : (string) ($c['chip'] ?? '');
        return $c + ['big' => $big, 'said' => $said];
    }
}
