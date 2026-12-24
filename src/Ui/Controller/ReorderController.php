<?php

declare(strict_types=1);

namespace CW\Ui\Controller;

use CW\Audit;
use CW\Catalogue\ItemRules;
use CW\Clock;
use CW\CwException;
use CW\Db;
use CW\Documents\Documents;
use CW\OpResult;
use CW\Output\CsvWriter;
use CW\PurchaseOrders\PoMath;
use CW\PurchaseOrders\PurchaseOrders;
use CW\Reorder\DemandBuilder;
use CW\Reorder\DemandMath;
use CW\Reorder\DraftPos;
use CW\Reorder\Explain;
use CW\Reorder\OnTheWay;
use CW\Reorder\ReorderJobs;
use CW\Reorder\ReorderLater;
use CW\Reorder\ReorderLines;
use CW\Reorder\ReorderList;
use CW\Reorder\ReorderRefresh;
use CW\Reorder\ReorderSettings;
use CW\Ui\Context;
use CW\Ui\FormOnce;
use CW\Ui\Html;
use CW\Ui\HtmlResponse;
use CW\Ui\PriceFrom;
use CW\Ui\ReorderWhy;
use CW\Ui\UiRequest;
use CW\Ui\Words;

/**
 * The reorder list and its settings (IM9 basic, Phase I-2; spec §7.4, §7.5, §8.1; docs/decisions.md I68): the list (filters
 * brand, preferred supplier, words, urgent only, need / all, CW or site stock; 200 lines a page; a "Why" per line; CSV), the
 * "create draft PO" form, Recalculate, an item's demand day by day with its settings, the brands' factor and safety days, the
 * anomaly windows.
 *
 * reorder.view looks (buyers, purchasing managers, reviewers, auditors, managers); reorder.manage changes settings and
 * recalculates (buyers, purchasing managers); doc.PO.post makes drafts. The draft form carries `form_key` (FormOnce: the same
 * form twice gives the same drafts) and `row_count` FIRST: fewer `packs_<sku>` fields than it says is 400 form_truncated (PHP
 * drops fields past max_input_vars = 1000); a page holds at most 200 lines. Settings forms carry the version they were drawn
 * with (409: the page is redrawn with the current values).
 *
 * Pack G (docs/decisions.md PG3, PG9): the list with CW's stock, its pages and its download read the stored list (ReorderLines, written by
 * ReorderRefresh: "Figures worked out on ..."); the website-stock view still works its lines out on the page. The filter "below the safety
 * stock only" (whatever there is to buy). After "create draft orders", an item's or a brand's settings and Recalculate, the lines they
 * touch are worked out again at once (a brand's only up to reorder.refresh_inline_max_items items; the schedule does the rest).
 *
 * "Buy for N days" (docs/decisions.md BF1-BF8): the choice `buy_for` (the presets of reorder.buy_for_presets) or a number typed in
 * `buy_days` (it wins: the field is drawn empty, so a number there was just typed), within reorder.buy_for_min_days..max_days. The list,
 * its counts and costs, its order, the download, the "Why" and "Create draft orders" (the form carries `buy_for`) then follow N; the usual
 * list is the one without it.
 *
 * CW-1303 (docs/decisions.md RF1-RF9): the fastest sellers first; the figures strip and the groups count the WHOLE list; a row says who it was last bought
 * from, what is on its way and since when it is out; "Supplier has none" (later()) leaves a product off what to buy for some days. A row starts ticked only
 * when it can be ordered and nothing of it is coming. Every press comes back to the same filters and page; a refused one to the same ticks and amounts.
 */
final class ReorderController
{
    /** The notices named in a redirect (their words: Words::REORDER_NOTICE). */
    public const NOTICES = Words::REORDER_NOTICE;
    /** The flags of a line (ReorderList::lines() `flags`) and their words. */
    public const FLAG_TEXT = Words::REORDER_FLAG;
    /** The flags shown as "blocked" and as "needs you"; the rest are information. */
    private const FLAG_BLOCKED = ['urgent', 'supplier_inactive', 'merged', 'card_blocked'];
    private const FLAG_NEEDS = ['no_supplier', 'supplier_draft', 'supplier_pending_approval', 'no_price', 'site_stock_unreliable', 'card_warning', 'discontinued'];
    public const SKIPPED_IN_URL = 50;
    /** How many products that left the page are named (gone(); the same number in app.js). */
    private const GONE_NAMED = 10;
    /** The most linked items "Recalculate" rebuilds inside a UI request (I84); more: bin/reorder_demand.php. */
    public const UI_REBUILD_MAX_ITEMS = 3000;

    // ------------------------------------------------------------------------------------------
    // The list
    // ------------------------------------------------------------------------------------------

    public function index(Context $ctx): HtmlResponse
    {
        [$f, $note] = $this->buyFor($ctx, $this->query($ctx->req), $ctx->req->param('buy_days'));
        return $this->listPage($ctx, $f, 200, $note);
    }

    public function csv(Context $ctx): HtmlResponse
    {
        $list = $this->list($ctx);
        $csv = new CsvWriter([['item', 'text'], ['name', 'text'], ['brand', 'text'], ['supplier', 'text'], ['supplier_code', 'text'], ['demand_per_day', 'number'],
            ['rate', 'number'], ['rate_raw_30', 'number'], ['factor', 'number'], ['lead_days', 'number'], ['review_days', 'number'], ['safety_days', 'number'],
            ['cover_days', 'number'], ['target', 'number'], ['reorder_point', 'number'], ['stock_source', 'text'], ['available', 'number'], ['on_order', 'number'],
            ['in_drafts', 'number'], ['need', 'number'], ['packs', 'number'], ['units_per_pack', 'number'], ['purchase_unit', 'text'], ['units', 'number'],
            ['pack_price', 'number'], ['value', 'number'], ['cover_now_days', 'text'], ['urgent', 'text'], ['flags', 'text'], ['why', 'text'],
            // CW-1303 (RF3, RF4), at the end: the columns before are where they were
            ['last_bought_on', 'text'], ['last_bought_from', 'text'], ['last_bought_price', 'number'], ['last_bought_units_per_pack', 'number'], ['out_since', 'text']]);
        [$f] = $this->buyFor($ctx, $this->query($ctx->req), $ctx->req->param('buy_days'));
        $stored = new ReorderLines($ctx->db);
        $f = self::withHidden($f, ReorderLater::hidden((new ReorderLater($ctx->db))->now())); // the list shown: hidden products left out (RF5)
        $chunks = $f['stock'] === 'cw' ? array_chunk($stored->ids($f), 1000) : array_chunk(self::keep($list->lines($f), $f), 1000);
        foreach ($chunks as $chunk) {
            foreach ($list->explain($f['stock'] === 'cw' ? $stored->lines($chunk, $f['buy_for']) : $list->lastBought($chunk)) as $l) {
                $csv->add([$l['code'], $l['name'], $l['brand'], $l['supplier'], $l['supplier_code'], DemandMath::e4(DemandMath::halfUpDiv($l['d_e6'], 100)),
                    DemandMath::e4($l['rate_e4']), DemandMath::e4($l['rate_raw_30_e4']), intdiv($l['factor_e2'], 100) . '.' . str_pad((string) ($l['factor_e2'] % 100), 2, '0', STR_PAD_LEFT),
                    $l['lead'], $l['review'], $l['safety'], $l['cover_days'], $l['target'], $l['rop'], $l['stock_source'], $l['available'], $l['on_order'], $l['in_drafts'],
                    $l['need'], $l['packs'], $l['upp'], $l['purchase_unit'], $l['units'], $l['pack_price'], ReorderList::amount($l['value_e4']),
                    $l['cover_now_e1'] === null ? '' : ReorderList::cover($l['cover_now_e1']), $l['urgent'] ? 'yes' : 'no', implode(' ', $l['flags']), $l['explain'],
                    $l['last_bought']['on'] ?? '', $l['last_bought']['supplier'] ?? '', ($l['last_bought']['own'] ?? false) ? $l['last_bought']['price'] : null,
                    $l['last_bought']['upp'] ?? null, $l['out']['since'] ?? '']);
            }
        }
        return FilesController::download($csv->output(), 'text/csv; charset=utf-8', 'reorder.csv');
    }

