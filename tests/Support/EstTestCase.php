<?php

declare(strict_types=1);

namespace CW\Tests\Support;

use CW\Caller;
use CW\Profit\DeliveryBills;
use CW\Profit\DeliveryEstimates;
use CW\Profit\ProfitDays;
use CW\Profit\ProfitViews;
use CW\Profit\RoyalMailBills;

/**
 * The base of the delivery estimate's tests (CW-1197, docs/decisions.md DE1-): Vape and Go and Electrofag with their first reservation on
 * 28 Oct 2026 (CW start), the Royal Mail account 0706703000 (RmFixtures: Vape and Go, Electrofag, Hayati; covered July to December) and the
 * DPD account 3012002 (Vape and Go), the estimate switched on, today 30 Nov 2026 (DeliveryEstimates::$testClock). Orders and parcels are
 * written straight in (as RoyalMailWeekTest); bills go through the real writers (DeliveryBills, RoyalMailBills). SYNTHETIC numbers only.
 */
abstract class EstTestCase extends StockTestCase
{
    protected const START = '2026-10-28 10:28:00.000000';
    protected const TODAY = '2026-11-30 12:00:00';

    protected int $vpg;
    protected int $ef;
    protected int $rmAcct;
    protected int $dpdAcct;
    /** @var array{account: int, vpg_party: int, ef_party: ?int, hayati: int} */
    protected array $rmFix;
    protected string $at = self::TODAY;

    protected function setUp(): void
    {
        parent::setUp();
        $this->vpg = (int) $this->site('vapeandgo', 'live')->channelId;
        $this->ef = (int) $this->site('electrofag', 'live')->channelId;
        foreach ([$this->vpg, $this->ef] as $ch) {
            self::$db->exec("INSERT INTO reservation (channel_id, order_ref, status, committed_at, created_at) VALUES (?, '9000000', 'committed', ?, ?)",
                [$ch, self::START, self::START]);
        }
        $this->rmFix = RmFixtures::account(self::$db, $this->vpg, $this->ef);
        $this->rmAcct = $this->rmFix['account'];
        $this->dpdAcct = self::$db->insert("INSERT INTO carrier_account (carrier, account_no, name, bill_format, label_source, key_name, main_party_id, state) "
            . "VALUES ('dpd', '3012002', 'DPD (Vape and Go)', 'dpd_csv', 'connector', NULL, ?, 'active')", [$this->rmFix['vpg_party']]);
        self::$db->exec("INSERT INTO carrier_account_party (account_id, party_id, from_day) VALUES (?, ?, '2020-01-01')", [$this->dpdAcct, $this->rmFix['vpg_party']]);
        $this->at = self::TODAY;
        DeliveryEstimates::$testClock = fn (): \DateTimeImmutable => new \DateTimeImmutable($this->at, new \DateTimeZone('UTC'));
        // the evaluation's own tests read it fresh after every write (DE17: a page may be served a kept one up to 15 minutes old after an order
        // or parcel write); the kept one's tests turn it on (DeliveryEstimatesCacheTest)
        \CW\Profit\DeliveryEstimateCache::$enabled = false;
        self::setting('delivery.est_mode', 'on');
        self::setting('delivery.est_rate_min_parcels', 1);
    }

    protected function tearDown(): void
    {
        DeliveryEstimates::$testClock = null;
        DeliveryEstimates::markUpdating(false);
        \CW\Profit\DeliveryEstimateCache::$enabled = true;
        \CW\Profit\DeliveryEstimateCache::$readOnly = false;
        \CW\Profit\DeliveryEstimateCache::$lockWait = 15;
        HookedStatement::$before = [];
        parent::tearDown();
    }

    /** A delivery.est_* setting written straight in (app_setting is a seed table: IntegrationTestCase puts them back). */
    protected static function setting(string $key, int|string $value): void
    {
        self::$db->exec('UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = ?', [is_int($value) ? (string) $value : json_encode($value), $key]);
    }

    protected static function system(): Caller
    {
        return Caller::system('est_test');
    }

    protected function clock(): \Closure
    {
        return fn (): \DateTimeImmutable => new \DateTimeImmutable($this->at, new \DateTimeZone('UTC'));
    }

    /**
     * An order paid on $paidDay (09:00 UTC) with its parcels: each [parcel ref, tracking, carrier, label UTC time, service code, service name].
     *
     * @param list<array{0: string, 1: ?string, 2: string, 3: ?string, 4?: string, 5?: string}> $parcels
     */
    protected static function order(int $ch, string $ref, string $no, ?string $paidDay, array $parcels, ?string $parent = null): void
    {
        self::$db->exec('INSERT INTO sale_order (channel_id, order_ref, order_no, paid_at, day, parent_ref, vat_bp, snapshot_version, first_at, updated_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, 2000, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))', [$ch, $ref, $no, $paidDay === null ? null : $paidDay . ' 09:00:00', $paidDay, $parent]);
        foreach ($parcels as $p) {
            self::$db->exec('INSERT INTO sale_parcel (channel_id, order_ref, parcel_ref, tracking_no, carrier, service_code, service, label_at, first_at, updated_at) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))', [$ch, $ref, $p[0], $p[1], $p[2], $p[4] ?? ($p[2] === 'royal_mail' ? 'TPL48HV' : '12'),
                $p[5] ?? ($p[2] === 'royal_mail' ? '' : 'DPD'), $p[3]]);
        }
    }

