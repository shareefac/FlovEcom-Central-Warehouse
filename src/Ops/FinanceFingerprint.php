<?php

declare(strict_types=1);

namespace CW\Ops;

use CW\CwException;
use CW\Db;
use CW\Profit\PaypalFees;

/**
 * CW-1145 (docs/decisions.md HY11, HY22; PLAN 4.4; Codex final review #1, #18): THE finance fingerprint the go-live kit takes BEFORE (on the
 * release live then: tools/finance_fingerprint.php loads THIS file next to that release's own classes) and AFTER the CW release and the
 * channel (bin/finance_fingerprint.php, bin/hayati_check.php --finance: this class as the release ships it), and compares byte for byte. One
 * file, so the code that prints both sides is the same code; it lives under src/ because the production packaging ships src/ and bin/ and
 * leaves tools/ and tests/ out (deploy/production/push_code.sh, install_cron.sh).
 *
 * It must move whenever a figure the profit pages read moves (#18: Real profit and ProfitViews read profit_day's every sum, ProfitViews.php:31-45,
 * the card fees of the orders, gp_fee_order, ProfitViews.php:805, and PayPal's allocations behind fee_cost / fee_other; the Dashboard reads its
 * daily facts, owner_day_fact). So it holds, for the window's UK days:
 *   - every PayPal account's formsSig (or the refusal its shop list gets);
 *   - paypal_txn per (alloc_channel, alloc_dest, count_state, status): count and the sums of every money column (amount, fee, cost, alloc,
 *     refund offset) of the rows of those days;
 *   - profit_day, profit_item_day and owner_day_fact per channel: the count of rows and the sum of EVERY numeric column of the table (read from
 *     the schema, so a column a later release adds is in it, and fee_other, gp_fee, delivery_cost ... are);
 *   - gp_fee_order per (channel, account, state): count, base and fee;
 *   - every delivery_party row and the live Royal Mail allocations per (party, dest, shop) (no window: they are few).
 * A table missing on an older schema prints null. Read only, no lock, no customer data (counts and sums by shop).
 *
 * F2 (Codex T2-10): the printed object says what it is, so the kit refuses a stale baseline (finance_before.json) BEFORE switching anything:
 *   format  FORMAT, moved whenever what is printed changes;
 *   code    the sha256 of THIS class file (the code that printed it; the BEFORE runner loads the tip's copy, so both sides carry the same);
 *   pins    the release pins it was made for, as the kit passed them (--pin-cw-tip, --pin-cw-live: 40 hex each, both or neither), else null;
 *   from, to the window of UK days.
 * The same class, pins and window on the same data print the same bytes before and after.
 */
final class FinanceFingerprint
{
    /** The tables summed per channel over the window (every numeric column but the keys), each with its day column. */
    public const DAY_TABLES = ['profit_day' => 'day', 'profit_item_day' => 'day', 'owner_day_fact' => 'day'];
    /** F2 (T2-10): the printed shape's version (1: CW-1145 F1, with no format, code or pins). */
    public const FORMAT = 2;

    /**
     * The window [from, to] of UK days (YYYY-MM-DD, real dates, from <= to); defaults: to = yesterday (UK), from = to - 59 days (closed days:
     * a paid order during the go-live does not move it). Null when a given day is not one.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function window(mixed $from, mixed $to): ?array
    {
        $day = static fn (mixed $d): bool => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $d) === 1
            && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));
        $to ??= (new \DateTimeImmutable('now', new \DateTimeZone('Europe/London')))->modify('-1 day')->format('Y-m-d');
        $from ??= $day($to) ? (new \DateTimeImmutable((string) $to))->modify('-59 days')->format('Y-m-d') : null;
        return $day($from) && $day($to) && $from <= $to ? [(string) $from, (string) $to] : null;
    }

    /**
     * F2 (T2-10): the release pins the kit made the fingerprint for: both null (none given) -> null; both a whole commit id (40 lowercase
     * hex) -> {cw_tip, cw_live}; anything else is a usage error.
     *
     * @return array{cw_tip: string, cw_live: string}|null
     * @throws \InvalidArgumentException
     */
    public static function pins(mixed $tip, mixed $live): ?array
    {
        if ($tip === null && $live === null) {
            return null;
        }
        foreach (['--pin-cw-tip' => $tip, '--pin-cw-live' => $live] as $opt => $v) {
            if (!is_string($v) || preg_match('/^[0-9a-f]{40}$/D', $v) !== 1) {
                throw new \InvalidArgumentException('--pin-cw-tip and --pin-cw-live are given together, each a whole commit id (40 lowercase hex): ' . $opt);
            }
        }
        return ['cw_tip' => $tip, 'cw_live' => $live];
    }