    /** POST /ui/purchasing/reorder/draft: the ticked lines -> one draft PO per preferred supplier (FormOnce). */
    public function draft(Context $ctx): HtmlResponse
    {
        $req = $ctx->req;
        $f = ReorderList::filters($this->formFilters($req));
        $typed = self::typed($req);
        // BF6: the days the list was bought for travel with the form; outside the range now: refused, nothing ordered.
        $range = ReorderSettings::buyFor($ctx->settings());
        if ($f['buy_for'] === null && trim((string) $req->field('buy_for')) !== '' || $f['buy_for'] !== null && ($f['buy_for'] < $range['min'] || $f['buy_for'] > $range['max'])) {
            return $this->listPage($ctx, ['buy_for' => null] + $f, 422, Words::REORDER_ENGINE_ERROR['bad_buy_for'], $typed);
        }
        $count = $req->field('row_count');
        if ($count === null || preg_match('/^(0|[1-9][0-9]{0,3})$/D', $count) !== 1) {
            return $ctx->error(400, 'form_truncated', Words::BUY_ERROR['reorder_truncated']);
        }
        $count = (int) $count;
        $rows = $req->fieldsMatching('/^packs_[1-9][0-9]{0,9}$/');
        if ($count > ReorderList::PAGE || count($rows) < $count) {
            return $ctx->error(400, 'form_truncated', Words::BUY_ERROR['reorder_truncated']);
        }
        $picks = [];
        $suggested = self::suggested($req);
        try {
            foreach ($rows as $name => $packs) {
                $sku = (int) substr($name, 6);
                if ($req->field("pick_{$sku}") !== '1') {
                    continue;
                }
                $p = trim($packs);
                if (preg_match('/^\d{1,7}$/D', $p) !== 1) {
                    throw new CwException('bad_pick', Words::BUY_ERROR['bad_pick'], 422);
                }
                $pick = ['sku_id' => $sku, 'packs' => (int) $p];
                // Pack PO (PO11, review finding 4): what the line showed (its main supplier item and pack), when the form sent it.
                if ($req->field("si_{$sku}") !== null) {
                    $pick += ['supplier_item_id' => UiRequest::id($req->field("si_{$sku}")), 'units_per_pack' => UiRequest::id($req->field("upp_{$sku}"))];
                    // What the page suggested, in units: kept with the order's line, whatever the list would suggest by now (RF7). Not said: worked out now.
                    $units = isset($suggested[$sku], $pick['units_per_pack']) ? (int) $suggested[$sku] * $pick['units_per_pack'] : null;
                    $pick += is_int($units) && $units <= DraftPos::MAX_SUGGESTED ? ['suggested_units' => $units] : [];
                }
                $picks[] = $pick;
            }
            usort($picks, static fn (array $a, array $b): int => $a['sku_id'] <=> $b['sku_id']);
            // BF6: N is part of what the form did (the usual list's payload as before).
            $did = ['picks' => $picks, 'stock' => $f['stock']] + ($f['buy_for'] === null ? [] : ['buy_for' => $f['buy_for']]);
            $r = FormOnce::run($ctx, 'ui.reorder.draft', $did, function (Db $db) use ($ctx, $picks, $f): OpResult {
                $res = $this->draftPos($ctx)->create($ctx->caller(), $picks, $f['stock'], $ctx->req->field(FormOnce::FIELD), $f['buy_for'],
                    self::ids($ctx->req->field('hidden_seen'), ReorderList::PAGE)); // RF5: what the page showed as hidden may be ordered all the same
                if ($res['drafts'] === []) {
                    throw new CwException('nothing_ordered', Words::say('BUY_ERROR', 'nothing_ordered', implode('; ', array_map(static fn (array $s): string => "{$s['code']}: {$s['reason']}",
                        array_slice($res['skipped'], 0, 10))) . (count($res['skipped']) > 10 ? '; …' : '')), 422);
                }
                $redirect = count($res['drafts']) === 1 && $res['skipped'] === []
                    // SP4: the order says once how many of its products still need a price (PurchaseOrdersController::unpriced).
                    ? Html::url('/ui/purchasing/orders/' . $res['drafts'][0]['document_id'], ['notice' => 'created',
                        'unpriced' => $res['drafts'][0]['no_price'] > 0 ? (string) $res['drafts'][0]['no_price'] : null])
                    : Html::url('/ui/purchasing/reorder', ['notice' => 'drafts', 'drafts' => implode(',', array_column($res['drafts'], 'document_id')),
                        'skipped' => implode(',', array_slice(array_column($res['skipped'], 'sku_id'), 0, self::SKIPPED_IN_URL)),
                        'skipped_n' => count($res['skipped']) > self::SKIPPED_IN_URL ? (string) count($res['skipped']) : null,
                        // Pack PO (PO11): the lines skipped because what the list showed changed (their reason is not the list's now).
                        'changed' => self::changedIds($res['skipped'])] + self::listQuery($f, self::formPage($ctx->req)));
                return OpResult::of(303, ['result' => 'drafts', 'drafts' => array_column($res['drafts'], 'document_id'), 'skipped' => array_column($res['skipped'], 'sku_id'),
                    'redirect' => $redirect]);
            });
        } catch (CwException $e) {
            if ($e->errorCode === 'supply_changed') { // while the drafts were being made: its line as it is now
                $this->refresher($ctx)->items([(int) $e->detail['sku_id']]);
            }
            return $this->listPage($ctx, $f, $e->httpStatus, self::plain($e), $typed);
        }
        return FormOnce::redirect($r);
    }

    /**
     * POST /ui/purchasing/reorder/later (reorder.manage; docs/decisions.md RF5): a row's "Supplier has none" button (`later`: the product, its main supplier
     * and when its figures were read, as the row showed them, and the days) or "Show it again now" (`again`: the product and the supplier it says has none).
     * The list's own form sends it, so a refusal keeps every tick and amount; the same press twice is one (ReorderLater). A page that is behind: its line is
     * worked out again and shown.
     */
    public function later(Context $ctx): HtmlResponse
    {
        $req = $ctx->req;
        $f = ReorderList::filters($this->formFilters($req));
        $later = new ReorderLater($ctx->db);
        try {
            $again = preg_match('/^([1-9][0-9]{0,9}):([1-9][0-9]{0,9})$/D', (string) $req->field('again'), $m) === 1;
            if ($again) {
                $sku = (int) $m[1];
                $later->again($ctx->caller(), $sku, (int) $m[2]);
            } else {
                if (preg_match('/^([1-9][0-9]{0,9}):([1-9][0-9]{0,9}):([0-9]{1,2}):([0-9: .-]{26})$/D', (string) $req->field('later'), $m) !== 1) {
                    throw new CwException('bad_later', Words::REORDER_ENGINE_ERROR['bad_later'], 422);
                }
                $sku = (int) $m[1];
                $later->hide($ctx->caller(), $sku, (int) $m[2], (int) $m[3], $m[4]);
            }
        } catch (CwException $e) {
            if (in_array($e->errorCode, ['later_changed', 'later_delivered', 'again_changed'], true)) {
                $this->refresher($ctx)->items([$sku]);
            }
            return $this->listPage($ctx, $f, $e->httpStatus, self::plain($e), self::typed($req));
        }
        return HtmlResponse::redirect(Html::url('/ui/purchasing/reorder', ['notice' => $again ? 'again' : 'later', 'item' => (string) $sku]
            + self::listQuery($f, self::formPage($req))));
    }

    /**
     * The skipped lines whose supply changed since the list was shown (DraftPos `why` changed; pack PO, PO11), for the redirect: their ids,
     * or null when none.
     *
     * @param list<array<string, mixed>> $skipped
     */
    private static function changedIds(array $skipped): ?string
    {
        $ids = array_slice(array_column(array_filter($skipped, static fn (array $s): bool => ($s['why'] ?? null) === 'changed'), 'sku_id'), 0, self::SKIPPED_IN_URL);
        return $ids === [] ? null : implode(',', $ids);
    }

    /**
     * A refusal of the reorder services in the page's words, by its error code (plan rule 18: the service's message stays the
     * API's). A code without words: the service's message, then "Nothing was saved."
     */
    public static function plain(CwException $e): string
    {
        $code = $e->errorCode;
        return match (true) {
            in_array($code, ['bad_pick', 'nothing_ordered', 'rebuild_on_server', 'refresh_later'], true) => $e->getMessage(), // made in words here
            $code === 'supply_changed' => Words::say('BUY_ERROR', 'nothing_ordered', $e->getMessage()), // the words of a press whose lines were all left out
            isset(Words::REORDER_ENGINE_ERROR[$code]) => Words::REORDER_ENGINE_ERROR[$code], // pack G (and BF6's bad_buy_for)
            $code === 'version_conflict' => Words::BUY_ERROR['version_conflict_settings'],
            isset(Words::ERROR[$code]) && !str_contains(Words::ERROR[$code], '%') => Words::ERROR[$code],
            isset(Words::BUY_ERROR[$code]) && $code !== 'other' => Words::BUY_ERROR[$code],
            default => Words::say('BUY_ERROR', 'other', PurchaseOrdersController::sentence($e->getMessage())),
        };
    }

