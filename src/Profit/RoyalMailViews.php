<?php

declare(strict_types=1);

namespace CW\Profit;

use CW\Clock;
use CW\Db;

/**
 * The read side of a Royal Mail (pooled) bill on Profit > Delivery bills (docs/decisions.md DL69). Reads only:
 *  - where its money went: per destination (on orders per shop, a shop's "not on an order" with the day lines apart, a party with no shop
 *    such as Hayati Vapes, before CW start, held per reason), adding up to its net;
 *  - the tie-out per service day and product of its flat rows: the day's labels, the units billed by every live bill, the labels priced, the
 *    day's line ("N labels not charged" or "N billed, no label found") and whether the day is open (waiting for the next bill: the account's
 *    next bill not stored yet and the day less than OPEN_DAYS old) or closed, "needs a look" only on a closed day LOOK_PCT and LOOK_LABELS apart;
 *  - its Special Delivery manifests (labels, billed, by weight or the average);
 *  - its "needs a look" list (DL86 3-7, RoyalMailLook): red when a day or a manifest is billed more than its labels by more than the setting;
 *  - its rows as printed (the reference in its known form only);
 *  - the accounts' labels: covered up to which day, the last report import, the days waiting, how many labels CW holds (DL84).
 */
final class RoyalMailViews
{
    /** A day stays open this many days after it (or until the account's next bill is stored). */
    public const OPEN_DAYS = 14;
    /** A closed day needs a look when its labels and units billed are more than this percent apart ... */
    public const LOOK_PCT = 5;
    /** ... and more than this many labels. */
    public const LOOK_LABELS = 10;

    public function __construct(private readonly Db $db, private readonly ?\Closure $clock = null)
    {
    }