    /** A Royal Mail order of one parcel (Tracked 48 unless told), labelled at 10:00 UTC on its paid day unless told. */
    protected static function rmOrder(int $ch, string $ref, string $no, string $day, string $tracking, string $service = 'TPL48HV', ?string $labelAt = null): void
    {
        self::order($ch, $ref, $no, $day, [['odl:' . $ref, $tracking, 'royal_mail', $labelAt ?? $day . ' 10:00:00', $service]]);
    }

    /** A DPD order of one parcel (service 12 DPD unless told), labelled at 10:00 UTC on its paid day unless told. */
    protected static function dpdOrder(int $ch, string $ref, string $no, string $day, string $tracking, string $service = 'DPD', ?string $labelAt = null): void
    {
        self::order($ch, $ref, $no, $day, [['odl:' . $ref, $tracking, 'dpd', $labelAt ?? $day . ' 10:00:00', '12', $service]]);
    }

    /** @param list<array<string, mixed>> $labels RmFixtures::label() shapes */
    protected function labels(array $labels): void
    {
        RmFixtures::labels(new RoyalMailBills(self::$db, $this->clock()), self::system(), $this->rmAcct, $labels);
    }

    /** @param list<array<string, mixed>> $lines RmBill::line()s @return int the bill */
    protected function rmBill(array $lines, string $invoice, string $date): int
    {
        return (int) (new RoyalMailBills(self::$db, $this->clock()))->upload(self::system(), $this->rmAcct, RmBill::page($lines, ['invoice' => $invoice, 'date' => $date]))['invoice_id'];
    }

    /** @param list<array<string, mixed>> $lines DpdCsv::line()s @return int the bill */
    protected function dpdBill(array $lines, string $invoice): int
    {
        return (int) (new DeliveryBills(self::$db, $this->clock()))->upload(self::system(), 'dpd', DpdCsv::file($lines, ['invoice' => $invoice]))['invoice_id'];
    }

    /** @return array<string, mixed> evaluate() in a fresh snapshot */
    protected static function ev(): array
    {
        return ProfitDays::snapshot(self::$db, static fn (): array => DeliveryEstimates::evaluate(self::$db));
    }

    /** @return ?array<string, mixed> a parcel's entry in an evaluation (null: real, or not a candidate) */
    protected static function parcel(array $ev, int $ch, string $ref, ?string $pref = null): ?array
    {
        return $ev['parcels'][$ch . '|' . strtolower($ref) . '|' . strtolower($pref ?? 'odl:' . $ref)] ?? null;
    }

    /** A parcel's status in an evaluation: "real", "ended:<reason>", the status, or "not read" (outside the read scope, or not a candidate). */
    protected static function st(array $ev, int $ch, string $ref, ?string $pref = null): string
    {
        $k = $ch . '|' . strtolower($ref) . '|' . strtolower($pref ?? 'odl:' . $ref);
        if (isset($ev['real'][$k])) {
            return 'real';
        }
        $p = $ev['parcels'][$k] ?? null;
        return $p === null ? 'not read' : ($p['status'] === 'ended' ? 'ended:' . $p['reason'] : (string) $p['status']);
    }

    /**
     * The delivery figures of the days as Profit shows them (one snapshot): the bills on the orders, the bills on no order, the estimate and
     * their SUM (H1 of the plan: a bill store / undo / replace / re-plan moves the SUM only by real - rate).
     *
     * @return array{cost: int, other: int, est: int, sum: int}
     */
    protected static function sum(string $from, string $to, ?int $store): array
    {
        $f = (new ProfitViews(self::$db))->totals($from, $to, $store);
        return ['cost' => (int) $f['delivery_cost'], 'other' => (int) $f['delivery_other'], 'est' => (int) $f['delivery_est'],
            'sum' => (int) $f['delivery_cost'] + (int) $f['delivery_other'] + (int) $f['delivery_est']];
    }

    /** A DPD bill line of one parcel ($pence on Revenue alone, so the line is a base charge of exactly that). */
    protected static function dpdLine(string $day, string $tracking, int $pence, array $over = []): array
    {
        [$y, $m, $d] = explode('-', $day);
        return DpdCsv::line("{$d}/{$m}/{$y}", $tracking . '/0', $pence, $over + ['money' => ['Revenue' => $pence]]);
    }
}
