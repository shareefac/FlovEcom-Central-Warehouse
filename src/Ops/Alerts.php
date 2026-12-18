<?php

declare(strict_types=1);

namespace CW\Ops;

use CW\Clock;
use CW\Db;
use CW\Settings;

/**
 * Everything bin/health_alert.php checks (go-live plan part 6 "Alerts to a person"; docs/decisions.md PF10), each limit a setting:
 *
 *   per store in Watching only or Live (ChannelHealth, from its newest heartbeat):
 *     stale          no heartbeat for alerts.heartbeat_late_seconds (or never)
 *     outbox_deep    more than alerts.outbox_max_depth messages waiting to reach CW
 *     outbox_old     the oldest of them older than alerts.outbox_max_age_seconds
 *     dead_letters   more than alerts.dead_letters_max messages that failed for good
 *     feed_lag       alerts.feed_lag_max_seconds or more behind CW's stock changes
 *     mode_mismatch  the store runs in another mode than CW has it in
 *   CW itself:
 *     answer_slow    CW's own answer time: alerts.answer_probes times a NEW connection and the reads of a health call (what every API
 *                    call pays first), measured on CW's server; the middle value above alerts.answer_max_ms (answer_failed: a probe
 *                    could not connect). The answer time a store sees at Place order is measured on the store (its connector log).
 *     invoice_submit_failed  (pack J) a timed supplier invoice could not be made final at its time
 *     invariants_failed / invariants_stale
 *                    the newest nightly safety check (integrity_run) found problems, or none finished for
 *                    alerts.invariants_max_age_hours. A system where no check has ever run is quiet (as Home is).
 *   per store, whatever its mode:
 *     landing_order  a WEBSITE BUG (docs/decisions.md LP9): an order the store took for a landing page, not a product, still open on
 *                    Approvals › From the stores › Website bugs. One alert per store (the newest order and how many are open), sent
 *                    again at most once per alerts.repeat_minutes while one is open, "back to normal" when all are handled.
 *   per active Royal Mail account (docs/decisions.md DL84; RoyalMailBills::health):
 *     rm_report_missing  a day of the last whole week (Monday to Sunday) covered by no Click & Drop report by the Tuesday after, 12:00 UK
 *     rm_days_waiting    a day of a live bill covered by no report, waiting more than 14 days (counted from the day; DL86 1: the only wait)
 *     rm_billed_more     a day or Special Delivery manifest billed more than its labels by more than the setting (DL86 7)
 *     rm_check_failed    an account whose checks could not be read (each account on its own: the Codex check r10 #15)
 *   per shop whose PayPal fees are switched on (docs/decisions.md PPF14; PaypalFees::health):
 *     paypal_not_read      no ok run of its PayPal account for 26 hours (or none ever)
 *     paypal_failed        its newest PayPal run failed (PayPal not read whole, an order busy, its key refused)
 *     paypal_needs_look    PayPal rows that need a look since its first fee day, with their reasons (the money in doubt not counted until looked
 *                          at; said at most once a day)
 *     paypal_not_on_order  a day of the last re-read days with more PayPal money on no CW order than profit.paypal_not_on_order_alarm
 *   per Global Payments account whose card fees are switched on (CW-1174, docs/decisions.md GPF15; GpFees::health):
 *     gp_not_run           no good run of bin/gp_fees.php for an hour (or none since it was switched on an hour ago)
 *     gp_invoice_overdue   a month's invoice not entered profit.gp_invoice_late_days (12) days after the month's end
 *     gp_double_count      an expense of a Global Payments supplier that may be an invoice entered on Profit > Card fees
 *     gp_invoice_outside   a live invoice whose month is outside the account's days now: it counts nowhere and waits (H5)
 *   per Parcel2Go account switched on (CW-1160, docs/decisions.md PGL9; Parcel2Go::health):
 *     p2g_not_read         no good run of bin/p2g_pull.php for an hour (or none since it was switched on an hour ago)
 *     p2g_failed           its newest run failed (Parcel2Go not read, its key refused)
 *     p2g_gap              a full recent list of only new labels (some may be missing) and no export read since
 *     p2g_waiting          paid labels without a price for longer than delivery.p2g_price_wait_hours
 *   the delivery estimate, while it is on or in preview (CW-1197, docs/decisions.md DE11; DeliveryEstimates::health):
 *     est_bill_missing     an account's bills skip a week (a later bill after a gap of more than delivery.est_bill_gap_days): the week is named
 *     est_note_missing     no nightly note (bin/delivery_estimates.php --snapshot) for 26 hours, or the notes' table missing
 *     est_refresh_late     the every-minute refresh (bin/delivery_estimates.php --refresh) has not run for 15 minutes, or its time is still to come
 *     est_cache_missing    the kept rows' table or the must-match revision's row missing or not readable by the app login (pages draw no estimate)
 *     est_listed           the last note's parcels billed not on their order or with their bill replaced or undone above delivery.est_alert_listed
 *     est_unread_old       an unread account's parcels (Q3) estimated for more than 90 days
 *   the bonded warehouse, while there is one (CW-1279, docs/decisions.md BWS8; Bond\ReleaseList::health):
 *     bond_release_waiting  a paid order here waiting longer than bond.release_alert_hours for stock to be taken out of the bond
 *   "Claude reads uploads", only while it is switched on (CW-1182, docs/decisions.md AI17; DocumentReader::health):
 *     ai_waiting         a document waiting more than 10 minutes to be read (the reader, bin/ai_read.php, is not running or is stuck)
 *     ai_reader_failed   the reader's last run failed (an error, or it never ended), until a run ends well
 *
 * Read only. The probe is injectable (tests).
 */