    /**
     * One pooled bill's page.
     *
     * @return array<string, mixed>|null
     */
    public function bill(int $id): ?array
    {
        $b = $this->db->one('SELECT i.*, c.name AS shop, u.display_name AS uploaded_name, e.display_name AS ended_name FROM carrier_invoice i '
            . 'JOIN channel c ON c.id = i.channel_id LEFT JOIN staff_user u ON u.id = i.uploaded_by LEFT JOIN staff_user e ON e.id = i.ended_by WHERE i.id = ?', [$id]);
        if ($b === null) {
            return null;
        }
        $account = $this->db->one('SELECT id, state FROM carrier_account WHERE carrier = ? AND account_no = ?', [(string) $b['carrier'], (string) $b['account']]);
        $live = $b['status'] === 'live';
        // where its money went (its live allocations; a bill that no longer counts: what it had, ended with it)
        $where = [];
        foreach ($this->db->all('SELECT a.dest, a.kind, a.channel_id, a.party_id, a.held_reason, COUNT(*) AS n, SUM(a.pence) AS p, c.name AS shop, pt.name AS party '
            . 'FROM carrier_allocation a LEFT JOIN channel c ON c.id = a.channel_id LEFT JOIN delivery_party pt ON pt.id = a.party_id WHERE a.invoice_id = ? '
            . ($live ? 'AND a.ended_at IS NULL ' : 'AND a.ended_at >= (SELECT x.ended_at FROM carrier_invoice x WHERE x.id = a.invoice_id) ')
            . 'GROUP BY a.dest, a.kind, a.channel_id, a.party_id, a.held_reason, c.name, pt.name ORDER BY a.dest, c.name, pt.name, a.held_reason', [$id]) as $r) {
            $group = match ((string) $r['dest']) {
                'order' => 'order',
                'shop' => $r['kind'] === 'day_line' ? 'day_line' : 'shop',
                default => (string) $r['dest'],
            };
            $k = $group . '|' . ($r['channel_id'] ?? '') . '|' . ($r['party_id'] ?? '') . '|' . ($r['held_reason'] ?? '');
            $where[$k] ??= ['group' => $group, 'name' => (string) ($r['shop'] ?? $r['party'] ?? ''), 'reason' => $r['held_reason'], 'n' => 0, 'pence' => 0];
            $where[$k]['n'] += (int) $r['n'];
            $where[$k]['pence'] += (int) $r['p'];
        }
        $order = ['order' => 1, 'shop' => 2, 'day_line' => 3, 'party' => 4, 'before_start' => 5, 'held' => 6];
        uasort($where, static fn (array $a, array $b): int => [$order[$a['group']] ?? 9, $a['name'], (string) $a['reason']] <=> [$order[$b['group']] ?? 9, $b['name'],
            (string) $b['reason']]);
        $sum = array_sum(array_column($where, 'pence'));
        $totals = array_fill_keys(array_keys($order), 0);
        foreach ($where as $w) {
            $totals[$w['group']] += $w['pence'];
        }
        $rows = $this->db->all('SELECT row_no, service_date, product_code, qty, net_pence, gross_pence, vat_code, ref_kind, ref_no, sales_order FROM carrier_bill_row '
            . 'WHERE invoice_id = ? ORDER BY row_no', [$id]);
        $rowsNet = array_sum(array_map(static fn (array $r): int => (int) $r['net_pence'], $rows));
        // what to look at on its days (DL86): a live bill's (a bill no longer in the profit has none)
        $lookP2g = 0;
        $look = $live && $account !== null ? RoyalMailLook::forBill($this->db, $id, $lookP2g) : [];
        $red = [];
        foreach ($look as $i) {
            if ($i['kind'] === 'billed_more') {
                $red[$i['day'] . '|' . $i['product']] = true;
            }
        }
        $days = $account === null ? [] : $this->days((int) $account['id'], $b, $rows);
        foreach ($days as $k => $d) {
            $days[$k]['red'] = isset($red[$d['day'] . '|' . $d['product']]);
        }
        return [
            'bill' => $b,
            'where' => array_values($where),
            'totals' => $totals,
            'adds_up' => $sum === (int) $b['net_pence'] && $rowsNet === (int) $b['net_pence'] && count($rows) === (int) $b['line_count'],
            'days' => $days,
            'look' => $look,
            // the CW parcels its list leaves out as sent through Parcel2Go (their price on their order: CW-1246)
            'look_p2g' => $lookP2g,
            // the days whose money waits, each with why (DL84: a day moves money only when a report covers it and its labels tie)
            'waiting' => $live ? $this->db->all("SELECT day, held_reason AS reason, COUNT(*) AS n, SUM(pence) AS pence FROM carrier_allocation WHERE invoice_id = ? "
                . "AND ended_at IS NULL AND how = 'waiting' GROUP BY day, held_reason ORDER BY day, held_reason", [$id]) : [],
            'manifests' => $this->manifests($id),
            'rows' => $rows,
            'not_stored' => $b['status'] === 'undone' && $b['ended_actor'] === RoyalMailBills::NOT_STORED,
            'replaced' => $b['supersedes_id'] === null ? null : $this->db->one('SELECT id, invoice_no, uploaded_at FROM carrier_invoice WHERE id = ?', [(int) $b['supersedes_id']]),
            'replaced_by' => $this->db->one("SELECT id, invoice_no, uploaded_at FROM carrier_invoice WHERE supersedes_id = ? AND status <> 'loading' "
                . "AND NOT (status = 'undone' AND ended_actor = ?)", [$id, RoyalMailBills::NOT_STORED]),
        ];
    }

    /**
     * Where a checked bill's money would go (the upload screen's check, DL79), in the groups and order of its page once stored (bill()):
     * on orders per shop, a shop's "not on an order", the days' lines, a party with no shop, before CW start per shop, held per reason.
     *
     * @param array<string, int> $where RoyalMailBills::preview()['where']: "dest|shop|party|reason|day_line" => pence
     * @return list<array{group: string, name: string, reason: ?string, pence: int}>
     */
    public function checkWhere(array $where): array
    {
        $shops = [];
        // HY8: no orders_only shop ... CW-1230 (MC15): a money channel's labels go on its orders: its name is shown
        foreach ($this->db->all('SELECT id, name FROM channel WHERE ' . \CW\ChannelKind::profitSql($this->db)) as $r) {
            $shops[(int) $r['id']] = (string) $r['name'];
        }
        $parties = [];
        foreach ($this->db->all('SELECT id, name FROM delivery_party') as $r) {
            $parties[(int) $r['id']] = (string) $r['name'];
        }
        $out = [];
        foreach ($where as $k => $pence) {
            [$dest, $ch, $party, $reason, $dayLine] = array_pad(explode('|', (string) $k), 5, '');
            $group = match ($dest) {
                'order' => 'order',
                'shop' => $dayLine === 'day_line' ? 'day_line' : 'shop',
                default => $dest,
            };
            $key = $group . '|' . $ch . '|' . $party . '|' . $reason;
            $out[$key] ??= ['group' => $group, 'name' => $ch !== '' ? ($shops[(int) $ch] ?? '') : ($party !== '' ? ($parties[(int) $party] ?? '') : ''),
                'reason' => $reason === '' ? null : $reason, 'pence' => 0];
            $out[$key]['pence'] += (int) $pence;
        }
        $order = ['order' => 1, 'shop' => 2, 'day_line' => 3, 'party' => 4, 'before_start' => 5, 'held' => 6];
        uasort($out, static fn (array $a, array $b): int => [$order[$a['group']] ?? 9, $a['name'], (string) $a['reason']] <=> [$order[$b['group']] ?? 9, $b['name'],
            (string) $b['reason']]);
        return array_values($out);
    }