    /**
     * POST /ui/purchasing/reorder/recalculate (reorder.manage): rebuild the demand now, when it is small enough to finish
     * inside the UI pool's limits (max_execution_time 50 s, request_terminate_timeout 60 s): at most UI_REBUILD_MAX_ITEMS
     * linked items (review finding, I84: 15,000 items took 49 s in a test, and a killed worker rebuilds nothing). A larger
     * catalogue is rebuilt by bin/reorder_demand.php (409 rebuild_on_server, saying so).
     */
    public function recalculate(Context $ctx): HtmlResponse
    {
        try {
            (new ReorderSettings($ctx->db))->manager($ctx->caller());
            $items = (int) $ctx->db->value("SELECT COUNT(DISTINCT sku_id) FROM channel_listing WHERE status = 'mapped'");
            if ($items > self::UI_REBUILD_MAX_ITEMS) {
                throw new CwException('rebuild_on_server', Words::say('BUY_ERROR', 'rebuild_on_server', $items), 409);
            }
            $b = ReorderJobs::record($ctx->db, 'demand', static fn (): \DateTimeImmutable => \CW\Clock::now(),
                static fn (): array => (new DemandBuilder($ctx->db, $ctx->settings()))->rebuild());
        } catch (CwException $e) {
            return $this->listPage($ctx, ReorderList::filters($this->formFilters($ctx->req)), $e->httpStatus, self::plain($e));
        }
        Audit::write($ctx->db, $ctx->caller(), 'reorder.recalculate', null, null, null, ['items' => $b['items'], 'listings' => $b['listings'], 'ms' => $b['ms'],
            'channels' => $b['channels']]);
        $notice = 'recalculated';
        try {
            $this->refreshAll($ctx); // pack G: the stored list follows the new demand at once (a long list: at the next scheduled run)
        } catch (CwException $e) {
            if ($e->errorCode !== 'refresh_later') {
                throw $e;
            }
            $notice = 'recalculated_later';
        }
        return HtmlResponse::redirect($this->backToList($ctx->req, $notice));
    }

    // ------------------------------------------------------------------------------------------
    // One item
    // ------------------------------------------------------------------------------------------

    public function item(Context $ctx): HtmlResponse
    {
        return $this->itemPage($ctx, $ctx->id(), 200, null, null, self::NOTICES[$this->notice($ctx) ?? ''] ?? null);
    }

    public function saveItem(Context $ctx): HtmlResponse
    {
        $id = $ctx->id();
        $req = $ctx->req;
        $version = $req->field('version');
        $fields = [];
        foreach (ReorderSettings::ITEM_FIELDS as $k) {
            $fields[$k] = $req->field($k);
        }
        try {
            if ($version === null || preg_match('/^(0|[1-9][0-9]{0,9})$/D', $version) !== 1) {
                throw new CwException('bad_version', Words::ERROR['bad_version'], 400);
            }
            (new ReorderSettings($ctx->db))->saveItem($ctx->caller(), $id, (int) $version, $fields);
            $this->refresher($ctx)->items([$id]); // pack G: the stored line shows the new settings at once
        } catch (CwException $e) {
            if ($e->errorCode === 'version_conflict') {
                return $this->itemPage($ctx, $id, 409, self::plain($e), null, null);
            }
            return $this->itemPage($ctx, $id, $e->httpStatus, $e->errorCode === 'bad_version' ? $e->getMessage() : self::plain($e), $fields, null);
        }
        return HtmlResponse::redirect(Html::url('/ui/purchasing/reorder/items/' . $id, ['notice' => 'item_saved']));
    }

    // ------------------------------------------------------------------------------------------
    // Brands
    // ------------------------------------------------------------------------------------------

    public function brands(Context $ctx): HtmlResponse
    {
        $brand = trim($ctx->req->param('brand') ?? '');
        return $this->brandsPage($ctx, $brand === '' ? null : mb_substr($brand, 0, 128), 200, null, null, self::NOTICES[$this->notice($ctx) ?? ''] ?? null);
    }

    public function saveBrand(Context $ctx): HtmlResponse
    {
        $req = $ctx->req;
        $brand = trim($req->field('brand') ?? '');
        $fields = ['demand_factor' => $req->field('demand_factor'), 'safety_days' => $req->field('safety_days'), 'note' => $req->field('note')];
        try {
            $version = $req->field('version');
            if ($version === null || preg_match('/^(0|[1-9][0-9]{0,9})$/D', $version) !== 1) {
                throw new CwException('bad_version', Words::ERROR['bad_version'], 400);
            }
            $row = (new ReorderSettings($ctx->db))->saveBrand($ctx->caller(), $brand, (int) $version, $fields);
            $this->refreshSome($ctx, array_map('intval', $ctx->db->column('SELECT rl.sku_id FROM reorder_line rl WHERE rl.brand = ? AND rl.listed = 1',
                [(string) $row['brand']])));
        } catch (CwException $e) {
            if ($e->errorCode === 'version_conflict') {
                return $this->brandsPage($ctx, $brand, 409, self::plain($e), null, null);
            }
            return $this->brandsPage($ctx, $brand === '' ? null : mb_substr($brand, 0, 128), $e->httpStatus, $e->errorCode === 'bad_version' ? $e->getMessage() : self::plain($e),
                $fields, null);
        }
        return HtmlResponse::redirect(Html::url('/ui/purchasing/reorder/brands', ['brand' => (string) $row['brand'], 'notice' => 'brand_saved']));
    }

    // ------------------------------------------------------------------------------------------
    // Anomalies
    // ------------------------------------------------------------------------------------------

    public function anomalies(Context $ctx): HtmlResponse
    {
        return $this->anomaliesPage($ctx, 200, null, null, self::NOTICES[$this->notice($ctx) ?? ''] ?? null);
    }

    public function addAnomaly(Context $ctx): HtmlResponse
    {
        $req = $ctx->req;
        $fields = [];
        foreach (['date_from', 'date_to', 'channel_id', 'brand', 'label'] as $k) {
            $fields[$k] = $req->field($k);
        }
        try {
            $r = FormOnce::run($ctx, 'ui.reorder.anomaly_add', $fields, static function (Db $db) use ($ctx, $fields): OpResult {
                $a = (new ReorderSettings($db))->addAnomaly($ctx->caller(), $fields);
                return OpResult::of(303, ['result' => 'anomaly_added', 'anomaly_id' => (int) $a['id'],
                    'redirect' => Html::url('/ui/purchasing/reorder/anomalies', ['notice' => 'anomaly_added'])]);
            });
        } catch (CwException $e) {
            return $this->anomaliesPage($ctx, $e->httpStatus, self::plain($e), $fields, null);
        }
        return FormOnce::redirect($r);
    }

    public function endAnomaly(Context $ctx): HtmlResponse
    {
        try {
            (new ReorderSettings($ctx->db))->endAnomaly($ctx->caller(), $ctx->id());
        } catch (CwException $e) {
            return $this->anomaliesPage($ctx, $e->httpStatus, self::plain($e), null, null);
        }
        return HtmlResponse::redirect(Html::url('/ui/purchasing/reorder/anomalies', ['notice' => 'anomaly_ended']));
    }

    // ------------------------------------------------------------------------------------------
    // Pages
    // ------------------------------------------------------------------------------------------