final class Alerts
{
    /** @var \Closure(): float one answer-time probe, in milliseconds (throws when CW cannot be reached) */
    private readonly \Closure $probe;

    /** @param (\Closure(): float)|null $probe */
    public function __construct(private readonly Db $db, ?\Closure $probe = null)
    {
        $this->probe = $probe ?? function (): float {
            $t = hrtime(true);
            $c = Db::connect($this->db->settings);
            $c->value("SELECT mode FROM channel WHERE mode <> 'off' LIMIT 1");
            $c->value('SELECT MAX(seq) FROM stock_change');
            return (hrtime(true) - $t) / 1_000_000;
        };
    }

    /**
     * Every problem now: key (alert_state's), kind, channel code/name/id (null for CW's own), mode, detail (the log line's words), data
     * (the numbers the alert's words take).
     *
     * @return list<array{key: string, kind: string, channel: ?string, channel_id: ?int, name: ?string, mode: ?string, detail: string, data: array<string, int|string|null>}>
     */
    public function problems(Settings $s, ?int $staleAfterSec = null): array
    {
        $limits = [
            'outbox_depth' => self::int($s, 'alerts.outbox_max_depth', 500),
            'outbox_age' => self::int($s, 'alerts.outbox_max_age_seconds', 300),
            'dead_letters' => self::int($s, 'alerts.dead_letters_max', 0),
            'feed_lag' => self::int($s, 'alerts.feed_lag_max_seconds', 60),
        ];
        $stale = $staleAfterSec ?? self::int($s, 'alerts.heartbeat_late_seconds', ChannelHealth::STALE_AFTER_SEC);
        $out = [];
        foreach ((new ChannelHealth($this->db))->problems(null, $stale, $limits) as $p) {
            $out[] = ['key' => $p['problem'] . ':' . $p['channel'], 'kind' => $p['problem'], 'channel' => $p['channel'], 'channel_id' => $p['channel_id'],
                'name' => $p['name'], 'mode' => $p['mode'], 'detail' => $p['detail'], 'data' => $p['data']];
        }
        foreach ([$this->answerTime($s), $this->nightlyCheck($s), $this->invoiceSubmits()] as $p) {
            if ($p !== null) {
                $out[] = $p + ['channel' => null, 'channel_id' => null, 'name' => null, 'mode' => null];
            }
        }
        foreach ($this->landingOrders() as $p) {
            $out[] = $p;
        }
        // Royal Mail delivery cost (DL84 8, DL86): a week with no Click & Drop report by Tuesday 12:00, a bill's days waiting more than 14 days, billed
        // more than the labels above the setting, an account not checked
        foreach (\CW\Profit\RoyalMailBills::health($this->db, Clock::now()) as $p) {
            $out[] = $p + ['channel' => null, 'channel_id' => null, 'name' => null, 'mode' => null];
        }
        // PayPal's fees (0080, docs/decisions.md PPF14): per shop switched on, not read for 26 hours, rows not understood, money on no order
        foreach (\CW\Profit\PaypalFees::health($this->db, Clock::now()) as $p) {
            $out[] = $p;
        }
        // Global Payments' card fees (0084, docs/decisions.md GPF15): per account switched on, the job not run for an hour, a month's invoice not
        // entered 12 days after its end, an expense that may be an entered invoice
        foreach (\CW\Profit\GpFees::health($this->db, Clock::now()) as $p) {
            $out[] = $p;
        }
        // Parcel2Go (0085, docs/decisions.md PGL9): per account switched on, not read well for an hour, its last read failed, labels may be missing,
        // paid labels without a price for longer than delivery.p2g_price_wait_hours
        foreach (\CW\Profit\Parcel2Go::health($this->db, Clock::now()) as $p) {
            $out[] = $p;
        }
        // The delivery estimate (0087, docs/decisions.md DE11): while it is on or in preview, a missing bill week, no nightly note for 26 hours, too
        // many parcels billed not on their order or with their bill replaced, an unread account's parcels older than 90 days
        foreach (\CW\Profit\DeliveryEstimates::health($this->db, Clock::now()) as $p) {
            $out[] = $p + ['channel' => null, 'channel_id' => null, 'name' => null, 'mode' => null];
        }
        // Claude reads the upload (AI17): a document waiting too long, the reader's last run failed; quiet while reading is switched off
        foreach (\CW\Ai\DocumentReader::health($this->db, Clock::now()) as $p) {
            $out[] = $p + ['channel' => null, 'channel_id' => null, 'name' => null, 'mode' => null];
        }
        // CW-1279 (BWS8): paid orders waiting longer than bond.release_alert_hours for a take-out from the bond; quiet while there is no bond
        foreach (\CW\Bond\ReleaseList::health($this->db, Clock::now()) as $p) {
            $out[] = $p;
        }
        return $out;
    }