    /**
     * What moves on the bills already live when a checked bill is stored (DL81): by bill and service day, in checkWhere()'s groups.
     *
     * @param array<string, array{in: int, out: int}> $others RoyalMailBills::preview()['others']: "invoice|day|dest|shop|party|reason|day_line" => in, out
     * @return list<array{invoice_no: string, day: string, group: string, name: string, reason: ?string, pence: int, in: int, out: int}>
     */
    public function checkOthers(array $others): array
    {
        $out = [];
        $numbers = [];
        foreach ($others as $k => $m) {
            [$inv, $day, $rest] = array_pad(explode('|', (string) $k, 3), 3, '');
            $rest = substr($rest, 0, (int) strrpos($rest, '|')); // the sign kept apart in the key (charges and credits never cancel)
            $numbers[(int) $inv] ??= (string) ($this->db->value('SELECT invoice_no FROM carrier_invoice WHERE id = ?', [(int) $inv]) ?? $inv);
            foreach ($this->checkWhere([$rest => (int) $m['in'] - (int) $m['out']]) as $w) {
                $out[] = ['invoice_no' => $numbers[(int) $inv], 'day' => $day, 'in' => (int) $m['in'], 'out' => (int) $m['out']] + $w;
            }
        }
        usort($out, static fn (array $a, array $b): int => [$a['invoice_no'], $a['day'], $a['group'], $a['name']] <=> [$b['invoice_no'], $b['day'], $b['group'], $b['name']]);
        return $out;
    }

    /**
     * What the bill a correction replaces takes out of the profit (DL83), by day and destination, in checkWhere()'s groups.
     *
     * @param array<string, int> $gone RoyalMailBills::preview()['gone']: "day|dest|shop|party|reason|day_line|sign" => pence (charges + and credits - apart)
     * @return list<array{day: string, credit: bool, group: string, name: string, reason: ?string, pence: int}>
     */
    public function checkGone(array $gone): array
    {
        $out = [];
        foreach ($gone as $k => $pence) {
            [$day, $rest] = array_pad(explode('|', (string) $k, 2), 2, '');
            $sign = substr($rest, (int) strrpos($rest, '|') + 1);
            $rest = substr($rest, 0, (int) strrpos($rest, '|')); // charges and credits apart in the key: a line each, never netted (the Codex check r8)
            foreach ($this->checkWhere([$rest => (int) $pence]) as $w) {
                $out[] = ['day' => $day, 'credit' => $sign === '-'] + $w;
            }
        }
        return $out;
    }

