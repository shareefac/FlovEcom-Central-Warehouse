<?php

declare(strict_types=1);

namespace CW\Reorder;

use CW\Clock;
use CW\CwException;
use CW\Db;
use CW\Settings;

/**
 * CW's own record of each store's sales (pack G; docs/decisions.md PG1, PG2): folds the stock ledger into reorder_sales_day, one UK
 * day at a time, so the demand build and the screens never read the ledger.
 *
 * A day's sales of a store's variant = Σ over the day's ledger rows on the `allocated` bucket of a sale (commit +u), a cancellation
 * (cancel -u) and an uncancellation (uncancel +u), in the variant's own units (÷ the units per sale the unit was sold with), joined
 * through the sold unit (reservation_unit, its primary key) to its order (an opening order, placed before the store connected, is
 * left out: the imported history has it) and to the variant (channel_listing, its primary key). The day is the UK date of the ledger
 * row (its created_at in Europe/London): a cancellation lands on the day it happened. A sale of a variant that was not linked moved no
 * stock, so it has no ledger row and is not in the record (the import counts it as unlinked too).
 *
 *  run()       the days due, oldest first, at most reorder.fold_days_per_run: every UK day from the first (the UK date of the earliest
 *              store connect moment, connects(), at most DemandBuilder::READ_DAYS back) to yesterday that was never folded, and each
 *              of the last reorder.fold_refold_days days once more on a later UK day (a late write lands). One build at a time:
 *              GET_LOCK('cw_reorder_fold:<schema>', 0), busy -> 409 fold_running.
 *  foldDay()   one UK day, read in ledger-id ranges (the day's first id from ix_stock_ledger_created, then the primary key in steps of
 *              ID_CHUNK), written in ONE short transaction: the day's rows set to 0, then the new figures upserted (never deleted).
 *  connects()  CW-1211 (docs/decisions.md PG18): each store's connect moment: its T0 (channel_opening.t0_at) when it recorded one, else
 *              its first order in CW (its first reservation, OrderSnapshots::firstReservation's rule); a store with neither has not
 *              connected.
 *  starts()    the stores whose sales the demand takes from this record (reorder.own_sales_stores): channel id => the first whole UK
 *              day after the store's connect moment.
 *  foldStock() CW-1211 (PG25, D1): the UK days due of CW's own stock: per warehouse a store sells from, the items whose END-OF-DAY available
 *              (on_hand + incoming - allocated - held) was 0 or below (reorder_stock_day), from reorder.own_stock_from; worked out backwards
 *              from the balances now, in ONE read snapshot, by the ledger rows after each day's end (id ranges, as foldDay()). CW-1279 (B2;
 *              Codex #23; docs/decisions.md BWS7): on a day the websites showed the bond at its end (bond.shown_on_shops' history), the
 *              figure of the warehouse here (MAIN) is MAIN's PLUS the bond's, both signed (MAIN -3 and the bond 3 = 0: sold out), under
 *              MAIN's key (so DemandBuilder reads it as before); a day before the switch is MAIN's alone, as it always was.
 *
 * CW-1211 (PG27, PG28, D4, D7): a day is folded with rule RULE: each (store, variant, day) also keeps `central`, its units in warehouse
 * units as sold (each unit's own units per sale), and a sale whose ORDER is older than its store's record (the order placed, else paid,
 * else first seen by CW before the first whole UK day after the store connected: sale_order.placed_at / paid_at, else the reservation's
 * created_at) is left out of the record: the imported history (by order day) or the connect day holds it, so a late commit never crosses
 * the boundary. Days folded with an older rule are folded again (due()).
 *
 * Reads the ledger only by its primary key and its created_at index, the reservations only by their store index; takes no stock lock.
 */
final class SalesFold
{
    public const LOCK_PREFIX = 'cw_reorder_fold:';
    /** Ledger ids read per query. */
    public const ID_CHUNK = 20_000;
    /** Ledger ids read before a day's first id and after its last (rows inserted in the same microsecond in another order). */
    public const ID_SLACK = 1_000;
    public const SALE_TYPES = ['commit', 'cancel', 'uncancel'];
    public const INSERT_CHUNK = 500;
    public const TZ = 'Europe/London';
    /** The fold's rule (reorder_fold_day.fold_rule): 1 = 0037; 2 = CW-1211 (warehouse units as sold, the order-day boundary). */
    public const RULE = 2;
    /** CW-1211 (D2): how far back a store's last sale is looked for (a store with none in these days is silent since before them). */
    public const LOOK_DAYS = 14;

    private readonly Settings $settings;
    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /** @param (\Closure(): \DateTimeImmutable)|null $clock */
    public function __construct(private readonly Db $db, ?Settings $settings = null, ?\Closure $clock = null)
    {
        $this->settings = $settings ?? new Settings($db);
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => Clock::now();
    }

    /** Today in the UK as a day number. */
    public function today(): int
    {
        return DemandMath::day(($this->clock)()->setTimezone(new \DateTimeZone(self::TZ))->format('Y-m-d'));
    }