    /** F2 (T2-10): the sha256 of this class file, the code that prints the fingerprint. */
    public static function codeHash(): string
    {
        return (string) hash_file('sha256', __FILE__);
    }

    /**
     * @param array{cw_tip: string, cw_live: string}|null $pins (pins())
     * @return array<string, mixed> (class docblock)
     */
    public static function of(Db $db, string $from, string $to, ?array $pins = null): array
    {
        $tables = array_flip(array_map('strval', $db->column('SELECT table_name FROM information_schema.TABLES WHERE table_schema = DATABASE() AND table_name IN '
            . "('paypal_txn', 'profit_day', 'profit_item_day', 'owner_day_fact', 'gp_fee_order', 'delivery_party', 'carrier_allocation')")));
        $paypal = [];
        foreach (PaypalFees::accounts($db) as $account) {
            try {
                $paypal[$account] = PaypalFees::formsSig(PaypalFees::accountShops($db, $account));
            } catch (CwException $e) {
                $paypal[$account] = 'refused:' . $e->errorCode;
            }
        }
        $out = ['format' => self::FORMAT, 'code' => self::codeHash(), 'pins' => $pins, 'from' => $from, 'to' => $to, 'paypal_forms' => $paypal];
        $out['paypal_txn'] = isset($tables['paypal_txn']) ? self::strings($db->all('SELECT alloc_channel, alloc_dest, count_state, status, COUNT(*) AS n, '
            . 'SUM(amount_pence) AS amount, SUM(fee_pence) AS fee, SUM(cost_pence) AS cost, SUM(alloc_pence) AS alloc, SUM(refund_offset_pence) AS refund_offset '
            . 'FROM paypal_txn WHERE day BETWEEN ? AND ? GROUP BY alloc_channel, alloc_dest, count_state, status ORDER BY alloc_channel, alloc_dest, count_state, status',
            [$from, $to])) : null;
        foreach (self::DAY_TABLES as $table => $dayCol) {
            $out[$table] = isset($tables[$table]) ? self::perChannel($db, $table, $dayCol, $from, $to) : null;
        }
        $out['gp_fee_order'] = isset($tables['gp_fee_order']) ? self::strings($db->all('SELECT channel_id, account, CAST(state AS CHAR) AS state, COUNT(*) AS n, '
            . 'SUM(base_pence) AS base, SUM(fee_pence) AS fee FROM gp_fee_order WHERE day BETWEEN ? AND ? GROUP BY channel_id, account, state ORDER BY channel_id, account, state',
            [$from, $to])) : null;
        $out['delivery_party'] = isset($tables['delivery_party'])
            ? self::strings($db->all('SELECT id, code, name, channel_id, channel_from, first_order_no FROM delivery_party ORDER BY id')) : null;
        $out['rm_allocation'] = isset($tables['carrier_allocation']) ? self::strings($db->all('SELECT party_id, CAST(dest AS CHAR) AS dest, channel_id, COUNT(*) AS n, '
            . 'SUM(pence) AS pence FROM carrier_allocation WHERE ended_at IS NULL GROUP BY party_id, dest, channel_id ORDER BY party_id, dest, channel_id')) : null;
        return $out;
    }

    /** The printed form (the bytes the kit compares): one pretty JSON object and a newline. @param array<string, mixed> $fp */
    public static function print(array $fp): string
    {
        return json_encode(['check' => 'finance'] + $fp, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
    }

    /** Per channel: the rows of the window and the sum of every numeric column of $table but its keys, in the schema's column order. @return list<array<string, ?string>> */
    private static function perChannel(Db $db, string $table, string $dayCol, string $from, string $to): array
    {
        $cols = array_map('strval', $db->column("SELECT column_name FROM information_schema.COLUMNS WHERE table_schema = DATABASE() AND table_name = ? "
            . "AND data_type IN ('tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal') AND column_name NOT IN ('channel_id', 'sku_id', 'id') "
            . 'ORDER BY ordinal_position', [$table]));
        $sums = implode('', array_map(static fn (string $c): string => ', SUM(`' . str_replace('`', '', $c) . '`) AS `' . str_replace('`', '', $c) . '`', $cols));
        return self::strings($db->all("SELECT channel_id, COUNT(*) AS `rows`{$sums} FROM `{$table}` WHERE `{$dayCol}` BETWEEN ? AND ? GROUP BY channel_id ORDER BY channel_id",
            [$from, $to]));
    }

    /** @param list<array<string, mixed>> $rows @return list<array<string, ?string>> every value a string (or null), so both sides print alike */
    private static function strings(array $rows): array
    {
        return array_map(static fn (array $r): array => array_map(static fn (mixed $v): ?string => $v === null ? null : (string) $v, $r), $rows);
    }
}
