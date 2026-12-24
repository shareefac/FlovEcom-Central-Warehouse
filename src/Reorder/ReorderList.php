<?php

declare(strict_types=1);

namespace CW\Reorder;

use CW\Catalogue\ItemRules;
use CW\Clock;
use CW\Db;
use CW\PurchaseOrders\PoMath;
use CW\PurchaseOrders\PurchaseOrders;
use CW\Purchasing;
use CW\Settings;
use CW\Suppliers\SupplierPrices;

/**
 * The IM9 basic reorder list (spec §7.4; docs/decisions.md I64, I65): one line per item with a demand row (reorder_demand)
 * or a minimum stock, computed now from the stored demand, the item / brand / supplier settings, CW's stock (or the site's,
 * while the sites are not live), the purchase orders on order and in drafts. Reads only.
 *
 * For item s with preferred supplier item p (none: packs of 1, MOQ 1, flag no_supplier):
 *   L = item.lead_days_override ?? p.lead_days ?? supplier.default_lead_days ?? reorder.default_lead_days
 *   R = supplier.review_days ?? reorder.default_review_days
 *   S = item.safety_days ?? brand.safety_days ?? reorder_supplier.safety_days (the main supplier's; pack G, PG6) ?? reorder.default_safety_days
 *   φ = item.demand_factor ?? brand.demand_factor ?? 1.00;  d = rate(s) × φ
 * then ReorderMath. Available A: `cw` = Σ sellable warehouses and the bond, each once (on_hand - allocated - held; Purchasing::stockOf,
 * CW-1279 BWS6); `site` = Σ over the item's
 * vapeandgo listings of u × its usable site stock (sellable: max(0, stock); unsellable: 0; In-Stock mode or negative
 * flagged site_stock_unreliable, I78), labelled with its snapshot date. On order O = PurchaseOrders::onOrder;
 * in drafts D = PurchaseOrders::inDrafts (shown, never counted). Never suggested (k = 0, shown only with show=all):
 * do_not_reorder, merged items, and from the item card (IM3, docs/decisions.md I103, I105, I113): a discontinued item and an item
 * its card BLOCKS (a person confirmed it breaks a TRPR or the single-use rule; until a person confirms the card again). A rule
 * no confirmation stands behind is flagged `card_warning` and the item is still suggested.
 *
 * Pack G (docs/decisions.md PG5-PG7): each line also carries its safety stock and whether the stock available now is below it
 * (ReorderMath), the item's low-stock figure (item_reorder.low_stock_level), and the source of its spare days. The list's items
 * include those with a low-stock figure. CW-1303 (RF3, RF4): and who it was last bought from (`last_bought`: LastBought) and since when it
 * has been out (`out`: OutDays): said beside the line, they change no figure of it. The screens read the stored lines (ReorderRefresh -> reorder_line, ReorderLines); this
 * class works them out (the refresh, one item's page, "create draft orders", the website-stock view).
 */
final class ReorderList
{
    public const PAGE = 200;
    public const SITE_CHANNEL = 'vapeandgo';
    public const SHOW = ['need', 'all'];
    public const STOCK = ['cw', 'site'];

    private readonly Settings $settings;
    /** @var array<string, mixed>|null */
    private ?array $params = null;
    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /** @param (\Closure(): \DateTimeImmutable)|null $clock */
    public function __construct(private readonly Db $db, private readonly PurchaseOrders $pos, ?Settings $settings = null, ?\Closure $clock = null)
    {
        $this->settings = $settings ?? new Settings($db);
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => Clock::now();
    }

    /** @return array<string, mixed> ReorderSettings::params() */
    public function params(): array
    {
        return $this->params ??= ReorderSettings::params($this->settings);
    }