    /**
     * Folds the days due (class docblock).
     *
     * @return array{days: list<array{date: string, rows: int, variants: int, units: int}>, first: ?string, last: ?string, more: bool,
     *   stock: array<string, mixed>, ms: int}
     */
    public function run(): array
    {
        $t0 = hrtime(true);
        $lock = self::LOCK_PREFIX . (string) $this->db->value('SELECT DATABASE()');
        if ((int) $this->db->value('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) {
            throw new CwException('fold_running', 'CW\'s own sales record is being folded right now: try again in a minute', 409);
        }
        try {
            $e = ReorderSettings::engine($this->settings);
            $due = $this->due($e['refold_days']);
            $todo = array_slice($due, 0, $e['fold_days_per_run']);
            $days = [];
            foreach ($todo as $day) {
                $days[] = $this->foldDay(DemandMath::date($day));
            }
            // CW-1211 (PG25): the stock days due, once the sales days are (a run that still has sales days left leaves the stock to the next)
            $stock = count($due) > count($todo) ? ['days' => [], 'balances' => 0, 'rows' => 0, 'ms' => 0] : $this->foldStock($this->stockDue($e['refold_days']));
            $first = $this->firstDay();
            $last = $this->lastDay();
            return ['days' => $days, 'first' => $first === null ? null : DemandMath::date($first), 'last' => $last === null ? null : DemandMath::date($last),
                'more' => count($due) > count($todo), 'stock' => $stock, 'ms' => intdiv(hrtime(true) - $t0, 1_000_000)];
        } finally {
            $this->db->value('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    /**
     * The UK days due, oldest first: never folded, folded with an older rule (RULE, CW-1211), or among the last $refold days and last folded
     * on an earlier UK day.
     *
     * @return list<int>
     */
    public function due(int $refold): array
    {
        $first = $this->firstDay();
        $yesterday = $this->today() - 1;
        if ($first === null || $first > $yesterday) {
            return [];
        }
        $done = [];
        foreach ($this->db->all('SELECT fold_date, folded_at, fold_rule FROM reorder_fold_day WHERE fold_date >= ?', [DemandMath::date($first)]) as $r) {
            $done[DemandMath::day((string) $r['fold_date'])] = (int) $r['fold_rule'] < self::RULE ? -1 : self::ukDay((string) $r['folded_at']);
        }
        return self::dueDays($first, $yesterday, $this->today(), $refold, $done);
    }

    /**
     * The days of [$first, $yesterday] not done (absent or -1), or among the last $refold days and done on a UK day before $today.
     *
     * @param array<int, int> $done day => the UK day it was last done (-1: to do again)
     * @return list<int>
     */
    private static function dueDays(int $first, int $yesterday, int $today, int $refold, array $done): array
    {
        $out = [];
        for ($d = $first; $d <= $yesterday; $d++) {
            if (!isset($done[$d]) || $done[$d] < 0 || ($d > $yesterday - $refold && $done[$d] < $today)) {
                $out[] = $d;
            }
        }
        return $out;
    }

    /**
     * CW-1211 (PG25): the UK days of CW's own stock due, oldest first: from the later of the record's first day and reorder.own_stock_from to
     * yesterday, never worked out, or among the last $refold days and worked out on an earlier UK day. None while the setting is not set, or
     * while no store is named (round 2, G8).
     *
     * @return list<int>
     */
    public function stockDue(int $refold): array
    {
        $e = ReorderSettings::engine($this->settings);
        $from = $e['stock_from'];
        $first = $this->firstDay();
        $yesterday = $this->today() - 1;
        // CW-1211 round 2 (G8): no store named for CW's own record: the demand needs no stock day (the undo's forced refresh never waits on it)
        if ($from === null || $first === null || $e['own_stores'] === []) {
            return [];
        }
        $first = max($first, $from);
        if ($first > $yesterday) {
            return [];
        }
        $done = [];
        foreach ($this->db->all('SELECT stock_date, folded_at FROM reorder_stock_fold WHERE stock_date >= ?', [DemandMath::date($first)]) as $r) {
            $done[DemandMath::day((string) $r['stock_date'])] = self::ukDay((string) $r['folded_at']);
        }
        return self::dueDays($first, $yesterday, $this->today(), $refold, $done);
    }

    /**
     * CW-1211 round 2 (G3, PG32): whether the demand may be worked out from the record: for the stores named that have connected, every UK day
     * from the record's first to its newest folded day is folded with this RULE, and (when reorder.own_stock_from is set) every one of those
     * days from it has its stock worked out. Null: complete (or nothing named and connected: the import alone needs no fold); else why not, for
     * fold_behind. The refold of the last days (a late cancellation) is not waited for: those days are already complete. $cutoff (cutoff(),
     * final review C1): the newest folded day to check to, as the build read it once (null: read it now).
     *
     * @param array{0: ?int, 1: ?int}|null $cutoff
     */
    public function incomplete(?array $cutoff = null): ?string
    {
        if ($this->starts() === []) {
            return null;
        }
        $first = $this->firstDay();
        // final review (C1, PG38): a build checks against the cutoff it read once (cutoff()) and covers the record up to it
        $last = $cutoff === null ? $this->lastDay() : $cutoff[0];
        if ($first === null || $last === null || $last < $first) {
            return null; // nothing folded yet: the record is not used (DemandBuilder::channels)
        }
        $done = (int) $this->db->value('SELECT COUNT(*) FROM reorder_fold_day WHERE fold_date BETWEEN ? AND ? AND fold_rule >= ?',
            [DemandMath::date($first), DemandMath::date($last), self::RULE]);
        if ($done < $last - $first + 1) {
            return 'sales';
        }
        $from = ReorderSettings::engine($this->settings)['stock_from'];
        if ($from !== null && max($first, $from) <= $last) {
            $sf = max($first, $from);
            $stock = (int) $this->db->value('SELECT COUNT(*) FROM reorder_stock_fold WHERE stock_date BETWEEN ? AND ?', [DemandMath::date($sf), DemandMath::date($last)]);
            if ($stock < $last - $sf + 1) {
                return 'stock';
            }
        }
        return null;
    }

    /** @var array<int, true>|null the UK days whose stock was worked out, read once per instance (round 2, G10: once a build) */
    private ?array $stockDates = null;

    /** @return array<int, true> every UK day whose stock was worked out (read once per instance) */
    public function stockDates(): array
    {
        if ($this->stockDates === null) {
            $this->stockDates = [];
            foreach ($this->db->column('SELECT stock_date FROM reorder_stock_fold') as $d) {
                $this->stockDates[DemandMath::day((string) $d)] = true;
            }
        }
        return $this->stockDates;
    }

    /**
     * CW-1211 final review (C1, PG38): the record's newest folded day and newest stock day in ONE read (one statement: one snapshot). A build
     * checks the folds against them and covers the record up to them, so a day the fold commits while the build runs (its sales first, its
     * stock in the same run's later step) is never used half done.
     *
     * Final review C3: with no store named (the undo's import-only refresh) the stock days are not read (null), so nothing of the release's
     * stock tables is needed then.
     *
     * @return array{0: ?int, 1: ?int} [newest folded day, newest stock day] (null: none)
     */
    public function cutoff(): array
    {
        if (ReorderSettings::engine($this->settings)['own_stores'] === []) {
            return [$this->lastDay(), null];
        }
        $r = (array) $this->db->one('SELECT (SELECT MAX(fold_date) FROM reorder_fold_day) AS s, (SELECT MAX(stock_date) FROM reorder_stock_fold) AS k');
        return [($r['s'] ?? null) === null ? null : DemandMath::day((string) $r['s']), ($r['k'] ?? null) === null ? null : DemandMath::day((string) $r['k'])];
    }

    /** The newest UK day whose stock was worked out (null: none). */
    public function lastStockDay(): ?int
    {
        $d = $this->db->value('SELECT MAX(stock_date) FROM reorder_stock_fold');
        return $d === null ? null : DemandMath::day((string) $d);
    }

    /**
     * The first UK day of the record: the UK date of the earliest store connect moment (connects(): a store without a T0 counts from its
     * first order in CW, CW-1211), at most DemandBuilder::READ_DAYS back. Null: no store has connected.
     */
    public function firstDay(): ?int
    {
        $days = array_map(static fn (array $c): int => self::ukDay($c['at']), $this->connects());
        if ($days === []) {
            return null;
        }
        return max(min($days), $this->today() - DemandBuilder::READ_DAYS);
    }

    /**
     * CW-1211 (docs/decisions.md PG18): each store's connect moment, the moment from which every one of its sales reaches CW's ledger:
     *   t0           its T0 (channel_opening.t0_at: the moment it entered shadow, its earlier paid orders sent as opening orders, PG1), when it
     *                recorded one (Vape and Go);
     *   first_order  else its first order in CW: the created_at of its first reservation (OrderSnapshots::firstReservation's rule, the
     *                boundary of the profit backfill, PR148: a reservation is never deleted and its created_at is its insert time, so the
     *                moment never moves). Electrofag, Vape Big and the orders_only shops never sent opening orders, and channel_opening is
     *                the opening-orders protocol's row (R1): it is never written here.
     * A store with neither has not connected (absent). $ids: only those stores (null: every store). One read of the T0s, one read of the
     * first reservations of the stores without one (ix_reservation_store_placed: the store's index entries only).
     *
     * @param list<int>|null $ids
     * @return array<int, array{at: string, how: 't0'|'first_order'}> channel id => the moment (UTC, DB format), in channel id order
     */
    public function connects(?array $ids = null): array
    {
        if ($ids === []) {
            return [];
        }
        $where = $ids === null ? '' : ' WHERE c.id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')';
        $out = [];
        $without = [];
        foreach ($this->db->all('SELECT c.id, o.t0_at FROM channel c LEFT JOIN channel_opening o ON o.channel_id = c.id' . $where . ' ORDER BY c.id', $ids ?? []) as $r) {
            if ($r['t0_at'] !== null) {
                $out[(int) $r['id']] = ['at' => (string) $r['t0_at'], 'how' => 't0'];
            } else {
                $without[] = (int) $r['id'];
            }
        }
        if ($without !== []) {
            foreach ($this->db->all('SELECT channel_id, MIN(created_at) AS first_at FROM reservation WHERE channel_id IN (' . implode(', ', array_fill(0, count($without), '?'))
                . ') GROUP BY channel_id', $without) as $r) {
                $out[(int) $r['channel_id']] = ['at' => (string) $r['first_at'], 'how' => 'first_order'];
            }
        }
        ksort($out);
        return $out;
    }

    /** The UK day number of a UTC DB time. */
    private static function ukDay(string $at): int
    {
        return DemandMath::day(Clock::fromDb($at)->setTimezone(new \DateTimeZone(self::TZ))->format('Y-m-d'));
    }

    /** The newest UK day folded (null: none). */
    public function lastDay(): ?int
    {
        $d = $this->db->value('SELECT MAX(fold_date) FROM reorder_fold_day');
        return $d === null ? null : DemandMath::day((string) $d);
    }

    /**
     * The stores whose sales the demand takes from this record: channel id => {code, from (the first whole UK day after the store's
     * connect moment, connects()), how (t0 | first_order)}. Only the stores named in reorder.own_sales_stores that have connected, in
     * channel id order. The connect day itself is never the record's: the store was connected for part of it, and a shop that sends its
     * orders of before at once (Hayati on 2 Dec, Elux on 6 Dec 2026) puts them all on that day.
     *
     * @return array<int, array{code: string, from: int, how: string}>
     */
    public function starts(): array
    {
        $codes = ReorderSettings::engine($this->settings)['own_stores'];
        if ($codes === []) {
            return [];
        }
        $named = [];
        foreach ($this->db->all('SELECT id, code FROM channel WHERE code IN (' . implode(', ', array_fill(0, count($codes), '?')) . ') ORDER BY id', $codes) as $r) {
            $named[(int) $r['id']] = (string) $r['code'];
        }
        $out = [];
        foreach ($this->connects(array_keys($named)) as $id => $c) {
            $out[$id] = ['code' => $named[$id], 'from' => self::ukDay($c['at']) + 1, 'how' => $c['how']];
        }
        return $out;
    }

    /**
     * The UTC bounds [from, to) of a UK day.
     *
     * @return array{0: string, 1: string}
     */
    public static function bounds(int $day): array
    {
        $tz = new \DateTimeZone(self::TZ);
        $from = new \DateTimeImmutable(DemandMath::date($day) . ' 00:00:00', $tz);
        $to = new \DateTimeImmutable(DemandMath::date($day + 1) . ' 00:00:00', $tz);
        return [Clock::db($from), Clock::db($to)];
    }

    /**
     * Folds one UK day (class docblock).
     *
     * @return array{date: string, rows: int, variants: int, units: int}
     */
    public function foldDay(string $ymd): array
    {
        $t0 = hrtime(true);
        $day = DemandMath::day($ymd);
        [$from, $to] = self::bounds($day);
        $lo = $this->db->value('SELECT id FROM stock_ledger WHERE created_at >= ? ORDER BY created_at, id LIMIT 1', [$from]);
        $units = [];
        $central = [];
        $rows = 0;
        $range = [null, null];
        if ($lo !== null) {
            $hi = $this->db->value('SELECT id FROM stock_ledger WHERE created_at >= ? ORDER BY created_at, id LIMIT 1', [$to])
                ?? $this->db->value('SELECT MAX(id) FROM stock_ledger');
            $lo = max(1, (int) $lo - self::ID_SLACK);
            $hi = (int) $hi + self::ID_SLACK;
            $range = [$lo, $hi];
            $in = implode(', ', array_fill(0, count(self::SALE_TYPES), '?'));
            // CW-1211 (D4, PG27): each connected store's boundary, the UK midnight that starts its record; a sale of an order placed (else
            // paid, else first seen by CW) before it is the import's or the connect day's, never the record's (a late commit does not cross).
            $case = '';
            $caseParams = [];
            foreach ($this->boundaries() as $channelId => $b) {
                $case .= ' WHEN ? THEN CAST(? AS DATETIME(6))';
                array_push($caseParams, $channelId, $b['at']);
            }
            $case = $case === '' ? 'NULL' : 'CASE l.channel_id' . $case . ' ELSE NULL END';
            // CW-1211 round 2 (G1): the id ranges, then every row of the day outside them (an index-only read: never skipped)
            $parts = [];
            for ($a = $lo; $a <= $hi; $a += self::ID_CHUNK) {
                $parts[] = ['l.id BETWEEN ? AND ?', [$a, min($hi, $a + self::ID_CHUNK - 1)]];
            }
            foreach (array_chunk($this->outside($from, $to, $lo, $hi), 1000) as $ids) {
                $parts[] = ['l.id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')', $ids];
            }
            foreach ($parts as [$idCond, $idParams]) {
                foreach ($this->db->all(
                    'SELECT x.channel_id, x.external_variant_id, x.u, SUM(x.qty) AS central, COUNT(*) AS n FROM (SELECT l.channel_id, cl.external_variant_id, '
                    . "ru.units_per_item AS u, l.qty_delta AS qty, {$case} AS boundary, COALESCE(so.placed_at, so.paid_at, r.created_at) AS ordered FROM stock_ledger l "
                    . 'JOIN reservation_unit ru ON ru.channel_id = l.channel_id AND ru.unit_id = l.unit_id JOIN reservation r ON r.id = ru.reservation_id '
                    . 'JOIN channel_listing cl ON cl.id = ru.listing_id JOIN channel ch ON ch.id = l.channel_id '
                    // an orders_only shop's commits are refs W<order>.<n>; its order snapshot is <order> (round 2: the D4 boundary for Hayati and Elux)
                    . "LEFT JOIN sale_order so ON so.channel_id = r.channel_id AND so.order_ref = IF(ch.kind = 'orders_only', SUBSTRING(SUBSTRING_INDEX(r.order_ref, '.', 1), 2), r.order_ref) "
                    . "WHERE {$idCond} AND l.created_at >= ? AND l.created_at < ? AND l.bucket = 'allocated' AND l.movement_type IN ({$in}) "
                    . "AND r.origin <> 'opening') x WHERE x.boundary IS NULL OR x.ordered >= x.boundary GROUP BY x.channel_id, x.external_variant_id, x.u",
                    [...$caseParams, ...$idParams, $from, $to, ...self::SALE_TYPES],
                ) as $r) {
                    $k = (int) $r['channel_id'] . "\0" . (string) $r['external_variant_id'];
                    $units[$k] = ($units[$k] ?? 0) + intdiv((int) $r['central'], max(1, (int) $r['u']));
                    $central[$k] = ($central[$k] ?? 0) + (int) $r['central'];
                    $rows += (int) $r['n'];
                }
            }
        }
        ksort($units, SORT_STRING); // written in primary-key order (store, variant)
        $total = array_sum($units);
        $now = Clock::db(($this->clock)());
        $ms = intdiv(hrtime(true) - $t0, 1_000_000);
        $this->db->transaction(function (Db $db) use ($ymd, $units, $central, $now, $rows, $range, $total, $ms): void {
            // The day's rows by their date index (EXPLAIN on a filled schema chose the whole primary key without the hint, PG12).
            $db->exec('UPDATE reorder_sales_day FORCE INDEX (ix_reorder_sales_day_date) SET units = 0, central = 0, folded_at = ? WHERE sale_date = ? '
                . 'AND (units <> 0 OR central <> 0)', [$now, $ymd]);
            foreach (array_chunk($units, self::INSERT_CHUNK, true) as $chunk) {
                $params = [];
                foreach ($chunk as $k => $u) {
                    [$channel, $variant] = explode("\0", (string) $k, 2);
                    array_push($params, (int) $channel, $variant, $ymd, $u, $central[$k] ?? 0, $now);
                }
                $db->exec('INSERT INTO reorder_sales_day (channel_id, external_variant_id, sale_date, units, central, folded_at) VALUES '
                    . implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, ?)'))
                    . ' AS new ON DUPLICATE KEY UPDATE units = new.units, central = new.central, folded_at = new.folded_at', $params);
            }
            $db->exec('INSERT INTO reorder_fold_day (fold_date, folded_at, times, ledger_from, ledger_to, rows_read, variants, units, ms, fold_rule) '
                . 'VALUES (?, ?, 1, ?, ?, ?, ?, ?, ?, ?) AS new ON DUPLICATE KEY UPDATE folded_at = new.folded_at, times = reorder_fold_day.times + 1, '
                . 'ledger_from = new.ledger_from, ledger_to = new.ledger_to, rows_read = new.rows_read, variants = new.variants, units = new.units, ms = new.ms, '
                . 'fold_rule = new.fold_rule',
                [$ymd, $now, $range[0], $range[1], $rows, count($units), $total, $ms, self::RULE]);
        });
        return ['date' => $ymd, 'rows' => $rows, 'variants' => count($units), 'units' => $total];
    }

    /**
     * CW-1211 (D4, PG27): each connected store's record boundary: channel id => {day: the first whole UK day after its connect moment, at: that
     * day's UK midnight as a UTC DB time}.
     *
     * @return array<int, array{day: int, at: string}>
     */
    public function boundaries(): array
    {
        $out = [];
        foreach ($this->connects() as $id => $c) {
            $day = self::ukDay($c['at']) + 1;
            $out[$id] = ['day' => $day, 'at' => self::bounds($day)[0]];
        }
        return $out;
    }

    /**
     * CW-1211 (D1, PG25): works out the UK days $days of CW's own stock (stockDue()). In ONE read snapshot (REPEATABLE READ, read only: the
     * balances and the ledger agree): the balances of every warehouse a store sells from (channel_warehouse is_sellable), then, newest day
     * first, the ledger rows after each day's end (each row read once: the stretch up to the end of the next day worked out, the newest up to
     * now): end-of-day available = available now - the change after the day's end. Then each day in its own short write: its rows' oos set to
     * 0, the items below the largest pack a store selling from the warehouse sells written (oos 1, their figure: round 2, G4), the day
     * recorded. An item a store lists with no balance row in the warehouse is at 0 there; any other item without one is not written.
     *
     * @param list<int> $days
     * @return array{days: list<array{date: string, oos: int}>, balances: int, rows: int, ms: int}
     */
    public function foldStock(array $days): array
    {
        $t0 = hrtime(true);
        if ($days === []) {
            return ['days' => [], 'balances' => 0, 'rows' => 0, 'ms' => 0];
        }
        if ($this->db->inTransaction()) {
            throw new \LogicException('the stock days are worked out in their own read snapshot, never inside a transaction');
        }
        sort($days);
        $avail = [];
        $pack = [];
        $byDay = [];
        $read = [];
        $this->db->pdo()->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->db->pdo()->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        try {
            $warehouses = array_map('intval', $this->db->column('SELECT DISTINCT warehouse_id FROM channel_warehouse WHERE is_sellable = 1 ORDER BY warehouse_id'));
            if ($warehouses !== []) {
                // CW-1279 (BWS7): the bond's figure, kept beside MAIN's, when the websites ever showed it (read in the same snapshot)
                [$here, $bond, $shown] = $this->shownHistory($warehouses);
                $bondAvail = [];
                if ($shown !== []) {
                    foreach ($this->db->all('SELECT sku_id, on_hand + incoming - allocated - held AS a FROM stock_balance WHERE warehouse_id = ?', [$bond]) as $r) {
                        $bondAvail[(int) $r['sku_id']] = (int) $r['a'];
                    }
                }
                $win = implode(', ', array_fill(0, count($warehouses), '?'));
                foreach ($this->db->all("SELECT warehouse_id, sku_id, on_hand + incoming - allocated - held AS a FROM stock_balance WHERE warehouse_id IN ({$win})", $warehouses) as $r) {
                    $avail[(int) $r['warehouse_id'] . ':' . (int) $r['sku_id']] = (int) $r['a'];
                }
                // Round 2 (G4): per warehouse and item, the largest pack a store selling from it sells (a row is kept while the figure is below
                // it, so each store's line can say whether ANY of its listings could sell a full pack); an item a store lists with no balance
                // row in the warehouse is at 0 there.
                foreach ($this->db->all("SELECT cw.warehouse_id, l.sku_id, MAX(l.units_per_item) AS u FROM channel_listing l JOIN channel_warehouse cw "
                    . "ON cw.channel_id = l.channel_id AND cw.is_sellable = 1 WHERE l.status = 'mapped' AND l.sku_id IS NOT NULL GROUP BY cw.warehouse_id, l.sku_id") as $r) {
                    $k = (int) $r['warehouse_id'] . ':' . (int) $r['sku_id'];
                    $pack[$k] = max(1, (int) $r['u']);
                    $avail[$k] ??= 0;
                }
                $max = (int) ($this->db->value('SELECT MAX(id) FROM stock_ledger') ?? 0);
                $upper = null; // the UTC end of the stretch read last (null: now)
                foreach (array_reverse($days) as $day) {
                    $end = self::bounds($day)[1];
                    $sum = $this->ledgerChange($shown === [] ? $warehouses : [...$warehouses, $bond], $end, $upper, $max);
                    $read[$day] = $sum['rows'];
                    foreach ($sum['change'] as $k => $d) {
                        if ($shown !== [] && str_starts_with($k, $bond . ':')) {
                            $sku = (int) substr($k, strlen($bond . ':'));
                            $bondAvail[$sku] = ($bondAvail[$sku] ?? 0) - $d;
                            continue;
                        }
                        $avail[$k] = ($avail[$k] ?? 0) - $d;
                    }
                    $on = $shown !== [] && self::shownAt($shown, $end);
                    $oos = [];
                    foreach ($avail as $k => $a) {
                        if ($on && str_starts_with($k, $here . ':')) {
                            $a += $bondAvail[(int) substr($k, strlen($here . ':'))] ?? 0;
                        }
                        if ($a < ($pack[$k] ?? 1)) {
                            $oos[$k] = $a;
                        }
                    }
                    $byDay[$day] = $oos;
                    $upper = $end;
                }
            }
            $this->db->pdo()->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->pdo()->exec('ROLLBACK');
            throw $e;
        }
        $now = Clock::db(($this->clock)());
        $out = [];
        foreach ($days as $day) {
            $oos = $byDay[$day] ?? [];
            ksort($oos, SORT_STRING);
            $ymd = DemandMath::date($day);
            $ms = intdiv(hrtime(true) - $t0, 1_000_000);
            $balances = count($avail);
            $rowsRead = $read[$day] ?? 0;
            $this->db->transaction(function (Db $db) use ($ymd, $oos, $now, $balances, $rowsRead, $ms): void {
                $db->exec('UPDATE reorder_stock_day FORCE INDEX (ix_reorder_stock_day_date) SET oos = 0, folded_at = ? WHERE stock_date = ? AND oos = 1', [$now, $ymd]);
                foreach (array_chunk($oos, self::INSERT_CHUNK, true) as $chunk) {
                    $params = [];
                    foreach ($chunk as $k => $a) {
                        [$w, $sku] = array_map('intval', explode(':', (string) $k, 2));
                        array_push($params, $w, $sku, $ymd, $a, $now);
                    }
                    $db->exec('INSERT INTO reorder_stock_day (warehouse_id, sku_id, stock_date, oos, available, folded_at) VALUES '
                        . implode(', ', array_fill(0, count($chunk), '(?, ?, ?, 1, ?, ?)'))
                        . ' AS new ON DUPLICATE KEY UPDATE oos = 1, available = new.available, folded_at = new.folded_at', $params);
                }
                $db->exec('INSERT INTO reorder_stock_fold (stock_date, folded_at, times, balances, oos_rows, rows_read, ms) VALUES (?, ?, 1, ?, ?, ?, ?) '
                    . 'AS new ON DUPLICATE KEY UPDATE folded_at = new.folded_at, times = reorder_stock_fold.times + 1, balances = new.balances, '
                    . 'oos_rows = new.oos_rows, rows_read = new.rows_read, ms = new.ms',
                    [$ymd, $now, $balances, count($oos), $rowsRead, $ms]);
            });
            $out[] = ['date' => $ymd, 'oos' => count($oos)];
        }
        return ['days' => $out, 'balances' => count($avail), 'rows' => array_sum($read), 'ms' => intdiv(hrtime(true) - $t0, 1_000_000)];
    }

    /**
     * CW-1279 (BWS7): [the id of the warehouse here (MAIN), the bond's id, the history of bond.shown_on_shops: list of [at (UTC DB time), on],
     * oldest first] - the history empty (nothing to add on any day) when there is no bond, MAIN is no store's warehouse, or the switch was never
     * on. Read in the caller's snapshot.
     *
     * @param list<int> $warehouses the stores' sellable warehouses
     * @return array{0: int, 1: int, 2: list<array{0: string, 1: bool}>}
     */
    private function shownHistory(array $warehouses): array
    {
        $bond = (int) ($this->db->value("SELECT id FROM warehouse WHERE kind = 'bond'") ?? 0);
        $here = (int) ($this->db->value('SELECT id FROM warehouse WHERE code = ?', [\CW\Bond\BondGuard::HERE]) ?? 0);
        if ($bond === 0 || !in_array($here, $warehouses, true)) {
            return [$here, $bond, []];
        }
        $out = [];
        $ever = false;
        foreach ($this->db->all("SELECT CAST(state AS CHAR) AS state, created_at FROM config_change WHERE subject_type = 'setting' AND subject_key = ? "
            . 'ORDER BY created_at, version', [\CW\Bond\BondSwitch::SETTING]) as $r) {
            $state = json_decode((string) $r['state'], true);
            $on = is_array($state) && is_string($state['value'] ?? null) && json_decode($state['value'], true) === 'on';
            $out[] = [(string) $r['created_at'], $on];
            $ever = $ever || $on;
        }
        return [$here, $bond, $ever ? $out : []];
    }

    /** CW-1279 (BWS7): whether the websites showed the bond at $at (a UTC DB time): the switch's newest change before it (none: off). @param list<array{0: string, 1: bool}> $history */
    private static function shownAt(array $history, string $at): bool
    {
        $on = false;
        foreach ($history as [$when, $value]) {
            if ($when >= $at) {
                break;
            }
            $on = $value;
        }
        return $on;
    }

    /**
     * The change of the available figure ("warehouse:item" => +on_hand +incoming -allocated -held) of the ledger rows of $warehouses created
     * in [$from, $to) ($to null: up to the newest id $max), read in id ranges as foldDay() reads a day.
     *
     * @param list<int> $warehouses
     * @return array{change: array<string, int>, rows: int}
     */
    private function ledgerChange(array $warehouses, string $from, ?string $to, int $max): array
    {
        $change = [];
        $rows = 0;
        $lo = $this->db->value('SELECT id FROM stock_ledger WHERE created_at >= ? ORDER BY created_at, id LIMIT 1', [$from]);
        if ($lo === null) {
            return ['change' => [], 'rows' => 0];
        }
        $hi = $to === null ? $max : (int) ($this->db->value('SELECT id FROM stock_ledger WHERE created_at >= ? ORDER BY created_at, id LIMIT 1', [$to]) ?? $max);
        $lo = max(1, (int) $lo - self::ID_SLACK);
        $hi = min($max, $hi + self::ID_SLACK);
        $win = implode(', ', array_fill(0, count($warehouses), '?'));
        // CW-1211 round 2 (G1): the id ranges, then every row of the stretch outside them (an index-only read: never skipped)
        $parts = [];
        for ($a = $lo; $a <= $hi; $a += self::ID_CHUNK) {
            $parts[] = ['id BETWEEN ? AND ?', [$a, min($hi, $a + self::ID_CHUNK - 1)]];
        }
        foreach (array_chunk(array_values(array_filter($this->outside($from, $to, $lo, $hi), static fn (int $id): bool => $id <= $max)), 1000) as $ids) {
            $parts[] = ['id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')', $ids];
        }
        foreach ($parts as [$idCond, $idParams]) {
            foreach ($this->db->all(
                "SELECT warehouse_id, sku_id, SUM(IF(bucket IN ('on_hand', 'incoming'), qty_delta, -qty_delta)) AS d, COUNT(*) AS n FROM stock_ledger "
                . "WHERE {$idCond} AND created_at >= ?" . ($to === null ? '' : ' AND created_at < ?') . " AND warehouse_id IN ({$win}) GROUP BY warehouse_id, sku_id",
                [...$idParams, $from, ...($to === null ? [] : [$to]), ...$warehouses],
            ) as $r) {
                $k = (int) $r['warehouse_id'] . ':' . (int) $r['sku_id'];
                $change[$k] = ($change[$k] ?? 0) + (int) $r['d'];
                $rows += (int) $r['n'];
            }
        }
        return ['change' => $change, 'rows' => $rows];
    }

    /**
     * CW-1211 round 2 (G1, PG32): the ids of the ledger rows created in [$from, $to) ($to null: from $from on) that lie outside [$lo, $hi], read
     * through the created_at index alone. stock_ledger.created_at is the row's insert time (Stock never sets it), so time and id run together
     * but for rows of one long statement or of inserts at the same moment; production, 11 Dec: none of the last 400,000 rows more than 60 s
     * behind the row before. Such a row is read and counted, never skipped; a row cannot arrive later with an older time (insert-time stamps),
     * so no folded day is invalidated by one.
     *
     * @return list<int>
     */
    private function outside(string $from, ?string $to, int $lo, int $hi): array
    {
        return array_map('intval', $this->db->column('SELECT id FROM stock_ledger FORCE INDEX (ix_stock_ledger_created) WHERE created_at >= ?'
            . ($to === null ? '' : ' AND created_at < ?') . ' AND (id < ? OR id > ?)', [$from, ...($to === null ? [] : [$to]), $lo, $hi]));
    }

    /**
     * The record of some variants of one store over [$from, $to] (day numbers): variant => day => units (> 0; a day below 0 reads as
     * nothing sold). $central (CW-1211, D7): the warehouse units as sold (`central`) instead of the variant's own units.
     *
     * @param list<string> $variants
     * @return array<string, array<int, int>>
     */
    public function history(int $channelId, array $variants, int $from, int $to, bool $central = false): array
    {
        $out = [];
        if ($variants === [] || $from > $to) {
            return $out;
        }
        $col = $central ? 'central' : 'units';
        foreach (array_chunk($variants, DemandBuilder::CHUNK) as $chunk) {
            foreach ($this->db->all("SELECT external_variant_id, sale_date, {$col} AS q FROM reorder_sales_day FORCE INDEX (PRIMARY) WHERE channel_id = ? AND external_variant_id IN ("
                . implode(', ', array_fill(0, count($chunk), '?')) . ") AND sale_date BETWEEN ? AND ? AND {$col} > 0",
                [$channelId, ...$chunk, DemandMath::date($from), DemandMath::date($to)]) as $r) {
                $out[(string) $r['external_variant_id']][DemandMath::day((string) $r['sale_date'])] = (int) $r['q'];
            }
        }
        return $out;
    }

    /**
     * CW-1211 round 2 (G6): the record of some variants of one store over [$from, $to], both measures: variant => day => [units (the variant's
     * own units), central (warehouse units as sold)], each at least 0, on the days with either above 0. Final review C4: a day of a pack mix
     * (a ten-pack sold, an earlier single cancelled: own units 0, warehouse units 9) keeps its warehouse units, the demand's measure (D7).
     *
     * @param list<string> $variants
     * @return array<string, array<int, array{0: int, 1: int}>>
     */
    public function historyBoth(int $channelId, array $variants, int $from, int $to): array
    {
        $out = [];
        if ($variants === [] || $from > $to) {
            return $out;
        }
        foreach (array_chunk($variants, DemandBuilder::CHUNK) as $chunk) {
            foreach ($this->db->all('SELECT external_variant_id, sale_date, units, central FROM reorder_sales_day FORCE INDEX (PRIMARY) WHERE channel_id = ? AND external_variant_id IN ('
                . implode(', ', array_fill(0, count($chunk), '?')) . ') AND sale_date BETWEEN ? AND ? AND (units > 0 OR central > 0)',
                [$channelId, ...$chunk, DemandMath::date($from), DemandMath::date($to)]) as $r) {
                $out[(string) $r['external_variant_id']][DemandMath::day((string) $r['sale_date'])] = [max(0, (int) $r['units']), max(0, (int) $r['central'])];
            }
        }
        return $out;
    }

    /**
     * CW-1211 round 2 (G2, PG33): the UK days in [$from, $to] on which a store's record holds a sale in total (all its items, units above 0):
     * day => true. A named store's other days are no data, never days without a sale (no real day of any store has been 0 since it connected).
     *
     * @return array<int, true>
     */
    public function saleDays(int $channelId, int $from, int $to): array
    {
        $out = [];
        if ($from > $to) {
            return $out;
        }
        foreach ($this->db->column('SELECT sale_date FROM reorder_sales_day WHERE channel_id = ? AND sale_date BETWEEN ? AND ? GROUP BY sale_date HAVING SUM(units) > 0',
            [$channelId, DemandMath::date($from), DemandMath::date($to)]) as $d) {
            $out[DemandMath::day((string) $d)] = true;
        }
        return $out;
    }

    /**
     * CW-1211 (D2, PG24): each store's newest UK day with a sale in its record within the last LOOK_DAYS days to $last (one read of those days'
     * rows by the date index): channel id => day. A store absent sold nothing in those days. Final review C5: a day with a sale IN TOTAL (all
     * its items, units above 0), as saleDays(): a sale and a cancellation that come to 0 is no sale, there as here.
     *
     * @return array<int, int>
     */
    public function lastSales(int $last): array
    {
        $out = [];
        foreach ($this->db->all('SELECT channel_id, MAX(sale_date) AS d FROM (SELECT channel_id, sale_date FROM reorder_sales_day FORCE INDEX (ix_reorder_sales_day_date) '
            . 'WHERE sale_date BETWEEN ? AND ? GROUP BY channel_id, sale_date HAVING SUM(units) > 0) t GROUP BY channel_id',
            [DemandMath::date($last - self::LOOK_DAYS + 1), DemandMath::date($last)]) as $r) {
            $out[(int) $r['channel_id']] = DemandMath::day((string) $r['d']);
        }
        return $out;
    }

    /**
     * CW-1211 (D1, PG25; round 2, G4, G10): the UK days in [$from, $to] whose stock was worked out (the demand's snapshot days of CW's own
     * stock), and each item's end-of-day available summed over $warehouses (a store's sellable warehouses) on the days it was below the
     * largest pack in EVERY one of them: [days => day => true, low => sku => day => summed figure]. A warehouse with no row for the item that
     * day had at least its largest pack, so the item is not low there. The caller says sold out when the figure is below the smallest pack of
     * the line's listings (a single at 0 or below; a pack of 5 with 2 left).
     *
     * @param list<int> $warehouses
     * @param list<int> $skus
     * @return array{days: array<int, true>, low: array<int, array<int, int>>}
     */
    public function stockDays(array $warehouses, array $skus, int $from, int $to): array
    {
        $low = [];
        if ($from > $to) {
            return ['days' => [], 'low' => []];
        }
        $days = array_filter($this->stockDates(), static fn (int $d): bool => $d >= $from && $d <= $to, ARRAY_FILTER_USE_KEY);
        if ($days === [] || $warehouses === [] || $skus === []) {
            return ['days' => $days, 'low' => []];
        }
        $win = implode(', ', array_fill(0, count($warehouses), '?'));
        foreach (array_chunk($skus, DemandBuilder::CHUNK) as $chunk) {
            foreach ($this->db->all("SELECT sku_id, stock_date, SUM(available) AS a FROM reorder_stock_day FORCE INDEX (PRIMARY) WHERE warehouse_id IN ({$win}) AND sku_id IN ("
                . implode(', ', array_fill(0, count($chunk), '?')) . ') AND stock_date BETWEEN ? AND ? AND oos = 1 GROUP BY sku_id, stock_date HAVING COUNT(*) = ?',
                [...$warehouses, ...$chunk, DemandMath::date($from), DemandMath::date($to), count($warehouses)]) as $r) {
                $low[(int) $r['sku_id']][DemandMath::day((string) $r['stock_date'])] = (int) $r['a'];
            }
        }
        return ['days' => $days, 'low' => $low];
    }
}