    /**
     * @param array{brand: ?string, supplier: ?int, q: string, urgent: bool, show: string, stock: string, buy_for?: ?int, later?: bool} $f
     * @param array<int, array{pick: bool, packs: string, own: bool, hand: bool, hidden: bool, si: string, upp: string}>|null $typed what the list's form held (typed()), when a press on it was refused
     */
    private function listPage(Context $ctx, array $f, int $status, ?string $error, ?array $typed = null): HtmlResponse
    {
        $list = $this->list($ctx);
        $read = Clock::db(Clock::now()); // before anything is read (RF5: when the website-stock rows were read)
        $page = max(1, (int) (UiRequest::id($ctx->req->param('page') ?? $ctx->req->field('page')) ?? 1));
        $range = ReorderSettings::buyFor($ctx->settings());
        $days = $f['buy_for'] ?? null;
        if ($days !== null && ($days < $range['min'] || $days > $range['max'])) {
            $days = null; // BF5: never a list for days outside the range (callers say so in words)
        }
        $f['buy_for'] = $days;
        $waiting = 0;
        $later = (new ReorderLater($ctx->db))->now();
        $g = self::withHidden($f, ReorderLater::hidden($later));
        $away = ['n' => 0, 'fast' => 0]; // what this list leaves out: hidden until later
        if ($f['stock'] === 'cw') {
            // Pack G (PG3): one page of the stored list; the list is worked out by ReorderRefresh, never here.
            $stored = new ReorderLines($ctx->db);
            $res = $stored->page($g, $page, ReorderList::PAGE);
            $pages = max(1, intdiv($res['total'] + ReorderList::PAGE - 1, ReorderList::PAGE));
            if ($page > $pages) {
                $page = $pages;
                $res = $stored->page($g, $page, ReorderList::PAGE);
            }
            $total = $res['total'];
            $sums = $res['sums'];
            $lines = $list->explain($res['lines']);
            $brands = $stored->brands();
            $waiting = $res['waiting']; // BF4: lines of these filters not worked out for N yet
            if (($g['hide'] ?? []) !== []) {
                $h = $stored->page(['only' => $g['hide']] + $f, 1, 1);
                $away = ['n' => $h['total'], 'fast' => $h['sums']['fast']];
            }
        } else {
            $all = $list->lines($f);
            if (($g['hide'] ?? []) !== []) {
                $h = self::keep($all, ['only' => $g['hide']]);
                $away = ['n' => count($h), 'fast' => ReorderLines::sumsOf($h)['fast']];
            }
            $all = self::keep($all, $g);
            $total = count($all);
            $sums = ReorderLines::sumsOf($all);
            $pages = max(1, intdiv($total + ReorderList::PAGE - 1, ReorderList::PAGE));
            $page = min($pages, $page);
            $lines = $list->explain($list->lastBought(array_slice($all, ($page - 1) * ReorderList::PAGE, ReorderList::PAGE)));
            $brands = $list->brands();
        }
        $drafts = self::draftsOf($ctx, array_values(array_filter(array_map(static fn (array $l): ?int => (int) $l['in_drafts'] > 0 ? (int) $l['sku_id'] : null, $lines))));
        $invoices = $ctx->me()->can('invoices.view');
        $skipNoPrice = ReorderSettings::engine($ctx->settings())['skip_no_price'];
        $way = (new OnTheWay($ctx->db))->of(array_map(static fn (array $l): int => (int) $l['sku_id'], $lines)); // RF4: one read for the page
        $rows = array_map(static fn (array $l): array => self::screenLine($l, $drafts[(int) $l['sku_id']] ?? null, $invoices, $way[(int) $l['sku_id']] ?? null,
            $later[(int) $l['sku_id']] ?? null) + ['cannot' => DraftPos::refusal($l, $skipNoPrice)], $lines);
        // The report (docs/decisions.md W9.11): the lines grouped will run out, to buy, enough for now; the figures strip.
        foreach ($rows as &$r) {
            $r['group'] = $r['urgent'] ? 'urgent' : ((int) $r['packs'] > 0 ? 'buy' : 'enough');
            $r = self::ticked($r, $typed) + $r;
            $r['read_at'] ??= $read; // a stored line's own, read with it
        }
        unset($r);
        $me = $ctx->me();
        $canDraft = Documents::mayPost($me->roles, 'PO');
        $groups = Html::groups($rows, ['urgent' => ['blocked', Words::REORDER['group_urgent']], 'buy' => ['info', Words::REORDER['group_buy']],
            'enough' => ['done', Words::REORDER['group_enough']]]);
        $of = ['urgent' => $sums['urgent'], 'buy' => $sums['buy'], 'enough' => $total - $sums['urgent'] - $sums['buy']];
        foreach ($groups as &$grp) {
            $grp['total'] = $of[$grp['key']]; // of the whole list (RF6)
        }
        unset($grp);
        $notice = $this->notice($ctx);
        $names = [];
        foreach ($ctx->queries()->channels() as $c) {
            $names[(string) $c['code']] = (string) $c['name'];
        }
        return $ctx->page('reorder', [
            'rows' => $rows,
            'groups' => $groups,
            'strip' => ['urgent' => $sums['urgent'], 'value' => Html::money(ReorderList::amount($sums['value_e4'])), 'no_price' => $sums['no_price']],
            'away' => $away,
            'gone' => $this->gone($ctx, $typed ?? [], array_map(static fn (array $r): int => (int) $r['sku_id'], $rows)),
            'moreFrom' => $this->moreFrom($ctx, $f, ReorderLater::hidden($later), $canDraft),
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'filters' => $f,
            'filtered' => $f['brand'] !== null || $f['supplier'] !== null || $f['q'] !== '' || $f['urgent'] || $f['below'] || $f['later'],
            'history' => $list->header(),
            'channelNames' => $names,
            'brands' => $brands,
            'figures' => self::figures($ctx),
            'suppliers' => $list->suppliers(),
            'canDraft' => $canDraft,
            'canManage' => $me->can('reorder.manage'),
            'laterDays' => ReorderLater::DAYS,
            'lookOnly' => $canDraft ? null : Words::whoCan('doc.PO.post'),
            'formKey' => $canDraft ? ($error !== null ? ($ctx->req->field(FormOnce::FIELD) ?? FormOnce::newKey()) : FormOnce::newKey()) : null,
            'error' => $error,
            'created' => $notice === 'drafts' ? $this->created($ctx) : null,
            'query' => self::listQuery($f),
            // BF1, BF8: the choice (the usual cycles, the presets, the days chosen when they are not a preset), its range, its words.
            'buyFor' => ['days' => $days, 'min' => $range['min'], 'max' => $range['max'], 'words' => $days === null ? null : self::daysWords($days),
                'options' => self::buyForOptions($range['presets'], $days, $cycle = $this->cycle($ctx)), 'waiting' => $waiting,
                'made_of' => $days === null ? null : Words::say('REORDER_BUY_FOR', $cycle['about'] ? 'made_of_about' : 'made_of', $cycle['lead'], $cycle['safety'],
                    $cycle['lead'] + $days + $cycle['safety'])],
        ], $status, ['title' => Words::MENU['reorder'], 'active' => 'reorder', 'notice' => $status === 200 ? $this->laterNotice($ctx, $notice) ?? self::NOTICES[$notice ?? ''] ?? null : null]);
    }

    /**
     * The list's address for these filters (RF7): what every link back to the list carries, and where every press on it returns, the page too (from 2 on).
     *
     * @param array<string, mixed> $f ReorderList::filters()
     * @return array<string, int|string|null>
     */
    public static function listQuery(array $f, int $page = 1): array
    {
        return ['brand' => $f['brand'], 'supplier' => $f['supplier'], 'q' => $f['q'] === '' ? null : $f['q'], 'urgent' => $f['urgent'] ? '1' : null,
            'show' => $f['show'] === 'need' ? null : $f['show'], 'stock' => $f['stock'] === 'cw' ? null : $f['stock'], 'below' => $f['below'] ? '1' : null,
            'buy_for' => ($f['buy_for'] ?? null) === null ? null : (string) $f['buy_for'], 'later' => ($f['later'] ?? false) ? '1' : null, 'page' => $page > 1 ? (string) $page : null];
    }

    /** Back to the list a form was on, its filters and its page kept (the forms of the page carry them), with a notice. */
    public function backToList(UiRequest $req, string $notice): string
    {
        return Html::url('/ui/purchasing/reorder', ['notice' => $notice] + self::listQuery(ReorderList::filters($this->formFilters($req)), self::formPage($req)));
    }

    private static function formPage(UiRequest $req): int
    {
        return UiRequest::id($req->field('page')) ?? 1;
    }

    /**
     * The filters with the products hidden until later (RF5): what to buy leaves them out (`hide`), "only the hidden ones" is nothing else (`only`), every
     * product shows them with their words.
     *
     * @param array<string, mixed> $f
     * @param list<int> $hidden
     * @return array<string, mixed>
     */
    private static function withHidden(array $f, array $hidden): array
    {
        if ($f['later'] ?? false) {
            return $f + ['only' => $hidden];
        }
        return $f['show'] === 'need' || $f['below'] ? $f + ['hide' => $hidden] : $f;
    }

    /** `hide` and `only` on lines in hand, as ReorderLines has them on the stored ones. @param list<array<string, mixed>> $lines @param array<string, mixed> $f @return list<array<string, mixed>> */
    private static function keep(array $lines, array $f): array
    {
        return array_values(array_filter($lines, static fn (array $l): bool => !in_array((int) $l['sku_id'], $f['hide'] ?? [], true)
            && (!isset($f['only']) || in_array((int) $l['sku_id'], $f['only'], true))));
    }

    /** What the page had suggested, in packs (`suggested_seen`: product:packs of its rows). @return array<int, string> product => packs */
    private static function suggested(UiRequest $req): array
    {
        $seen = [];
        foreach (array_slice(explode(',', (string) $req->field('suggested_seen')), 0, ReorderList::PAGE) as $v) {
            if (preg_match('/^([1-9][0-9]{0,9}):([0-9]{1,10})$/D', $v, $m) === 1) {
                $seen[(int) $m[1]] = $m[2];
            }
        }
        return $seen;
    }