    /**
     * The tie-out of the bill's flat days (service day x product): labels, units billed by every live bill, labels priced, the day's line, open
     * or closed, needs a look.
     *
     * @param array<string, mixed> $bill
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function days(int $accountId, array $bill, array $rows): array
    {
        $flat = [];
        foreach ($this->db->all("SELECT product_code, service_code FROM carrier_product WHERE carrier = ? AND kind = 'flat'", [(string) $bill['carrier']]) as $p) {
            $flat[(string) $p['product_code']] = (string) $p['service_code'];
        }
        $keys = [];
        foreach ($rows as $r) {
            if (isset($flat[(string) $r['product_code']])) {
                $keys[$r['service_date'] . '|' . $r['product_code']] = [(string) $r['service_date'], (string) $r['product_code']];
            }
        }
        ksort($keys);
        $today = (($this->clock ?? static fn (): \DateTimeImmutable => Clock::now())())->setTimezone(new \DateTimeZone('Europe/London'))->format('Y-m-d');
        $out = [];
        foreach ($keys as [$day, $product]) {
            $labels = (int) $this->db->value('SELECT COUNT(*) FROM carrier_label WHERE account_id = ? AND manifest_day = ? AND service_code = ?',
                [$accountId, $day, $flat[$product]]);
            // billed units: the charges' (quantity > 0, net > 0), the planner's rule; the money signed (the astra re-check of b581e70, F1/F11)
            $billed = $this->db->one("SELECT COALESCE(SUM(CASE WHEN r.qty > 0 AND r.net_pence > 0 THEN r.qty ELSE 0 END), 0) AS q, COALESCE(SUM(r.net_pence), 0) AS p, MAX(i.invoice_date) AS last, MIN(i.invoice_date) AS first "
                . "FROM carrier_bill_row r JOIN carrier_invoice i ON i.id = r.invoice_id AND i.status = 'live' AND i.carrier = ? AND i.account = ? "
                . 'WHERE r.service_date = ? AND r.product_code = ?', [(string) $bill['carrier'], (string) $bill['account'], $day, $product]) ?? [];
            $alloc = $this->db->one("SELECT SUM(a.kind = 'label') AS priced, SUM(a.how = 'waiting') AS waiting, COALESCE(SUM(CASE WHEN a.kind = 'label' THEN a.pence ELSE 0 END), 0) AS priced_p, "
                . "COALESCE(SUM(CASE WHEN a.kind = 'day_line' THEN a.pence ELSE 0 END), 0) AS line_p FROM carrier_allocation a JOIN carrier_bill_row r ON r.invoice_id = a.invoice_id "
                . "AND r.row_no = a.row_no JOIN carrier_invoice i ON i.id = a.invoice_id AND i.status = 'live' AND i.carrier = ? AND i.account = ? "
                . 'WHERE a.ended_at IS NULL AND r.service_date = ? AND r.product_code = ?', [(string) $bill['carrier'], (string) $bill['account'], $day, $product]) ?? [];
            $first = (string) ($billed['first'] ?? '');
            $next = $first === '' ? null : $this->db->value("SELECT 1 FROM carrier_invoice WHERE status = 'live' AND carrier = ? AND account = ? AND invoice_date > ? LIMIT 1",
                [(string) $bill['carrier'], (string) $bill['account'], $first]);
            $closed = $next !== null || DeliveryBills::daysBetween($day, $today) > self::OPEN_DAYS;
            $q = (int) ($billed['q'] ?? 0);
            // DL69's closed-day look on the labels Click & Drop has; the day's line in words by the labels priced (a label of an odd service is no
            // label of the line: DL86 4, the Codex check r11 L10), the labels when the day waits
            $look = $closed && abs($labels - $q) > self::LOOK_LABELS && abs($labels - $q) * 100 > self::LOOK_PCT * max($labels, $q);
            $diff = ((int) ($alloc['waiting'] ?? 0) > 0 ? $labels : (int) ($alloc['priced'] ?? 0)) - $q;
            $out[] = ['day' => $day, 'product' => $product, 'labels' => $labels, 'billed' => $q, 'billed_pence' => (int) ($billed['p'] ?? 0),
                'priced' => (int) ($alloc['priced'] ?? 0), 'priced_pence' => (int) ($alloc['priced_p'] ?? 0), 'line_pence' => (int) ($alloc['line_p'] ?? 0),
                'difference' => $diff, 'closed' => $closed, 'look' => $look];
        }
        return $out;
    }

    /**
     * The bill's Special Delivery manifests: rows, units, net, labels, how they were priced. A row is counted under the manifest the plan put it on
     * (its printed number, or a row naming only its sales order: the manifest of the labels its money went to), so the table shows what each
     * manifest received (the final review, F11).
     *
     * @return list<array<string, mixed>>
     */
    private function manifests(int $id): array
    {
        $by = [];
        // a row naming only its sales order: on the ONE manifest of that sales order's usable labels (of a Special Delivery service), as the
        // planner resolves it, whatever its money's destination (a credit goes to the main shop with no label: the astra re-check of b581e70, F11);
        // read from the labels, so an old bill's page shows it the same
        $acct = $this->db->value('SELECT a.id FROM carrier_account a JOIN carrier_invoice i ON i.carrier = a.carrier AND i.account = a.account_no WHERE i.id = ?', [$id]);
        foreach ($this->db->all("SELECT r.row_no, r.ref_kind, r.ref_no, r.qty, r.net_pence, (SELECT MIN(l.manifest_no) FROM carrier_label l JOIN carrier_product lp "
            . "ON lp.carrier = 'royal_mail' AND lp.service_code = l.service_code AND lp.kind = 'band' WHERE l.account_id = ? AND l.sales_order = COALESCE(r.sales_order, "
            . "CASE WHEN r.ref_kind = 'sales_order' THEN r.ref_no END) AND l.manifest_no IS NOT NULL) AS lm, (SELECT COUNT(DISTINCT l.manifest_no) FROM carrier_label l "
            . "JOIN carrier_product lp ON lp.carrier = 'royal_mail' AND lp.service_code = l.service_code AND lp.kind = 'band' WHERE l.account_id = ? AND l.sales_order = "
            . "COALESCE(r.sales_order, CASE WHEN r.ref_kind = 'sales_order' THEN r.ref_no END) AND l.manifest_no IS NOT NULL) AS lmn FROM carrier_bill_row r "
            . "JOIN carrier_product p ON p.carrier = 'royal_mail' AND p.product_code = r.product_code AND p.kind = 'band' WHERE r.invoice_id = ? ORDER BY r.row_no",
            [$acct, $acct, $id]) as $r) {
            $m = $r['ref_kind'] === 'manifest' ? (string) (int) $r['ref_no'] : ((int) $r['lmn'] === 1 ? (string) (int) $r['lm'] : null);
            if ($m === null) {
                continue; // on no single manifest: on the "needs a look" list (no label)
            }
            $by[$m] ??= ['rows' => [], 'qty' => 0, 'net' => 0];
            $by[$m]['rows'][] = (int) $r['row_no'];
            // units: the charges' only (a credit is no billed unit); the money signed (F1/F11)
            $by[$m]['qty'] += (int) $r['qty'] > 0 && (int) $r['net_pence'] > 0 ? (int) $r['qty'] : 0;
            $by[$m]['net'] += (int) $r['net_pence'];
        }
        ksort($by, SORT_NUMERIC);
        $out = [];
        foreach ($by as $m => $g) {
            $in = implode(', ', array_fill(0, count($g['rows']), '?'));
            $how = $this->db->column("SELECT DISTINCT how FROM carrier_allocation WHERE invoice_id = ? AND row_no IN ({$in}) AND ended_at IS NULL ORDER BY how", [$id, ...$g['rows']]);
            $labels = (int) $this->db->value("SELECT COUNT(DISTINCT label_id) FROM carrier_allocation WHERE invoice_id = ? AND row_no IN ({$in}) AND ended_at IS NULL "
                . 'AND label_id IS NOT NULL', [$id, ...$g['rows']]);
            $out[] = ['manifest' => (string) $m, 'rows' => count($g['rows']), 'qty' => $g['qty'], 'net' => $g['net'], 'labels' => $labels,
                'how' => implode(', ', array_map('strval', $how))];
        }
        return $out;
    }