    /** @return array{key: string, kind: string, detail: string, data: array<string, int|string|null>}|null */
    private function answerTime(Settings $s): ?array
    {
        $n = max(1, self::int($s, 'alerts.answer_probes', 3));
        $max = self::int($s, 'alerts.answer_max_ms', 1500);
        $ms = [];
        try {
            for ($i = 0; $i < $n; $i++) {
                $ms[] = (float) ($this->probe)();
            }
        } catch (\Throwable $e) {
            return ['key' => 'answer_failed', 'kind' => 'answer_failed', 'detail' => 'a probe could not reach the database: ' . Cli::describe($e), 'data' => []];
        }
        sort($ms);
        $middle = (int) round($ms[intdiv(count($ms), 2)]);
        if ($middle <= $max) {
            return null;
        }
        return ['key' => 'answer_slow', 'kind' => 'answer_slow', 'detail' => sprintf('CW answered in %d ms (the middle of %d probes; limit %d ms)', $middle, $n, $max),
            'data' => ['ms' => $middle, 'probes' => $n, 'limit' => $max]];
    }

    /** @return array{key: string, kind: string, detail: string, data: array<string, int|string|null>}|null */
    private function nightlyCheck(Settings $s): ?array
    {
        $last = (new IntegrityRuns($this->db))->latest();
        if ($last === null) {
            return null;
        }
        if (!$last['ok']) {
            return ['key' => 'invariants_failed', 'kind' => 'invariants_failed', 'detail' => sprintf('the nightly check of %s found %d problems',
                Clock::iso($last['finished_at']), $last['problems']), 'data' => ['problems' => $last['problems']]];
        }
        $max = self::int($s, 'alerts.invariants_max_age_hours', IntegrityRuns::STALE_HOURS);
        if ($last['hours'] >= $max) {
            return ['key' => 'invariants_stale', 'kind' => 'invariants_stale', 'detail' => sprintf('no nightly check finished for %d hours (limit %d)', $last['hours'], $max),
                'data' => ['hours' => $last['hours'], 'limit' => $max]];
        }
        return null;
    }

    /**
     * Pack J (docs/decisions.md PJ11): timed supplier invoices whose posting failed (listed on Purchasing > Invoices > Timed; not tried
     * again until a person sets the time again).
     *
     * @return array{key: string, kind: string, detail: string, data: array<string, int|string|null>}|null
     */
    private function invoiceSubmits(): ?array
    {
        $failed = \CW\Arrivals\InvoiceSchedule::failed($this->db);
        if ($failed === []) {
            return null;
        }
        $refs = implode(', ', array_map(static fn (array $f): string => (string) ($f['external_ref'] ?? ('#' . $f['id'])), array_slice($failed, 0, 5)));
        return ['key' => 'invoice_submit_failed', 'kind' => 'invoice_submit_failed', 'detail' => sprintf('%d timed supplier invoices could not be made final (%s)',
            count($failed), $refs), 'data' => ['count' => count($failed), 'invoices' => $refs]];
    }

    /**
     * The website bugs still open, one problem per store (LP9). A schema before 0050 has none.
     *
     * @return list<array<string, mixed>>
     */
    private function landingOrders(): array
    {
        if ($this->db->value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'landing_order'") === null) {
            return [];
        }
        $out = [];
        foreach ((new \CW\Queues\LandingOrders($this->db))->openByStore() as $r) {
            $out[] = ['key' => 'landing_order:' . $r['code'], 'kind' => 'landing_order', 'channel' => $r['code'], 'channel_id' => $r['channel_id'], 'name' => $r['name'],
                'mode' => null, 'detail' => sprintf('%d open order(s) for a landing page; the newest: order %s, option %s (%s)', $r['open'], $r['order_ref'], $r['variant'],
                    (string) ($r['option'] ?? $r['title'] ?? '')),
                'data' => ['open' => $r['open'], 'order' => $r['order_ref'], 'variant' => $r['variant'], 'title' => $r['title'], 'option' => $r['option']]];
        }
        return $out;
    }

    /** An int setting, or $default on a schema without it (or unset). */
    public static function int(Settings $s, string $key, int $default): int
    {
        if (!$s->has($key)) {
            return $default;
        }
        $v = $s->get($key);
        return is_int($v) ? $v : $default;
    }
}