    /**
     * What the list's form held: each row's tick and amount with the supplier item and pack they were for (RF7). `own`: a person typed the amount, i.e. it is
     * not the one the page suggested (suggested(); not sent by an older page: every amount is taken as typed). `hand`, `hidden`: the page showed the row as one
     * a person ticks, as hidden (`hand_seen`, `hidden_seen`; not sent: as none).
     *
     * @return array<int, array{pick: bool, packs: string, own: bool, hand: bool, hidden: bool, si: string, upp: string}>
     */
    private static function typed(UiRequest $req): array
    {
        $out = [];
        $seen = self::suggested($req);
        $hand = array_fill_keys(self::ids($req->field('hand_seen'), ReorderList::PAGE), true);
        $hidden = array_fill_keys(self::ids($req->field('hidden_seen'), ReorderList::PAGE), true);
        foreach (array_slice($req->fieldsMatching('/^packs_[1-9][0-9]{0,9}$/'), 0, ReorderList::PAGE, true) as $name => $packs) {
            $sku = (int) substr($name, 6);
            $packs = mb_substr(trim($packs), 0, 20);
            $out[$sku] = ['pick' => $req->field("pick_{$sku}") === '1', 'packs' => $packs, 'own' => $packs !== ($seen[$sku] ?? null), 'hand' => isset($hand[$sku]),
                'hidden' => isset($hidden[$sku]), 'si' => (string) $req->field("si_{$sku}"), 'upp' => (string) $req->field("upp_{$sku}")];
        }
        return $out;
    }

    /**
     * A row's tick and amount. Drawn new: ticked when there is something to buy, it can be ordered, and nothing says it is coming or away already (a draft,
     * goods on the way, hidden, another supplier has it: `hand`, a person ticks those). Drawn again after a refusal: as the person left it, never ticked
     * anew, an amount nobody typed as the list suggests it now; a row whose main supplier or pack changed since is not filled in again and says so (RF7).
     * And a row that is one for a person to tick only since the page was drawn, or hidden only since then, comes back unticked with its note: nobody ticked it
     * as it is now. (Left ticked, the next page would say it had shown the row as hidden, and what somebody hid would be ordered.)
     *
     * @param array<string, mixed> $r
     * @param array<int, array{pick: bool, packs: string, own: bool, hand: bool, hidden: bool, si: string, upp: string}>|null $typed
     * @return array{hand: bool, ticked: bool, amount: int|string, kept_changed: bool}
     */
    private static function ticked(array $r, ?array $typed): array
    {
        $hand = (int) $r['in_drafts'] > 0 || $r['way'] !== null || $r['later'] !== null;
        $out = ['hand' => $hand, 'ticked' => (int) $r['packs'] > 0 && !$hand && $r['cannot'] === null, 'amount' => (int) $r['packs'], 'kept_changed' => false];
        if ($typed === null) {
            return $out;
        }
        $t = $typed[(int) $r['sku_id']] ?? null;
        if ($t !== null && ($t['si'] !== (string) $r['supplier_item_id'] || $t['upp'] !== (string) $r['upp'])) {
            return ['ticked' => false, 'kept_changed' => true] + $out;
        }
        if ($t === null) {
            return ['ticked' => false] + $out;
        }
        $since = ($hand && !$t['hand']) || (($r['later']['hides'] ?? false) && !$t['hidden']);
        return ['ticked' => $t['pick'] && !$since && $r['cannot'] === null] + ($t['own'] ? ['amount' => $t['packs']] : []) + $out;
    }

    /**
     * After a refused press: the products that were ticked and are not on the page any more (hidden by someone, not to buy now, on another page), with their
     * amounts, in words; null when there is none (RF7).
     *
     * @param array<int, array{pick: bool, packs: string, own: bool, hand: bool, hidden: bool, si: string, upp: string}> $typed
     * @param list<int> $shown
     */
    private function gone(Context $ctx, array $typed, array $shown): ?string
    {
        $had = array_diff_key(array_filter($typed, static fn (array $t): bool => $t['pick']), array_fill_keys($shown, true));
        if ($had === []) {
            return null;
        }
        $names = [];
        foreach ($ctx->db->all('SELECT id, name FROM sku WHERE id IN (' . implode(', ', array_fill(0, count($had), '?')) . ') ORDER BY name, id', array_keys($had)) as $s) {
            $packs = $had[(int) $s['id']]['packs'];
            $names[] = $packs === '' ? (string) $s['name'] : Words::say('REORDER_ROW', 'gone_had', (string) $s['name'], $packs);
        }
        $n = count($names);
        if ($n === 0) {
            return null;
        }
        $list = implode(', ', array_slice($names, 0, self::GONE_NAMED)) . ($n > self::GONE_NAMED ? ' ' . Words::say('REORDER', 'and_more', $n - self::GONE_NAMED) : '');
        return $n === 1 ? Words::say('REORDER_ROW', 'gone_one', $list) : Words::say('REORDER_ROW', 'gone_many', $n, $list);
    }

    /**
     * With a supplier chosen: how many more products to buy were last bought from it although another one is their main supplier, or none is (RF3). The list
     * and its drafts stay the main supplier's; those are put on an order to this supplier by hand.
     *
     * @param array<string, mixed> $f
     * @param list<int> $hidden
     * @return array{text: string, href: ?string}|null
     */
    private function moreFrom(Context $ctx, array $f, array $hidden, bool $canDraft): ?array
    {
        if ($f['supplier'] === null || $f['stock'] !== 'cw' || $f['later']) {
            return null;
        }
        $n = count((new ReorderLines($ctx->db))->ids(['supplier' => $f['supplier'], 'from' => 'last', 'buy_for' => $f['buy_for'], 'hide' => $hidden] + ReorderList::filters([])));
        $s = $n === 0 ? null : $ctx->db->one('SELECT name, status FROM supplier WHERE id = ?', [$f['supplier']]);
        return $s === null ? null : ['text' => $n === 1 ? Words::say('REORDER_ROW', 'more_from_one', (string) $s['name']) : Words::say('REORDER_ROW', 'more_from_many', $n, (string) $s['name']),
            'href' => $canDraft && $s['status'] !== 'inactive' ? Html::url('/ui/purchasing/orders/new', ['supplier' => $f['supplier'], 'fetch' => 1]) : null];
    }

    /**
     * The days the choices of "Buy for" are made of (RF8): the normal order cycle, delivery and spare days, and whether some products or suppliers have their own.
     *
     * @return array{review: int, lead: int, safety: int, about: bool, own_review: bool}
     */
    private function cycle(Context $ctx): array
    {
        $p = ReorderSettings::params($ctx->settings());
        return ['review' => $p['review'], 'lead' => $p['lead'], 'safety' => $p['safety'],
            'about' => $ctx->db->value('SELECT 1 FROM reorder_line WHERE listed = 1 AND (lead_days <> ? OR safety_days <> ?) LIMIT 1', [$p['lead'], $p['safety']]) !== null,
            'own_review' => $ctx->db->value("SELECT 1 FROM supplier WHERE status <> 'inactive' AND review_days <> ? LIMIT 1", [$p['review']]) !== null];
    }

    /** What "Supplier has none" or "Show it again now" did, with the product's name (RF5), read again from the redirect's `item`. */
    private function laterNotice(Context $ctx, ?string $notice): ?string
    {
        $id = UiRequest::id($ctx->req->param('item'));
        if ($id === null || !in_array($notice, ['later', 'again'], true)) {
            return null;
        }
        $sku = $ctx->db->one('SELECT code, name FROM sku WHERE id = ?', [$id]);
        $h = (new ReorderLater($ctx->db))->now([$id])[$id] ?? null;
        return match (true) {
            $sku === null || ($notice === 'later') === ($h === null) => null,
            $h === null => Words::say('REORDER_ROW', 'again_done', (string) $sku['name'], (string) $sku['code']),
            $h['hides'] => Words::say('REORDER_ROW', 'later_done', self::shortDay($h['until']), (string) $sku['name'], (string) $sku['code']),
            default => Words::say('REORDER_ROW', 'later_stays', (string) $sku['name'], (string) $sku['code'], $h['instead']['supplier'], self::shortDay($h['instead']['on'])),
        };
    }

    /** A UK day in few letters: "19 Dec", with its year when that is not this one. */
    public static function shortDay(string $ymd): string
    {
        return Explain::date($ymd, substr($ymd, 0, 4) !== Clock::now()->setTimezone(new \DateTimeZone('Europe/London'))->format('Y'));
    }