    /**
     * The pooled accounts with their labels (DL84): how many CW holds, the latest day a report import covers, the last import (its From..To,
     * when), the days of its live bills whose money waits.
     *
     * @return list<array<string, mixed>>
     */
    public function accounts(): array
    {
        $now = ($this->clock ?? static fn (): \DateTimeImmutable => Clock::now())();
        // each account's "needs a look" of its live bills' days (DL86 7): how many, how many red
        $out = [];
        foreach ($this->accountRows() as $a) {
            $look = $a['state'] === 'active' ? RoyalMailLook::recent($this->db, (int) $a['id'], $now) : [];
            $out[] = $a + ['look' => count($look), 'red' => count(array_filter($look, static fn (array $i): bool => $i['red']))];
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function accountRows(): array
    {
        return $this->db->all("SELECT a.id, a.account_no, a.name, a.state, "
            . '(SELECT COUNT(*) FROM carrier_label l WHERE l.account_id = a.id) AS labels, (SELECT MAX(l.manifest_day) FROM carrier_label l WHERE l.account_id = a.id) AS last_day, '
            . '(SELECT MAX(c.day) FROM carrier_day_cover c WHERE c.account_id = a.id) AS covered_to, '
            . 'r.from_day AS last_from, r.to_day AS last_to, r.imported_at AS last_at, '
            . "(SELECT COUNT(DISTINCT x.day) FROM carrier_allocation x JOIN carrier_invoice i ON i.id = x.invoice_id AND i.status = 'live' AND i.carrier = a.carrier "
            . "AND i.account = a.account_no WHERE x.ended_at IS NULL AND x.how = 'waiting') AS waiting_days "
            . "FROM carrier_account a JOIN carrier c ON c.code = a.carrier AND c.family = 'pooled' "
            . 'LEFT JOIN carrier_report_import r ON r.id = (SELECT MAX(r2.id) FROM carrier_report_import r2 WHERE r2.account_id = a.id) ORDER BY a.id');
    }

    /**
     * A list's pooled bills summed by destination (their live allocations): on orders, a shop's "not on an order", in no shop's profit (a party
     * with no shop, held), before CW start.
     *
     * @param list<int> $ids
     * @return array<int, array{order: array{n: int, p: int}, shop: array{n: int, p: int}, outside: array{n: int, p: int}, before_start: array{n: int, p: int}}>
     */
    public function sums(array $ids): array
    {
        $out = [];
        if ($ids === []) {
            return $out;
        }
        // a live bill: its live allocations; a replaced or undone one: what it had when it stopped counting (its allocations ended at or after its
        // own end, however many sweeps that took); a bill loading or not stored: nothing (the Codex checks r1, r2, LOW 20)
        foreach ($this->db->all("SELECT a.invoice_id, a.dest, COUNT(*) AS n, SUM(a.pence) AS p FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id "
            . "WHERE a.invoice_id IN (" . implode(', ', array_fill(0, count($ids), '?')) . ") AND ((i.status = 'live' AND a.ended_at IS NULL) OR (i.status IN "
            . "('superseded', 'undone') AND i.ended_actor <> ? AND a.ended_at >= i.ended_at)) "
            . 'GROUP BY a.invoice_id, a.dest', [...$ids, RoyalMailBills::NOT_STORED]) as $r) {
            $id = (int) $r['invoice_id'];
            $out[$id] ??= ['order' => ['n' => 0, 'p' => 0], 'shop' => ['n' => 0, 'p' => 0], 'outside' => ['n' => 0, 'p' => 0], 'before_start' => ['n' => 0, 'p' => 0]];
            $k = match ((string) $r['dest']) {
                'order' => 'order',
                'shop' => 'shop',
                'before_start' => 'before_start',
                default => 'outside',
            };
            $out[$id][$k]['n'] += (int) $r['n'];
            $out[$id][$k]['p'] += (int) $r['p'];
        }
        return $out;
    }

    /**
     * An order's Royal Mail cost per parcel (live allocations on it): parcel ref => its pence, its bills, and what for (the label's price, a
     * wrong-weight share).
     *
     * @param list<string> $refs the order and, for a first order, its re-sends
     * @return array<string, array{pence: int, bills: list<string>, kinds: array<string, int>}>
     */
    public static function orderParcels(Db $db, int $channelId, string $ref): array
    {
        $out = [];
        foreach ($db->all("SELECT a.parcel_ref, a.kind, SUM(a.pence) AS p, i.invoice_no FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id "
            . "AND i.status = 'live' WHERE a.channel_id = ? AND a.order_ref = ? AND a.dest = 'order' AND a.ended_at IS NULL GROUP BY a.parcel_ref, a.kind, i.invoice_no "
            . 'ORDER BY a.parcel_ref, i.invoice_no, a.kind', [$channelId, $ref]) as $r) {
            $k = strtolower((string) $r['parcel_ref']);
            $out[$k] ??= ['pence' => 0, 'bills' => [], 'kinds' => []];
            $out[$k]['pence'] += (int) $r['p'];
            $out[$k]['bills'][] = (string) $r['invoice_no'];
            $out[$k]['kinds'][(string) $r['kind']] = ($out[$k]['kinds'][(string) $r['kind']] ?? 0) + (int) $r['p'];
            $out[$k]['bills'] = array_values(array_unique($out[$k]['bills']));
        }
        return $out;
    }
}