    /**
     * The filters of the screen and the CSV from a query string (unknown values fall back to the defaults).
     *
     * @param array<string, ?string> $q brand, supplier, q, urgent, show, stock, below (pack G: below the safety stock only, whatever
     *   there is to buy), buy_for ("Buy for N days", docs/decisions.md BF1: a whole number of days 1-999, else the usual order cycles;
     *   the screens keep it within ReorderSettings::buyFor()), later (RF5: only the products hidden until later; the page gives their ids)
     * @return array{brand: ?string, supplier: ?int, q: string, urgent: bool, show: string, stock: string, below: bool, buy_for: ?int, later: bool}
     */
    public static function filters(array $q): array
    {
        $brand = trim((string) ($q['brand'] ?? ''));
        $supplier = $q['supplier'] ?? null;
        $days = $q['buy_for'] ?? null;
        return [
            'brand' => $brand === '' ? null : mb_substr($brand, 0, 128),
            'supplier' => is_string($supplier) && preg_match('/^[1-9][0-9]{0,9}$/D', $supplier) === 1 ? (int) $supplier : null,
            'q' => mb_substr(trim((string) ($q['q'] ?? '')), 0, 100),
            'urgent' => ($q['urgent'] ?? null) === '1',
            'show' => in_array($q['show'] ?? null, self::SHOW, true) ? (string) $q['show'] : 'need',
            'stock' => in_array($q['stock'] ?? null, self::STOCK, true) ? (string) $q['stock'] : 'cw',
            'below' => ($q['below'] ?? null) === '1',
            'buy_for' => is_string($days) && preg_match('/^[1-9][0-9]{0,2}$/D', $days) === 1 ? (int) $days : null,
            'later' => ($q['later'] ?? null) === '1',
        ];
    }

    /**
     * A line bought for $days days (docs/decisions.md BF1, BF2): the line's figures worked out again by ReorderMath with $days in place of
     * its order cycle (R), everything else as the line has it (sales a day, delivery and spare days, the smallest and largest stock, stock and
     * on order, the pack, its smallest order and steps, the rounding, never suggested, the price). The reorder point, "urgent" and the safety
     * stock do not depend on R, so they stay as they are. Adds `buy_for` (the days) and `usual_review` (the line's own R); `review` is the
     * days. The same for a line worked out now and a stored line (its JSON): the list, its download and the drafts agree.
     *
     * @param array<string, mixed> $l a line of lines() (usual)
     * @return array<string, mixed>
     */
    public static function forDays(array $l, int $days): array
    {
        return array_replace($l, self::worked($l, $days), ['review' => $days, 'usual_review' => (int) ($l['usual_review'] ?? $l['review']), 'buy_for' => $days]);
    }

    /**
     * The same line bought in another pack (CW-1303, RF2, E4): what to order from a CHOSEN supplier, with that supplier item's pack, smallest order, steps
     * and price; the need stays the line's own (its days, its stock), as does "Buy for". The step of 5 is worked out again from the pack in use: singly
     * from one supplier, whole packs from another.
     *
     * @param array<string, mixed> $l a line of lines()
     * @param array{upp: int, moq: int, mult: int, pack_price: ?string} $pack
     * @return array<string, mixed>
     */
    public static function forPack(array $l, array $pack): array
    {
        $l = array_replace($l, ['upp' => $pack['upp'], 'moq' => $pack['moq'], 'mult' => $pack['mult'], 'pack_price' => $pack['pack_price']]);
        return array_replace($l, self::worked($l, (int) $l['review']));
    }

    /** ReorderMath with a line's own figures and $review days of order cycle. @param array<string, mixed> $l @return array<string, mixed> */
    private static function worked(array $l, int $review): array
    {
        return ReorderMath::line([
            'rate_e4' => (int) $l['rate_e4'], 'factor_e2' => (int) $l['factor_e2'], 'lead' => (int) $l['lead'], 'review' => $review, 'safety' => (int) $l['safety'],
            'min_stock' => $l['min_stock'] === null ? null : (int) $l['min_stock'], 'max_stock' => $l['max_stock'] === null ? null : (int) $l['max_stock'],
            'available' => (int) $l['available'], 'on_order' => (int) $l['on_order'], 'in_drafts' => (int) $l['in_drafts'], 'upp' => (int) $l['upp'],
            'moq' => (int) $l['moq'], 'mult' => (int) $l['mult'], 'rounding' => (string) $l['rounding'], 'never' => $l['never'] !== null,
            'pack_price_e4' => $l['pack_price'] === null ? null : PoMath::e4((string) $l['pack_price']),
            'round_to' => (int) ($l['round_to'] ?? 1), // the step the line was worked out with (RF2), as the SQL of "Buy for N days" uses
        ]);
    }