    /**
     * "Buy for N days" of a request (BF1, BF5): the list's filters with `buy_for` set from a number typed in $typed (it wins) or the choice,
     * and the note to show (null: none). A typed number that is not a whole number within the range is refused in words, the choice
     * standing; a choice outside the range gives the usual list, said in words.
     *
     * @param array<string, ?string> $q
     * @return array{0: array<string, mixed>, 1: ?string}
     */
    private function buyFor(Context $ctx, array $q, ?string $typed): array
    {
        $range = ReorderSettings::buyFor($ctx->settings());
        $note = null;
        $typed = trim((string) $typed);
        if ($typed !== '') {
            if (preg_match('/^[1-9][0-9]{0,2}$/D', $typed) === 1 && (int) $typed >= $range['min'] && (int) $typed <= $range['max']) {
                $q['buy_for'] = $typed;
            } else {
                $note = Words::say('REORDER_BUY_FOR', 'bad_typed', $range['min'], $range['max']);
            }
        }
        $f = ReorderList::filters($q);
        if ($f['buy_for'] === null && trim((string) ($q['buy_for'] ?? '')) !== '' || $f['buy_for'] !== null && ($f['buy_for'] < $range['min'] || $f['buy_for'] > $range['max'])) {
            $f['buy_for'] = null;
            $note ??= Words::say('REORDER_BUY_FOR', 'out_of_range', $range['min'], $range['max']);
        }
        return [$f, $note];
    }

    /** A number of days as people read it (BF8): "1 week", "2 weeks" for whole weeks, else "1 day", "10 days". */
    public static function daysWords(int $days): string
    {
        if ($days % 7 === 0) {
            return $days === 7 ? Words::REORDER_BUY_FOR['week_one'] : Words::say('REORDER_BUY_FOR', 'weeks', intdiv($days, 7));
        }
        return $days === 1 ? Words::REORDER_BUY_FOR['day_one'] : Words::say('REORDER_BUY_FOR', 'days', $days);
    }

    /**
     * The choices of "Buy for" (BF8): the usual order cycles first, then the presets, then the days chosen when they are not a preset (so the
     * list drawn for a typed number says so); the one shown is selected.
     *
     * Each says the days of stock it comes to (RF8): the days chosen with the days for delivery and the spare days ("about" when some products have their own).
     *
     * @param list<int> $presets
     * @param array{review: int, lead: int, safety: int, about: bool, own_review: bool} $cycle
     * @return list<array{value: string, words: string, selected: bool}>
     */
    public static function buyForOptions(array $presets, ?int $days, array $cycle): array
    {
        $words = static fn (int $d): string => Words::say('REORDER_BUY_FOR', $cycle['about'] ? 'choice_about' : 'choice', self::daysWords($d), $cycle['lead'] + $d + $cycle['safety']);
        $out = [['value' => '', 'words' => $cycle['own_review'] ? Words::REORDER_BUY_FOR['usual'] : Words::say('REORDER_BUY_FOR', 'usual_days', $cycle['review']),
            'selected' => $days === null]];
        foreach ($presets as $p) {
            $out[] = ['value' => (string) $p, 'words' => $words($p), 'selected' => $p === $days];
        }
        if ($days !== null && !in_array($days, $presets, true)) {
            $out[] = ['value' => (string) $days, 'words' => $words($days), 'selected' => true];
        }
        return $out;
    }

    /**
     * A line of What to buy as people read it (plan F307-F310, F318, F322): sells a day, have + ordered, the suggestion in packs,
     * its cost in £, days left, the flags in words, the plain "Why" sentences (Ui\ReorderWhy) and the maths (Reorder\Explain), and
     * the draft order it is on already.
     *
     * @param array<string, mixed> $l a ReorderList::explain() line
     * @param bool $invoices the reader may open the supplier's invoices (invoices.view, as it is now): only then an invoice's number (SP5)
     * @param array<string, mixed>|null $way what is on its way (OnTheWay::of(), RF4)
     * @param array<string, mixed>|null $later "Supplier has none" (ReorderLater::now(), RF5)
     * @return array<string, mixed>
     */
    public static function screenLine(array $l, ?int $draft, bool $invoices, ?array $way = null, ?array $later = null): array
    {
        $flags = [];
        foreach ((array) $l['flags'] as $fl) {
            $rules = match ($fl) {
                // The product card's flags name the rules (I123): "Blocked: … (tank or pod over 2 ml)".
                'card_blocked' => ItemRules::labels((array) $l['card_blocked']),
                'card_warning' => ItemRules::labels((array) $l['card_warnings']),
                default => '',
            };
            $flags[] = ['flag' => (string) $fl, 'word' => Words::of('REORDER_FLAG', (string) $fl) . ($rules === '' ? '' : ' (' . $rules . ')'),
                'tone' => in_array($fl, self::FLAG_BLOCKED, true) ? 'blocked' : (in_array($fl, self::FLAG_NEEDS, true) ? 'needs' : 'info')];
        }
        if (!empty($l['below_safety'])) { // pack G (PG5): below the safety stock now
            $flags[] = ['flag' => 'below', 'word' => Words::say('REORDER_ENGINE', 'below_chip', (int) $l['safety_stock']), 'tone' => 'needs'];
        }
        if (($l['out'] ?? null) !== null) { // RF4: the worst news first
            array_unshift($flags, ['flag' => 'out', 'word' => self::outWords($l['out']), 'tone' => 'blocked']);
        }
        $inDrafts = (int) $l['in_drafts'];
        return $l + [
            'per_day' => ReorderList::perDay((int) $l['d_e6']),
            'value' => Html::money(ReorderList::amount($l['value_e4'])),
            'price' => Html::money($l['pack_price']),
            'price_e4' => $l['pack_price'] === null ? null : PoMath::e4((string) $l['pack_price']), // what is ticked, added up on the page
            // CW-1301 (SP5): a line stored before it has none until the next refresh.
            'price_words' => PriceFrom::words($l['price_from'] ?? null, $invoices),
            'price_was' => PriceFrom::was($l['price_from'] ?? null),
            'days_left' => ReorderWhy::daysLeft($l['cover_now_e1']),
            'why' => ReorderWhy::sentences($l),
            'flag_list' => $flags,
            'draft' => $draft,
            'draft_note' => $inDrafts === 0 ? null : ($inDrafts >= (int) $l['need'] ? Words::REORDER['on_draft_covers']
                : Words::say('REORDER', 'on_draft_more', (int) $l['need'] - $inDrafts)),
            'last_words' => self::lastWords($l, $invoices),
            'way' => $way === null ? null : ['line' => $on = self::wayLine($way, $invoices), 'words' => Words::say('REORDER_ROW', 'way', $on), 'invoices' => $way['invoices'], 'note' => Words::REORDER_ROW[(int) $l['units'] > 0
                && $way['units'] >= (int) $l['units'] ? 'way_covers' : 'way_tick'], 'links' => $invoices],
            'later' => $later === null ? null : ['hides' => $later['hides'], 'supplier_id' => $later['supplier_id'], 'words' => self::laterWords($later)],
        ];
    }

    /** "Hidden until 3 Jan: … has none (…)", or, with another supplier that has it, to buy it there (RF5). @param array<string, mixed> $later ReorderLater::now() */
    public static function laterWords(array $later): string
    {
        return $later['hides'] ? Words::say('REORDER_ROW', 'later_row', self::shortDay($later['until']), $later['supplier'], $later['by'], self::shortDay($later['on']))
            : Words::say('REORDER_ROW', 'later_buy', $later['supplier'], self::shortDay($later['until']), $later['by'], self::shortDay($later['on']), $later['instead']['supplier'],
                self::shortDay($later['instead']['on']));
    }

    /** "Sold out today", "Out for 12 days", "Out for 37 days or more" (RF4). @param array{since: string, open: bool} $out */
    private static function outWords(array $out): string
    {
        $days = DemandMath::day(Clock::now()->setTimezone(new \DateTimeZone('Europe/London'))->format('Y-m-d')) - DemandMath::day($out['since']);
        return match (true) {
            $days <= 0 => Words::REORDER_ROW['out_today'],
            $out['open'] => Words::say('REORDER_ROW', 'out_more', $days),
            $days === 1 => Words::REORDER_ROW['out_one'],
            default => Words::say('REORDER_ROW', 'out_many', $days),
        };
    }

