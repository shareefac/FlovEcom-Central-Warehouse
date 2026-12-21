<?php

declare(strict_types=1);

namespace CW\Tests\Support;

use CW\Db;
use PHPUnit\Framework\TestCase;

/** Base for tests that need the migrated test schema; every test starts from empty tables. */
abstract class IntegrationTestCase extends TestCase
{
    protected static Db $db;

    public static function setUpBeforeClass(): void
    {
        if (getenv('CW_TEST_DB') === '0') {
            self::markTestSkipped('CW_TEST_DB=0: database tests disabled');
        }
        self::$db = TestDb::db();
    }

    protected function setUp(): void
    {
        TestDb::clean(self::$db);
        // app_setting is a seed table clean() keeps: the one switch tests turn on starts back at its seeded off (MO4).
        self::askModeChanges(false);
        // CW-1279 (0107, BW1): the bond's settings start back at their seeds, written by the migration (Migration0009Test reads every row's
        // updated_actor): a bond test that turns the shops' switch or the keeper's job on never leaks it into the next class (a schema
        // before 0107 has none of these rows: nothing changes).
        self::$db->exec("UPDATE app_setting SET value_json = CASE setting_key WHEN 'bond.shown_on_shops' THEN JSON_QUOTE('off') "
            . "WHEN 'staff.bond_keeper' THEN JSON_QUOTE('off') WHEN 'bond.put_in_from_main_until' THEN JSON_QUOTE('2027-03-31') "
            . "WHEN 'bond.duty_from' THEN JSON_QUOTE('2027-04-01') WHEN 'bond.bays_max' THEN CAST('52' AS JSON) "
            . "WHEN 'bond.release_alert_hours' THEN CAST('4' AS JSON) END, updated_actor = 'system:migrate' "
            . "WHERE setting_key IN ('bond.shown_on_shops', 'staff.bond_keeper', 'bond.put_in_from_main_until', 'bond.duty_from', 'bond.bays_max', "
            . "'bond.release_alert_hours')");
        // The supplier detail switches (0062, SD1) start back at their seeded off, as their history says (the Codex review of 770dde7):
        // the supplier tests switch them on (SupplierTestCase).
        self::supplierNeeds(false);
        // CW-1180 (0081, NR1): a cancelled paid unit the store marked "don't restock" starts back at the seeded rule, written off at once; the
        // tests of the way before (VERIFY, D37) set "verify" themselves (notRestockable()).
        self::notRestockable('write_off');
        // The swap release (0093, SW13): the cancel reason's rule starts back at its seeded "on" (a schema before 0093 has no row: nothing changes).
        // CW-1237 (0099, GIP4): the Goods in price gap starts back at its seeded 10 (a schema before 0099 has no row: nothing changes).
        self::$db->exec("UPDATE app_setting SET value_json = CAST('10' AS JSON) WHERE setting_key = 'receiving.price_gap_pct'");
        self::$db->exec("UPDATE app_setting SET value_json = JSON_QUOTE('on') WHERE setting_key IN ('stock.cancel_reason_rule', 'profit.swap_rule')");
        // Global Payments' card fees (0084, GPF2) start back at their seeded settings: no account switched on, no merchant number, the rates and
        // shops as seeded (a schema before 0084 has none of these rows: nothing changes).
        self::$db->exec("UPDATE app_setting SET value_json = CASE setting_key WHEN 'profit.gp_shops_vpg_online' THEN CAST('\"vapeandgo,vapebig\"' AS JSON) "
            . "WHEN 'profit.gp_rate_vpg_online' THEN CAST('\"1.01\"' AS JSON) WHEN 'profit.gp_until_ef_online' THEN CAST('\"2026-12-24\"' AS JSON) "
            . "WHEN 'profit.gp_shops_ef_online' THEN CAST('\"electrofag\"' AS JSON) WHEN 'profit.gp_rate_ef_online' THEN CAST('\"2.28\"' AS JSON) "
            . "WHEN 'profit.gp_expense_suppliers' THEN CAST('\"Global Payments,GlobalPay,Global Pay\"' AS JSON) "
            . "WHEN 'profit.gp_takings_gap_pct' THEN CAST('\"10\"' AS JSON) WHEN 'profit.gp_invoice_late_days' THEN CAST('12' AS JSON) "
            . "WHEN 'profit.gp_shop_from_vapeandgo' THEN CAST('\"2026-11-01\"' AS JSON) WHEN 'profit.gp_shop_from_vapebig' THEN CAST('\"2026-12-01\"' AS JSON) "
            . "WHEN 'profit.gp_shop_from_electrofag' THEN CAST('\"2026-12-01\"' AS JSON) "
            . "ELSE CAST('\"\"' AS JSON) END WHERE setting_key LIKE 'profit.gp\\_%'");
        // The card fees' invoice page reads 5 Dec 2026 as today (the check of 513fa3d, FA4: the month still running is refused, so the tests that
        // enter November's invoice see November ended); a test that needs another day passes its own clock (a schema or code before the round: none).
        if (property_exists(\CW\Profit\GpInvoices::class, 'testClock')) {
            \CW\Profit\GpInvoices::$testClock = static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-05 12:00:00', \CW\Clock::utc());
        }
        // Parcel2Go (0085, PGL2): both accounts off, the waits as seeded (a schema before 0085 has none of these rows: nothing changes).
        self::$db->exec("UPDATE app_setting SET value_json = CASE setting_key WHEN 'delivery.p2g_tracking_wait_days' THEN CAST('3' AS JSON) "
            . "WHEN 'delivery.p2g_price_wait_hours' THEN CAST('6' AS JSON) ELSE CAST('\"\"' AS JSON) END WHERE setting_key IN ('delivery.p2g_from_vapeandgo', "
            . "'delivery.p2g_from_vapebig', 'delivery.p2g_tracking_wait_days', 'delivery.p2g_price_wait_hours')");
        // The delivery estimate (0087, CW-1197 DE2) starts back at its seeded settings: off, the limits as seeded, no unread account (a schema
        // before 0087 has none of these rows: nothing changes); the tests' clock and evaluation memo of DeliveryEstimates are left to EstTestCase.
        self::$db->exec("UPDATE app_setting SET value_json = CASE setting_key WHEN 'delivery.est_mode' THEN CAST('\"off\"' AS JSON) "
            . "WHEN 'delivery.est_close_days_dpd' THEN CAST('7' AS JSON) WHEN 'delivery.est_close_days_royal_mail' THEN CAST('14' AS JSON) "
            . "WHEN 'delivery.est_max_days' THEN CAST('45' AS JSON) WHEN 'delivery.est_bill_gap_days' THEN CAST('10' AS JSON) "
            . "WHEN 'delivery.est_rate_min_parcels' THEN CAST('10' AS JSON) WHEN 'delivery.est_rate_lookback_days' THEN CAST('35' AS JSON) "
            . "WHEN 'delivery.est_unread_max_days' THEN CAST('120' AS JSON) WHEN 'delivery.est_alert_listed' THEN CAST('25' AS JSON) "
            . "ELSE CAST('\"\"' AS JSON) END WHERE setting_key LIKE 'delivery.est\\_%'");
        // CW-1198 (0088, OV5, OV6, OV8): the business owner's job starts back switched off, its two session limits and the shop choice's minutes
        // as seeded (a schema before 0088 has none of these rows: nothing changes); the process's switch is read off until a request reads it.
        self::$db->exec("UPDATE app_setting SET value_json = CASE setting_key WHEN 'staff.owner_view' THEN CAST('\"off\"' AS JSON) "
            . "WHEN 'session.owner_idle_minutes' THEN CAST('1440' AS JSON) WHEN 'session.owner_absolute_hours' THEN CAST('168' AS JSON) "
            . "ELSE CAST('30' AS JSON) END WHERE setting_key IN ('staff.owner_view', 'session.owner_idle_minutes', 'session.owner_absolute_hours', "
            . "'profit.shop_choice_minutes')");
        // CW-1271 (0105): the staff chat starts back at its seeded settings, off (a schema before 0105 has none of these rows: nothing changes).
        self::$db->exec("UPDATE app_setting SET value_json = CASE setting_key WHEN 'chat.mode' THEN CAST('\"off\"' AS JSON) WHEN 'chat.max_chars' THEN CAST('2000' AS JSON) "
            . "WHEN 'chat.poll_seconds' THEN CAST('15' AS JSON) WHEN 'chat.open_seconds' THEN CAST('4' AS JSON) WHEN 'chat.hidden_seconds' THEN CAST('60' AS JSON) "
            . "ELSE CAST('5000' AS JSON) END WHERE setting_key IN ('chat.mode', 'chat.max_chars', 'chat.poll_seconds', 'chat.open_seconds', 'chat.hidden_seconds', "
            . "'chat.files_max_mb')");
        // CW-1279 (0107, BW1): the bond's settings and its keeper's job start back as seeded (a schema before 0107 has none of these rows; CW-1283,
        // 0108: bond.bays_max in place of bond.rows_max).
        self::$db->exec("UPDATE app_setting SET value_json = CASE setting_key WHEN 'bond.put_in_from_main_until' THEN CAST('\"2027-03-31\"' AS JSON) "
            . "WHEN 'bond.duty_from' THEN CAST('\"2027-04-01\"' AS JSON) WHEN 'bond.bays_max' THEN CAST('52' AS JSON) WHEN 'bond.release_alert_hours' THEN CAST('4' AS JSON) "
            . "ELSE CAST('\"off\"' AS JSON) END WHERE setting_key IN ('bond.shown_on_shops', 'bond.put_in_from_main_until', 'bond.duty_from', 'bond.bays_max', "
            . "'bond.release_alert_hours', 'staff.bond_keeper')");
        if (method_exists(\CW\Auth\Permissions::class, 'useLimited')) {
            \CW\Auth\Permissions::useLimited(false);
        }
        // "Claude reads the upload" (0082, AI7) starts back at its seeded state after a test that set it: off, no key, the month's limit and
        // the prices as seeded (a schema before 0082 has none of these rows: nothing changes).
        self::$db->exec("UPDATE app_setting SET value_json = CASE setting_key WHEN 'ai.read_uploads' THEN CAST('false' AS JSON) "
            . "WHEN 'ai.anthropic_api_key' THEN CAST('\"\"' AS JSON) WHEN 'ai.model' THEN CAST('\"claude-opus-5-5\"' AS JSON) "
            . "WHEN 'ai.effort' THEN CAST('\"medium\"' AS JSON) WHEN 'ai.monthly_limit_gbp' THEN CAST('\"30\"' AS JSON) "
            . "WHEN 'ai.price_input_gbp_per_mtok' THEN CAST('\"3.20\"' AS JSON) ELSE CAST('\"16.00\"' AS JSON) END WHERE setting_key IN ('ai.read_uploads', "
            . "'ai.anthropic_api_key', 'ai.model', 'ai.effort', 'ai.monthly_limit_gbp', 'ai.price_input_gbp_per_mtok', 'ai.price_output_gbp_per_mtok')");
    }