    /**
     * Every line matching the filters, in list order (ReorderMath::compare). $skus limits the list to those items (the
     * draft-PO form); $withExplain adds `explain` (the "Why" text) to each line. With `buy_for` (BF1) every line is bought for those
     * days (forDays()) before "Products to buy" and the order are applied.
     *
     * @param array{brand: ?string, supplier: ?int, q: string, urgent: bool, show: string, stock: string, below?: bool, buy_for?: ?int} $f
     * @param list<int>|null $skus
     * @return list<array<string, mixed>>
     */
    public function lines(array $f, ?array $skus = null, bool $withExplain = false): array
    {
        $p = $this->params();
        $where = [];
        $params = [];
        if ($f['brand'] !== null) {
            $where[] = 's.brand = ?';
            $params[] = $f['brand'];
        }
        if ($f['supplier'] !== null) {
            $where[] = 'si.supplier_id = ?';
            $params[] = $f['supplier'];
        }
        if ($f['q'] !== '') {
            if (preg_match('/^(?:cw-?)?0*([0-9]{1,10})$/iD', $f['q'], $m) === 1) {
                $where[] = 's.id = ?';
                $params[] = (int) $m[1];
            } else {
                foreach (array_slice(preg_split('/\s+/u', $f['q'], -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 6) as $w) {
                    $where[] = "CONCAT_WS(' ', s.name, s.brand, s.code) LIKE ?";
                    $params[] = '%' . addcslashes($w, '\\%_') . '%';
                }
            }
        }
        if ($skus !== null) {
            if ($skus === []) {
                return [];
            }
            $where[] = 's.id IN (' . implode(', ', array_fill(0, count($skus), '?')) . ')';
            $where[] = '(d.sku_id IS NOT NULL OR r.min_stock IS NOT NULL OR r.low_stock_level IS NOT NULL)';
            array_push($params, ...array_map('intval', $skus));
        }
        $rows = $this->db->all(
            'SELECT s.id, s.code, s.name, s.brand, s.merged_into_sku_id, m.code AS merged_code, d.rate, d.rate_raw_30, d.computed_at, '
            . 'r.safety_days, r.lead_days_override, r.min_stock, r.max_stock, r.demand_factor, r.pack_rounding, r.do_not_reorder, r.low_stock_level, rs.safety_days AS supplier_safety, '
            . 'rb.demand_factor AS brand_factor, rb.safety_days AS brand_safety, si.id AS si_id, si.supplier_id, si.supplier_code, si.purchase_unit, si.units_per_pack, '
            . 'si.moq_packs, si.order_multiple_packs, si.lead_days AS si_lead, sup.code AS supplier_code_cw, sup.name AS supplier_name, '
            . 'sup.status AS supplier_status, sup.default_lead_days, sup.review_days, ic.product_type AS card_type, ic.liquid_ml AS card_ml, '
            . 'ic.nicotine_mg AS card_mg, ic.single_use AS card_single_use, ic.discontinued AS card_discontinued, ic.first_confirmed_at AS card_first_confirmed, '
            . 'ic.confirmed_at AS card_confirmed_at, ic.confirmed_breaches AS card_confirmed_breaches, '
            // CW-1153 (docs/decisions.md VB16): a shop's own item (its own stock, bought with its own money) is never ours to reorder
            . '(SELECT oc.name FROM item_owner op JOIN channel oc ON oc.id = op.channel_id WHERE op.sku_id = s.id AND op.to_at IS NULL) AS own_shop '
            // The list's items: with demand, a smallest stock or a low-stock figure. For some items (the refresh's chunks, a draft, one
            // item's page) the same test on the item's own rows, so the whole list's ids are not read for every chunk (pack G, PG12).
            . ($skus === null ? 'FROM (SELECT sku_id FROM reorder_demand UNION SELECT sku_id FROM item_reorder WHERE min_stock IS NOT NULL OR low_stock_level IS NOT NULL) base '
                . 'JOIN sku s ON s.id = base.sku_id ' : 'FROM sku s ')
            // Index hints (pack G, PG12): reorder_demand is rewritten nightly, and right after it its statistics can say "one row": the
            // optimizer then read the whole table for every chunk of the refresh (EXPLAIN on a filled schema).
            . 'LEFT JOIN sku m ON m.id = s.merged_into_sku_id LEFT JOIN reorder_demand d FORCE INDEX (PRIMARY) ON d.sku_id = s.id '
            . 'LEFT JOIN item_reorder r FORCE INDEX (PRIMARY) ON r.sku_id = s.id LEFT JOIN reorder_brand rb ON rb.brand = s.brand '
            . 'LEFT JOIN supplier_item si ON si.preferred_sku_id = s.id LEFT JOIN supplier sup ON sup.id = si.supplier_id LEFT JOIN item_card ic ON ic.sku_id = s.id '
            . 'LEFT JOIN reorder_supplier rs ON rs.supplier_id = si.supplier_id'
            . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where)),
            $params,
        );
        if ($rows === []) {
            return [];
        }
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $own = $f['stock'] === 'site' ? null : (new Purchasing($this->db))->stockOf($ids);
        $stock = $own === null ? $this->siteStock($ids) : array_map(static fn (array $s): array => ['available' => $s['available'], 'date' => null, 'unreliable' => false], $own);
        // RF4: since when those that sell and have nothing left (nor on its way for the shops to sell) have had nothing; CW's own stock only.
        $outSince = $own === null ? [] : (new OutDays($this->db, $this->settings, $this->clock))->since(array_values(array_map(static fn (array $r): int => (int) $r['id'],
            array_filter($rows, static fn (array $r): bool => $r['rate'] !== null && DemandMath::toE4((string) $r['rate']) > 0
                && $own[(int) $r['id']]['available'] + $own[(int) $r['id']]['incoming'] <= 0))));
        $onOrder = $this->pos->onOrder($ids);
        $inDrafts = $this->pos->inDrafts($ids);
        // The main supplier's price in force (CW-1301; docs/decisions.md SP3), for its own pack, and that of the supplier it was last bought from for the
        // pack that came (RF3): one read of each kind for all of them.
        // On the website's stock the whole list is worked out at every view: only the rows shown ask (lastBought(); 12,000 took 2.7 s more).
        $last = $f['stock'] === 'site' ? [] : (new LastBought($this->db))->of($ids);
        $ask = [];
        foreach ($rows as $r) {
            if ($r['si_id'] !== null) {
                $ask['main:' . $r['id']] = ['supplier_id' => $r['supplier_id'], 'sku_id' => $r['id'], 'units_per_pack' => $r['units_per_pack']];
            }
        }
        foreach ($last as $id => $x) {
            $ask['last:' . $id] = LastBought::ask($id, $x);
        }
        $prices = (new SupplierPrices($this->db, $this->clock))->of($ask);
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $hasSupplier = $r['si_id'] !== null;
            $factorSource = $r['demand_factor'] !== null ? 'item' : ($r['brand_factor'] !== null ? 'brand' : 'default');
            $factorE2 = intdiv(DemandMath::toE4((string) ($r['demand_factor'] ?? $r['brand_factor'] ?? '1.00')), 100);
            $lead = $r['lead_days_override'] ?? $r['si_lead'] ?? $r['default_lead_days'] ?? $p['lead'];
            $review = $r['review_days'] ?? $p['review'];
            $safety = $r['safety_days'] ?? $r['brand_safety'] ?? $r['supplier_safety'] ?? $p['safety'];
            $safetySource = $r['safety_days'] !== null ? 'item' : ($r['brand_safety'] !== null ? 'brand' : ($r['supplier_safety'] !== null ? 'supplier' : 'default'));
            $card = ItemRules::status(['product_type' => $r['card_type'], 'liquid_ml' => $r['card_ml'], 'nicotine_mg' => $r['card_mg'],
                'single_use' => $r['card_single_use'], 'first_confirmed_at' => $r['card_first_confirmed'], 'confirmed_at' => $r['card_confirmed_at'],
                'confirmed_breaches' => $r['card_confirmed_breaches']]);
            $cardLevel = $card['level'];
            $discontinued = (int) ($r['card_discontinued'] ?? 0) === 1;
            $never = match (true) {
                $r['merged_into_sku_id'] !== null => 'merged into ' . ($r['merged_code'] ?? 'another item'),
                $r['own_shop'] !== null => (string) $r['own_shop'] . '\'s own item (its own purchases, not ours)',
                (int) ($r['do_not_reorder'] ?? 0) === 1 => 'marked "do not reorder"',
                $discontinued => 'discontinued (item card)',
                $cardLevel === 'block' => 'blocked by its item card: ' . ItemRules::labels($card['blocked']),
                default => null,
            };
            $from = $prices['main:' . $id] ?? null;
            $price = $from === null ? null : PoMath::e4($from['pack_price']);
            $rate = $r['rate'] === null ? 0 : DemandMath::toE4((string) $r['rate']);
            $a = $stock[$id]['available'] ?? 0;
            $line = ReorderMath::line([
                'rate_e4' => $rate, 'factor_e2' => $factorE2, 'lead' => (int) $lead, 'review' => (int) $review, 'safety' => (int) $safety,
                'min_stock' => $r['min_stock'] === null ? null : (int) $r['min_stock'], 'max_stock' => $r['max_stock'] === null ? null : (int) $r['max_stock'],
                'available' => $a, 'on_order' => $onOrder[$id] ?? 0, 'in_drafts' => $inDrafts[$id] ?? 0,
                'upp' => $hasSupplier ? (int) $r['units_per_pack'] : 1, 'moq' => $hasSupplier ? (int) $r['moq_packs'] : 1,
                'mult' => $hasSupplier ? (int) $r['order_multiple_packs'] : 1, 'rounding' => (string) ($r['pack_rounding'] ?? 'up'), 'never' => $never !== null,
                'pack_price_e4' => $price, 'round_to' => $p['round_to'],
            ]);
            $flags = [];
            if ($line['urgent']) {
                $flags[] = 'urgent';
            }
            if (!$hasSupplier) {
                $flags[] = 'no_supplier';
            } elseif ($r['supplier_status'] !== 'active') {
                $flags[] = 'supplier_' . $r['supplier_status'];
            }
            if ($hasSupplier && $price === null) {
                $flags[] = 'no_price';
            }
            if ($r['merged_into_sku_id'] !== null) {
                $flags[] = 'merged';
            }
            if ((int) ($r['do_not_reorder'] ?? 0) === 1) {
                $flags[] = 'do_not_reorder';
            }
            if ($r['own_shop'] !== null) {
                $flags[] = 'own_item';
            }
            if ($discontinued) {
                $flags[] = 'discontinued';
            }
            if ($card['blocked'] !== []) {
                $flags[] = 'card_blocked';
            }
            if ($card['warnings'] !== []) {
                $flags[] = 'card_warning';
            }
            if ($r['rate'] === null) {
                $flags[] = 'no_history';
            }
            if ($stock[$id]['unreliable'] ?? false) {
                $flags[] = 'site_stock_unreliable';
            }
            if (($inDrafts[$id] ?? 0) > 0) {
                $flags[] = 'in_draft'; // not pre-ticked on the screen: a second "create drafts" would order it twice (I79)
            }
            $row = $line + [
                'sku_id' => $id, 'code' => (string) $r['code'], 'name' => (string) $r['name'], 'brand' => $r['brand'],
                'supplier_item_id' => $hasSupplier ? (int) $r['si_id'] : null, 'supplier_id' => $hasSupplier ? (int) $r['supplier_id'] : null,
                'supplier' => $hasSupplier ? (string) $r['supplier_code_cw'] : null, 'supplier_name' => $r['supplier_name'], 'supplier_status' => $r['supplier_status'],
                'supplier_code' => $r['supplier_code'], 'purchase_unit' => $hasSupplier ? (string) $r['purchase_unit'] : 'each',
                'upp' => $hasSupplier ? (int) $r['units_per_pack'] : 1, 'moq' => $hasSupplier ? (int) $r['moq_packs'] : 1,
                'mult' => $hasSupplier ? (int) $r['order_multiple_packs'] : 1, 'rounding' => (string) ($r['pack_rounding'] ?? 'up'), 'round_to' => $p['round_to'],
                'pack_price' => $from['pack_price'] ?? null,
                'price_from' => $from === null ? null : ['source' => $from['source'], 'on' => $from['on'], 'ref' => $from['ref'], 'was' => $from['was']],
                'rate_e4' => $rate, 'rate_raw_30_e4' => $r['rate_raw_30'] === null ? 0 : DemandMath::toE4((string) $r['rate_raw_30']),
                'factor_e2' => $factorE2, 'factor_source' => $factorSource, 'lead' => (int) $lead, 'review' => (int) $review, 'safety' => (int) $safety,
                'safety_source' => $safetySource, 'low_stock_level' => $r['low_stock_level'] === null ? null : (int) $r['low_stock_level'],
                'min_stock' => $r['min_stock'] === null ? null : (int) $r['min_stock'], 'max_stock' => $r['max_stock'] === null ? null : (int) $r['max_stock'],
                'available' => $a, 'on_order' => $onOrder[$id] ?? 0, 'in_drafts' => $inDrafts[$id] ?? 0, 'stock_source' => $f['stock'],
                'site_date' => $stock[$id]['date'] ?? null, 'site_unreliable' => $stock[$id]['unreliable'] ?? false, 'site_channel' => self::SITE_CHANNEL, 'never' => $never,
                'own_shop' => $r['own_shop'] === null ? null : (string) $r['own_shop'], 'no_supplier' => !$hasSupplier, 'flags' => $flags,
                'card_blocked' => $card['blocked'], 'card_warnings' => $card['warnings'], 'card_level' => $cardLevel,
                'computed_at' => $r['computed_at'], 'last_bought' => isset($last[$id]) ? LastBought::line($last[$id], $prices['last:' . $id]) : null, 'out' => $outSince[$id] ?? null,
            ];
            if (($f['buy_for'] ?? null) !== null) {
                $row = self::forDays($row, (int) $f['buy_for']); // BF2: the same figures as a stored line bought for those days
            }
            if ($f['urgent'] && !$row['urgent']) {
                continue;
            }
            if (($f['below'] ?? false) && !$row['below_safety']) {
                continue;
            }
            if ($f['show'] === 'need' && $row['packs'] === 0 && !($f['below'] ?? false)) {
                continue;
            }
            $out[] = $row;
        }
        usort($out, ReorderMath::compare(...));
        if ($withExplain) {
            $out = $this->explain($out);
        }
        return $out;
    }

    /**
     * Adds who each line was last bought from (`last_bought`, RF3) to lines worked out on the website's stock (lines() leaves it out there); lines on CW's
     * own stock have it.
     *
     * @param list<array<string, mixed>> $lines
     * @return list<array<string, mixed>>
     */
    public function lastBought(array $lines): array
    {
        $of = (new LastBought($this->db))->priced(array_map(static fn (array $l): int => (int) $l['sku_id'], array_filter($lines, static fn (array $l): bool => $l['stock_source'] === 'site')),
            new SupplierPrices($this->db, $this->clock));
        return array_map(static fn (array $l): array => isset($of[(int) $l['sku_id']]) ? ['last_bought' => $of[(int) $l['sku_id']]] + $l : $l, $lines);
    }

    /**
     * Adds `explain` (the "Why" text) and `demand_detail` (the facts it is made of) to each line: reads the demand detail of those
     * items only.
     *
     * @param list<array<string, mixed>> $lines
     * @return list<array<string, mixed>>
     */
    public function explain(array $lines): array
    {
        $p = $this->params();
        $ids = array_map(static fn (array $l): int => (int) $l['sku_id'], $lines);
        $demand = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ($this->db->all('SELECT sku_id, rate_short, rate_long, CAST(detail AS CHAR) AS detail FROM reorder_demand WHERE sku_id IN ('
                . implode(', ', array_fill(0, count($chunk), '?')) . ')', $chunk) as $d) {
                $demand[(int) $d['sku_id']] = $d;
            }
        }
        foreach ($lines as &$l) {
            $d = $demand[(int) $l['sku_id']] ?? null;
            $detail = $d === null ? [] : (array) json_decode((string) $d['detail'], true);
            $listings = [];
            foreach ((array) ($detail['listings'] ?? []) as $x) {
                $u = (int) $x['u'];
                $listings[] = ['channel' => (string) $x['channel'], 'rate_e4' => $u * DemandMath::toE4((string) $x['rate']), 'method' => (string) $x['method'],
                    'valid_short' => (int) $x['valid_short'], 'valid_long' => (int) $x['valid_long'], 'excluded' => (array) $x['excluded'],
                    'excluded_short' => (array) $x['excluded_short'], 'anomalies' => (array) $x['anomalies'], 'cap' => $x['cap'], 'capped' => (int) $x['capped'],
                    'r_short_e4' => $x['r_short'] === null ? null : $u * DemandMath::toE4((string) $x['r_short']),
                    'r_long_e4' => $x['r_long'] === null ? null : $u * DemandMath::toE4((string) $x['r_long'])];
            }
            // The demand facts the "Why" is made of: Explain's text here (the CSV, "Show the maths"), and the screens' own sentences
            // (Ui\ReorderWhy) from the same facts.
            $l['demand_detail'] = [
                'rate_short_e4' => $d === null || $d['rate_short'] === null ? null : DemandMath::toE4((string) $d['rate_short']),
                'rate_long_e4' => $d === null || $d['rate_long'] === null ? null : DemandMath::toE4((string) $d['rate_long']),
                'weight_e6' => $p['weight_e6'], 'short_window' => $p['short_window'], 'long_window' => $p['long_window'], 'min_long' => $p['min_long'],
                'listings' => $listings,
            ];
            $l['explain'] = Explain::text($l['demand_detail'] + $l);
        }
        unset($l);
        return $lines;
    }

    /**
     * The sales data the demand uses, and the demand's age, for the list's header, Home's "Sales data is N days old" and Sales history:
     * channels (code, from, to, stale, days_ago, own, silent, silent_since), computed_at, demand_stale (an import finished after the demand was
     * computed), failed (the UK day the latest demand build failed, when it failed after the last good one), own (the record's lines, PG9),
     * own_waiting (no store covered yet, but stores are named for CW's own record: the list says so, never "ask for a load").
     *
     * CW-1211 (docs/decisions.md PG21, PG26): the coverage is the LAST GOOD demand build's (reorder_job `demand`: its result's `coverage`, or
     * an older result's `channels`, the imported days only), what the stored demand was worked out from; before any good build, the coverage
     * the next build would have (DemandBuilder::channels()). One line per store: `to` the newest day used (a named store's last eligible own
     * day, D5), `stale` when it is more than reorder.stale_history_days ago or the store is silent (D2), `own` when its days come from CW's
     * own record. One read of the job row, none of the record or the reservations once a build ran (D12).
     *
     * @return array{channels: list<array{code: string, from: string, to: string, stale: bool, days_ago: int, own: bool, silent: bool, silent_since: ?string}>,
     *   computed_at: ?string, demand_stale: bool, stale_days: int, failed: ?string, own: list<array{code: string, from: string, to: ?string}>, own_waiting: bool}
     */
    public function header(): array
    {
        $p = $this->params();
        $today = DemandMath::day(($this->clock)()->setTimezone(new \DateTimeZone('Europe/London'))->format('Y-m-d'));
        $job = $this->db->one("SELECT ok_at, finished_at, error, CAST(result AS CHAR) AS result FROM reorder_job WHERE job = 'demand'");
        $coverage = null;
        if ($job !== null && $job['ok_at'] !== null) {
            $res = json_decode((string) $job['result'], true);
            if (is_array($res) && is_array($res['coverage'] ?? null)) {
                $coverage = $res['coverage'];
            } elseif (is_array($res) && is_array($res['channels'] ?? null)) { // a build before CW-1211: the imported days only
                $coverage = array_map(static fn (array $c): array => ['from' => (string) $c['from'], 'to' => (string) $c['to'], 'own' => false, 'own_from' => null,
                    'silent' => false, 'silent_since' => null], $res['channels']);
            }
        }
        $coverage ??= DemandBuilder::coverage((new DemandBuilder($this->db, $this->settings, $this->clock))->channels());
        ksort($coverage, SORT_STRING);
        $failed = $job !== null && $job['error'] !== null && $job['finished_at'] !== null && ($job['ok_at'] === null || (string) $job['finished_at'] > (string) $job['ok_at'])
            ? Clock::fromDb((string) $job['finished_at'])->setTimezone(new \DateTimeZone('Europe/London'))->format('Y-m-d') : null;
        $channels = [];
        $own = [];
        foreach ($coverage as $code => $c) {
            $code = (string) $code;
            $to = DemandMath::day((string) $c['to']);
            $from = DemandMath::day((string) $c['from']);
            $silent = ($c['silent'] ?? false) === true;
            if ($to >= $from || $silent) {
                $ago = $today - $to;
                $channels[] = ['code' => $code, 'from' => (string) $c['from'], 'to' => (string) $c['to'], 'stale' => $ago > $p['stale_days'] || $silent, 'days_ago' => $ago,
                    'own' => ($c['own'] ?? false) === true, 'silent' => $silent, 'silent_since' => isset($c['silent_since']) ? (string) $c['silent_since'] : null];
            }
            if (($c['own'] ?? false) === true && isset($c['own_from'])) {
                $own[] = ['code' => $code, 'from' => (string) $c['own_from'], 'to' => $to >= DemandMath::day((string) $c['own_from']) ? (string) $c['to'] : null];
            }
        }
        $lastImport = $this->db->value("SELECT MAX(finished_at) FROM sales_import_batch WHERE status = 'loaded'");
        $lastImport = $lastImport === null ? null : (string) $lastImport;
        $computed = $this->db->value('SELECT MAX(computed_at) FROM reorder_demand');
        $computed = $computed === null ? null : (string) $computed;
        $waiting = $channels === [] && ReorderSettings::engine($this->settings)['own_stores'] !== [];
        return ['channels' => $channels, 'computed_at' => $computed, 'demand_stale' => $lastImport !== null && ($computed === null || $computed < $lastImport),
            'stale_days' => $p['stale_days'], 'failed' => $failed, 'own' => $own, 'own_waiting' => $waiting];
    }

    /** @return list<string> the brands of the items on the list (the brand filter) */
    public function brands(): array
    {
        return array_map('strval', $this->db->column('SELECT DISTINCT s.brand FROM reorder_demand d JOIN sku s ON s.id = d.sku_id WHERE s.brand IS NOT NULL ORDER BY s.brand'));
    }

    /** @return list<array{id: int, code: string, name: string, status: string}> the suppliers preferred for at least one item (the supplier filter) */
    public function suppliers(): array
    {
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'code' => (string) $r['code'], 'name' => (string) $r['name'], 'status' => (string) $r['status']],
            $this->db->all('SELECT DISTINCT sup.id, sup.code, sup.name, sup.status FROM supplier_item si JOIN supplier sup ON sup.id = si.supplier_id '
                . 'WHERE si.preferred_sku_id IS NOT NULL ORDER BY sup.name, sup.id'));
    }

    /**
     * The site's own stock of items (stock=site): Σ over their vapeandgo mapped listings of u × the listing's usable stock on
     * the latest snapshot, and the snapshot date. Usable (review finding, I78): an unsellable listing counts 0 (its figure is
     * not stock the site can sell), a sellable one max(0, stock). `unreliable` when a sellable listing is in the site's
     * In-Stock mode (sold whatever its quantity: the figure is not kept, best sellers go far below 0) or below 0: the line is
     * flagged and the Why says so. Items without a snapshot row: 0, no date.
     *
     * @param list<int> $ids
     * @return array<int, array{available: int, date: ?string, unreliable: bool}>
     */
    public function siteStock(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = ['available' => 0, 'date' => null, 'unreliable' => false];
        }
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ($this->db->all('SELECT l.sku_id, SUM(l.units_per_item * IF(x.sellable = 1, GREATEST(x.stock, 0), 0)) AS stock, MAX(x.snapshot_date) AS d, '
                . "MAX(x.sellable = 1 AND (x.stock_mode = 'In-Stock' OR x.stock < 0)) AS unreliable FROM channel_listing l "
                . 'JOIN channel c ON c.id = l.channel_id JOIN listing_stock_latest x ON x.channel_id = l.channel_id AND x.external_variant_id = l.external_variant_id '
                . "WHERE c.code = ? AND l.status = 'mapped' AND l.sku_id IN (" . implode(', ', array_fill(0, count($chunk), '?')) . ') GROUP BY l.sku_id',
                [self::SITE_CHANNEL, ...$chunk]) as $r) {
                $out[(int) $r['sku_id']] = ['available' => (int) $r['stock'], 'date' => $r['d'] === null ? null : (string) $r['d'],
                    'unreliable' => (int) $r['unreliable'] === 1];
            }
        }
        return $out;
    }

    /** A rate in central units a day (e4) times φ (e6 overall: d) as the list prints it. */
    public static function perDay(int $dE6): string
    {
        return Explain::rate(DemandMath::halfUpDiv($dE6, 100));
    }

    /** Cover now in days (e1) as the list prints it: '12.5', '∞' when there is no demand. */
    public static function cover(?int $e1): string
    {
        if ($e1 === null) {
            return '∞';
        }
        return ($e1 < 0 ? '-' : '') . intdiv(abs($e1), 10) . '.' . (abs($e1) % 10);
    }

    /** A value (e4 GBP) in pounds and pence, half up ('1,234.56'). */
    public static function money(?int $e4): string
    {
        if ($e4 === null) {
            return '';
        }
        $e2 = DemandMath::halfUpDiv($e4, 100);
        return ($e2 < 0 ? '-' : '') . number_format(intdiv(abs($e2), 100)) . '.' . str_pad((string) (abs($e2) % 100), 2, '0', STR_PAD_LEFT);
    }

    /** A value (e4 GBP) as a CSV number with 2 places, half up ('1234.56'). */
    public static function amount(?int $e4): ?string
    {
        return $e4 === null ? null : PoMath::fromE2(DemandMath::halfUpDiv($e4, 100));
    }
}