    /**
     * "Last bought 19 Dec from … at £2.83" when that delivery's own price is still that supplier's; else who and when, and apart "Price now £2.83 (typed
     * 22 Dec 2026)" (RF3, E11) - unless it is the price of the Cost column already (the main supplier, the same pack). Null: no delivery known.
     *
     * @param array<string, mixed> $l
     * @return array{line: string, last: string, now: ?string}|null
     */
    public static function lastWords(array $l, bool $invoices): ?array
    {
        $b = $l['last_bought'] ?? null;
        if ($b === null) {
            return null;
        }
        $day = self::shortDay($b['on']);
        $price = Html::money($b['price']);
        $pack = (int) $b['upp'];
        $line = match (true) {
            !$b['own'] => Words::say('REORDER_ROW', 'last_from', $day, $b['supplier']),
            $pack > 1 => Words::say('REORDER_ROW', 'last_from_pack', $day, $b['supplier'], $price, $pack),
            default => Words::say('REORDER_ROW', 'last_from_at', $day, $b['supplier'], $price),
        };
        $shown = (int) $b['supplier_id'] === (int) $l['supplier_id'] && $pack === (int) $l['upp'];
        $from = $b['own'] || $price === '' || $shown ? null : PriceFrom::words($b['from'], $invoices);
        return ['line' => $line, 'last' => Words::say('REORDER_ROW', 'last', $line), 'now' => $from === null ? null
            : ($pack > 1 ? Words::say('REORDER_ROW', 'price_now_pack', $price, $pack, $from) : Words::say('REORDER_ROW', 'price_now', $price, $from))];
    }

    /**
     * What is on its way: "110 (invoice SINV-000801, 23 Dec)"; several invoices: each with its units. An invoice's number is for who may open invoices (SP5).
     *
     * @param array{units: int, invoices: list<array{id: int, number: string, on: string, units: int}>} $way
     */
    public static function wayLine(array $way, bool $invoices): string
    {
        $on = static fn (array $i): string => $invoices ? Words::say('REORDER_ROW', 'way_on', $i['number'], self::shortDay($i['on'])) : Words::say('REORDER_ROW', 'way_on_plain', self::shortDay($i['on']));
        return Words::say('REORDER_ROW', 'way_line', Html::int($way['units']), count($way['invoices']) === 1 ? $on($way['invoices'][0])
            : implode('; ', array_map(static fn (array $i): string => Words::say('REORDER_ROW', 'way_part', Html::int($i['units']), $on($i)), $way['invoices'])));
    }

    /**
     * The first draft (or waiting) order each of these products is on (plan F309: "Already on a draft – open it").
     *
     * @param list<int> $skus
     * @return array<int, int> sku id => document id
     */
    private static function draftsOf(Context $ctx, array $skus): array
    {
        if ($skus === []) {
            return [];
        }
        $out = [];
        foreach ($ctx->db->all("SELECT dl.sku_id, MIN(d.id) AS doc FROM document_line dl JOIN document d ON d.id = dl.document_id WHERE d.doc_type = 'PO' "
            . "AND d.status IN ('draft', 'awaiting_approval') AND dl.sku_id IN (" . implode(', ', array_fill(0, count($skus), '?')) . ') GROUP BY dl.sku_id', $skus) as $r) {
            $out[(int) $r['sku_id']] = (int) $r['doc'];
        }
        return $out;
    }

    /**
     * The drafts a "create draft PO" made and the items it skipped (from the redirect's ids, re-read and re-checked).
     *
     * @return array{drafts: list<array<string, mixed>>, skipped: list<array<string, mixed>>, more: int}
     */
    private function created(Context $ctx): array
    {
        $ids = self::ids($ctx->req->param('drafts'), 100);
        $drafts = $ids === [] ? [] : $ctx->db->all(
            'SELECT d.id, d.status, d.number, s.code AS supplier, s.name AS supplier_name, s.min_order_value, po.net_total, '
            . '(SELECT COUNT(*) FROM document_line l WHERE l.document_id = d.id) AS `lines`, '
            . "(SELECT COUNT(*) FROM po_line pl WHERE pl.document_id = d.id AND pl.kind = 'item' AND pl.pack_price = 0) AS no_price "
            . 'FROM document d JOIN purchase_order po ON po.document_id = d.id '
            . "JOIN supplier s ON s.id = po.supplier_id WHERE d.doc_type = 'PO' AND po.source = 'reorder' AND d.id IN (" . implode(', ', array_fill(0, count($ids), '?'))
            . ') ORDER BY d.id', $ids);
        foreach ($drafts as &$d) {
            $d['below_minimum'] = $d['min_order_value'] !== null && PoMath::e2((string) $d['net_total']) < PoMath::e2((string) $d['min_order_value']);
            $n = (int) $d['lines'];
            $d['line'] = Words::say('REORDER', 'made_line', (string) $d['supplier_name'], $n === 1 ? Words::ORDERS['products_one'] : Words::say('ORDERS', 'products_many', $n),
                Html::money($d['net_total']));
            $k = (int) $d['no_price'];
            $d['no_price_text'] = $k === 0 ? null : ($k === 1 ? Words::REORDER_ENGINE['made_no_price_one'] : Words::say('REORDER_ENGINE', 'made_no_price_many', $k)); // SP4
        }
        unset($d);
        $skus = self::ids($ctx->req->param('skipped'), self::SKIPPED_IN_URL);
        $changed = array_flip(self::ids($ctx->req->param('changed'), self::SKIPPED_IN_URL));
        $skipped = [];
        if ($skus !== []) {
            $later = (new ReorderLater($ctx->db))->now($skus);
            foreach ($this->list($ctx)->lines(ReorderList::filters(['show' => 'all']), $skus) as $l) {
                $skipped[] = ['sku_id' => $l['sku_id'], 'code' => $l['code'], 'name' => $l['name'], 'reason' => match (true) {
                    isset($changed[(int) $l['sku_id']]) => Words::REORDER['skip_changed'], // pack PO (PO11)
                    $l['never'] !== null && in_array('merged', $l['flags'], true) => Words::REORDER['skip_merged'],
                    in_array('own_item', $l['flags'], true) => Words::say('REORDER_ENGINE', 'skip_own_item', (string) $l['own_shop']), // SP4
                    in_array('card_blocked', $l['flags'], true) => Words::say('REORDER', 'skip_blocked', ItemRules::labels($l['card_blocked'])),
                    // Pack G (PG8): never suggested, a main supplier not approved yet, no price.
                    in_array('discontinued', $l['flags'], true) => Words::REORDER_ENGINE['skip_discontinued'],
                    in_array('do_not_reorder', $l['flags'], true) => Words::REORDER_ENGINE['skip_never'],
                    $l['supplier_item_id'] === null => Words::REORDER['skip_no_supplier'],
                    $l['supplier_status'] === 'inactive' => Words::say('REORDER', 'skip_supplier_stopped', (string) ($l['supplier_name'] ?? $l['supplier'])),
                    $l['supplier_status'] !== 'active' => Words::say('REORDER_ENGINE', 'skip_supplier_waiting', (string) ($l['supplier_name'] ?? $l['supplier'])),
                    ($later[(int) $l['sku_id']]['hides'] ?? false) => Words::say('REORDER_ROW', 'skip_later', self::shortDay($later[(int) $l['sku_id']]['until']),
                        $later[(int) $l['sku_id']]['by']), // RF5
                    $l['pack_price'] === null => Words::REORDER_ENGINE['skip_no_price'],
                    default => Words::REORDER['skip_other'],
                }];
            }
        }
        $more = UiRequest::id($ctx->req->param('skipped_n'));
        return ['drafts' => $drafts, 'skipped' => $skipped, 'more' => $more === null ? 0 : max(0, $more - count($skus))];
    }

    /** @param array<string, ?string>|null $typed */
    private function itemPage(Context $ctx, int $id, int $status, ?string $error, ?array $typed, ?string $notice): HtmlResponse
    {
        $sku = $ctx->db->one('SELECT s.id, s.code, s.name, s.brand, s.merged_into_sku_id, m.code AS merged_code FROM sku s LEFT JOIN sku m ON m.id = s.merged_into_sku_id '
            . 'WHERE s.id = ?', [$id]);
        if ($sku === null) {
            return $ctx->error(404, 'unknown_item', Words::ERROR['unknown_item'], ['/ui/purchasing/reorder', Words::MENU['reorder']]);
        }
        $list = $this->list($ctx);
        $line = $list->explain($list->lines(ReorderList::filters(['show' => 'all']), [$id]))[0] ?? null;
        $demand = $ctx->db->one('SELECT rate, rate_short, rate_long, rate_raw_30, computed_at, units_365, first_sale_date, last_sale_date, CAST(monthly AS CHAR) AS monthly '
            . 'FROM reorder_demand WHERE sku_id = ?', [$id]);
        $live = null;
        $liveError = null;
        try {
            $live = (new DemandBuilder($ctx->db, $ctx->settings()))->item($id);
        } catch (CwException $e) {
            $liveError = $e->getMessage();
        }
        $settings = (new ReorderSettings($ctx->db))->item($id);
        $brand = $sku['brand'] === null ? null : (new ReorderSettings($ctx->db))->brand((string) $sku['brand']);
        $names = [];
        foreach ($ctx->queries()->channels() as $c) {
            $names[(string) $c['code']] = (string) $c['name'];
        }
        $title = Words::say('REORDER_ITEM', 'title', (string) $sku['name'], (string) $sku['code']);
        return $ctx->page('reorder_item', [
            'sku' => $sku,
            'title' => $title,
            'line' => $line === null ? null : self::screenLine($line, null, $ctx->me()->can('invoices.view'), (new OnTheWay($ctx->db))->of([$id])[$id] ?? null,
                (new ReorderLater($ctx->db))->now([$id])[$id] ?? null),
            'demand' => $demand,
            'monthly' => $demand === null ? ($live['monthly'] ?? []) : Html::json($demand['monthly']),
            'live' => $live,
            'liveError' => $liveError === null ? null : PurchaseOrdersController::sentence($liveError),
            'channelNames' => $names,
            'settings' => $settings,
            'brand' => $brand,
            'params' => $list->params(),
            'version' => $settings === null ? 0 : (int) $settings['version'],
            'typed' => $typed,
            'canManage' => $ctx->me()->can('reorder.manage'),
            'error' => $error,
            'dayReason' => ['promo' => Words::REORDER_ITEM['r_promo'], 'oos' => Words::REORDER_ITEM['r_oos'], 'before_first' => Words::REORDER_ITEM['before_first'],
                'nodata' => Words::REORDER_ITEM['before_history']],
        ], $status, ['title' => $title, 'active' => 'reorder', 'notice' => $notice]);
    }