    /** CW-1180 (0081, NR1): what a not-restockable cancel of a paid unit does, `write_off` (the seeded rule) or `verify` (D37, the way before). */
    protected static function notRestockable(string $mode): void
    {
        self::$db->exec("UPDATE app_setting SET value_json = JSON_QUOTE(?) WHERE setting_key = 'stock.cancel_not_restockable'", [$mode]);
    }

    /** The four "A supplier needs ..." switches (suppliers.need_*, 0062): on, a supplier is usable only with those details. */
    protected static function supplierNeeds(bool $on): void
    {
        self::$db->exec("UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key IN ('suppliers.need_address', 'suppliers.need_contact', "
            . "'suppliers.need_payment_terms', 'suppliers.need_due_diligence')", [$on ? 'true' : 'false']);
    }

    /** "Ask about ERPNext mode changes" (relay.mode_review, 0059): on, a mode change that changes something waits in Approvals. */
    protected static function askModeChanges(bool $on): void
    {
        self::$db->exec("UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = 'relay.mode_review'", [$on ? 'true' : 'false']);
    }

    /** Runs $fn and returns the MySQL error code it raised (fails the test if none). */
    protected static function mysqlError(callable $fn): int
    {
        try {
            $fn();
        } catch (\PDOException $e) {
            $code = Db::driverCode($e);
            self::assertNotNull($code, 'PDOException without a MySQL error code: ' . $e->getMessage());
            return $code;
        }
        self::fail('expected a MySQL error, none was raised');
    }

    /** Minimal fixtures. */
    protected static function makeChannel(string $code = 'vpg', string $mode = 'off'): int
    {
        return self::$db->insert(
            'INSERT INTO channel (code, name, mode) VALUES (?, ?, ?)',
            [$code, strtoupper($code) . ' test site', $mode],
        );
    }

    protected static function makeSku(string $name = 'Test item 10mg'): int
    {
        return self::$db->transaction(static function (Db $db) use ($name): int {
            $id = $db->insert('INSERT INTO sku (name) VALUES (?)', [$name]);
            $db->exec('UPDATE sku SET code = ? WHERE id = ?', [sprintf('CW-%06d', $id), $id]);
            return $id;
        });
    }

    protected static function warehouseId(string $code): int
    {
        return (int) self::$db->value('SELECT id FROM warehouse WHERE code = ?', [$code]);
    }
}