    /** @param array<string, ?string>|null $typed */
    private function brandsPage(Context $ctx, ?string $brand, int $status, ?string $error, ?array $typed, ?string $notice): HtmlResponse
    {
        $rows = $ctx->db->all(
            'SELECT b.brand, b.items, b.rate, rb.demand_factor, rb.safety_days, rb.note, rb.version, rb.updated_at, u.display_name AS updated_by_name FROM ('
            . 'SELECT s.brand, COUNT(*) AS items, SUM(d.rate) AS rate FROM reorder_demand d JOIN sku s ON s.id = d.sku_id WHERE s.brand IS NOT NULL GROUP BY s.brand '
            . 'UNION SELECT rb2.brand, 0, NULL FROM reorder_brand rb2 WHERE NOT EXISTS (SELECT 1 FROM reorder_demand d2 JOIN sku s2 ON s2.id = d2.sku_id WHERE s2.brand = rb2.brand)'
            . ') b LEFT JOIN reorder_brand rb ON rb.brand = b.brand LEFT JOIN staff_user u ON u.id = rb.updated_by ORDER BY b.brand');
        $current = $brand === null ? null : (new ReorderSettings($ctx->db))->brand($brand);
        $p = ReorderSettings::params($ctx->settings());
        return $ctx->page('reorder_brands', [
            'rows' => $rows,
            'brand' => $current !== null ? (string) $current['brand'] : $brand,
            'current' => $current,
            'version' => $current === null ? 0 : (int) $current['version'],
            'typed' => $typed,
            'defaultSafety' => $p['safety'],
            'canManage' => $ctx->me()->can('reorder.manage'),
            'error' => $error,
            'lookOnly' => $ctx->me()->can('reorder.manage') ? null : Words::whoCan('reorder.manage'),
        ], $status, ['title' => Words::title('reorder_brands'), 'active' => 'reorder', 'notice' => $notice]);
    }

    /** @param array<string, ?string>|null $typed */
    private function anomaliesPage(Context $ctx, int $status, ?string $error, ?array $typed, ?string $notice): HtmlResponse
    {
        $canManage = $ctx->me()->can('reorder.manage');
        return $ctx->page('reorder_anomalies', [
            'rows' => $ctx->db->all('SELECT a.*, c.code AS channel_code, cu.display_name AS created_by_name, eu.display_name AS ended_by_name FROM demand_anomaly a '
                . 'LEFT JOIN channel c ON c.id = a.channel_id LEFT JOIN staff_user cu ON cu.id = a.created_by LEFT JOIN staff_user eu ON eu.id = a.ended_by '
                . 'ORDER BY a.is_active DESC, a.date_from DESC, a.id DESC'),
            'channels' => $ctx->db->all('SELECT id, code, name FROM channel ORDER BY code'),
            'canManage' => $canManage,
            'formKey' => $canManage ? ($error !== null ? ($ctx->req->field(FormOnce::FIELD) ?? FormOnce::newKey()) : FormOnce::newKey()) : null,
            'typed' => $typed,
            'error' => $error,
            'maxDays' => ReorderSettings::ANOMALY_MAX_DAYS + 1,
            'lookOnly' => $canManage ? null : Words::whoCan('reorder.manage'),
            'channelNames' => array_column($ctx->db->all('SELECT code, name FROM channel'), 'name', 'code'),
        ], $status, ['title' => Words::title('reorder_anomalies'), 'active' => 'reorder', 'notice' => $notice]);
    }

    // ------------------------------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------------------------------

    private function list(Context $ctx): ReorderList
    {
        return new ReorderList($ctx->db, $this->pos($ctx), $ctx->settings());
    }

    private function pos(Context $ctx): PurchaseOrders
    {
        return new PurchaseOrders($ctx->db, $ctx->documents(), $ctx->settings());
    }

    private function draftPos(Context $ctx): DraftPos
    {
        $pos = $this->pos($ctx);
        return new DraftPos($ctx->db, $pos, new ReorderList($ctx->db, $pos, $ctx->settings()), new ReorderRefresh($ctx->db, $pos, $ctx->settings()), $ctx->settings());
    }

    /** Pack G: the purchase orders (the pack's other pages build their ReorderList with it). */
    public function purchaseOrders(Context $ctx): PurchaseOrders
    {
        return $this->pos($ctx);
    }

    /** Pack G: the stored list's writer. */
    public function refresher(Context $ctx): ReorderRefresh
    {
        return new ReorderRefresh($ctx->db, $this->pos($ctx), $ctx->settings());
    }

    /**
     * Pack G (PG4): every line worked out again now when the list holds at most reorder.refresh_inline_max_items items; above it 409
     * refresh_later (the schedule does it). Another run already working: nothing to do.
     */
    public function refreshAll(Context $ctx): void
    {
        $e = ReorderSettings::engine($ctx->settings());
        $refresh = $this->refresher($ctx);
        $n = count($refresh->base());
        if ($n > $e['inline_max']) {
            throw new CwException('refresh_later', Words::say('REORDER_ENGINE', 'refresh_later', $n, $e['refresh_minutes']), 409);
        }
        try {
            $refresh->all();
        } catch (CwException $x) {
            if ($x->errorCode !== 'refresh_running') {
                throw $x;
            }
        }
    }

    /**
     * Pack G (PG4): some lines worked out again now, when they are at most reorder.refresh_inline_max_items (else the schedule does it).
     *
     * @param list<int> $skus
     */
    public function refreshSome(Context $ctx, array $skus): void
    {
        if ($skus !== [] && count($skus) <= ReorderSettings::engine($ctx->settings())['inline_max']) {
            $this->refresher($ctx)->items($skus);
        }
    }

    /**
     * Pack G: when the stored list was last worked out, how often, and whether the last run failed.
     *
     * @return array{at: ?string, minutes: int, failed: bool}
     */
    public static function figures(Context $ctx): array
    {
        $row = $ctx->db->one("SELECT ok_at, error FROM reorder_job WHERE job = 'lines'");
        return ['at' => $row === null || $row['ok_at'] === null ? null : (string) $row['ok_at'],
            'minutes' => ReorderSettings::engine($ctx->settings())['refresh_minutes'], 'failed' => $row !== null && $row['error'] !== null];
    }

    /** @return array<string, ?string> */
    private function query(UiRequest $req): array
    {
        $out = [];
        foreach (['brand', 'supplier', 'q', 'urgent', 'show', 'stock', 'below', 'buy_for', 'later'] as $k) {
            $out[$k] = $req->param($k);
        }
        return $out;
    }

    /** The list's filters a POST carries (hidden fields), so a refused form redraws the same list. @return array<string, ?string> */
    private function formFilters(UiRequest $req): array
    {
        $out = [];
        foreach (['brand', 'supplier', 'q', 'urgent', 'show', 'stock', 'below', 'buy_for', 'later'] as $k) {
            $out[$k] = $req->field($k);
        }
        return $out;
    }

    private function notice(Context $ctx): ?string
    {
        $n = $ctx->req->param('notice');
        return $n !== null && isset(self::NOTICES[$n]) ? $n : null;
    }

    /** @return list<int> the positive ids of a comma list (at most $max) */
    private static function ids(?string $v, int $max): array
    {
        $out = [];
        foreach (explode(',', (string) $v) as $x) {
            $id = UiRequest::id(trim($x));
            if ($id !== null) {
                $out[$id] = $id;
            }
        }
        return array_slice(array_values($out), 0, $max);
    }
}
