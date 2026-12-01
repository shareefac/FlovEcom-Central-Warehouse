<?php

declare(strict_types=1);

/**
 * CW-1145 (docs/decisions.md HY11, HY22; PLAN 4.4; Codex round 1 #12): THE finance fingerprint, standalone and READ ONLY, so the go-live kit can
 * take the BEFORE baseline on the release that is live now - before CW-1145's code and its migration 0089 exist - and compare it byte for
 * byte (sha256) with the AFTER ones (`bin/hayati_check.php --finance`, which prints this same function's output: one source).
 *
 *   php finance_fingerprint.php --release=<a CW release folder> [--from=YYYY-MM-DD --to=YYYY-MM-DD] [--db=<schema>] [--admin]
 *
 * The kit copies this ONE file anywhere (e.g. /tmp) and runs it with --release = the live release folder (/opt/cw-prod's target; on 1 Dec 2026
 * that is GitHub main 04953cc7: CW-1198 and its Dashboard look fix; read its REVISION at the go-live, never assume it): the classes come from THAT
 * release's vendor/autoload.php (PaypalFees::accounts / accountShops / formsSig and Ops\Cli::connect, unchanged since 0080 / the CLI's
 * first pack), the login from its config (/etc/cw/app.env; --admin: db.env), exactly as its own jobs connect. No schema-version check (a
 * read of tables every release since 0080 has; it never needs channel.kind). Prints ONE JSON object, then `ok` only on success; exit 0;
 * 2 usage; 3 cannot run. Writes nothing, locks nothing, no customer data (counts and sums by shop).
 *
 * Window: UK days; by default the 60 days ending yesterday (closed days: a paid order during the go-live does not move it). Give the SAME
 * --from / --to to every run that is compared.
 */

if (!function_exists('cw_finance_window')) {
    /**
     * The window [from, to] of UK days (YYYY-MM-DD, real dates, from <= to); defaults: to = yesterday (UK), from = to - 59 days. Null when a
     * given day is not one.
     *
     * @return array{0: string, 1: string}|null
     */
    function cw_finance_window(mixed $from, mixed $to): ?array
    {
        $day = static fn (mixed $d): bool => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $d) === 1
            && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));
        $to ??= (new \DateTimeImmutable('now', new \DateTimeZone('Europe/London')))->modify('-1 day')->format('Y-m-d');
        $from ??= $day($to) ? (new \DateTimeImmutable((string) $to))->modify('-59 days')->format('Y-m-d') : null;
        return $day($from) && $day($to) && $from <= $to ? [(string) $from, (string) $to] : null;
    }

    /**
     * PLAN 4.4: every PayPal account's formsSig (or the refusal its shop list gets), the count and sums of paypal_txn per (alloc_channel,
     * alloc_dest, count_state, status) of the window's days, profit_day per channel summed over the window, every delivery_party row, and the
     * live Royal Mail allocations per (party, dest, shop). A table missing on an older schema prints null.
     *
     * @return array<string, mixed>
     */
    function cw_finance_fingerprint(\CW\Db $db, string $from, string $to): array
    {
        $has = array_flip(array_map('strval', $db->column('SELECT table_name FROM information_schema.TABLES WHERE table_schema = DATABASE() AND table_name IN '
            . "('paypal_txn', 'profit_day', 'delivery_party', 'carrier_allocation')")));
        $paypal = [];
        foreach (\CW\Profit\PaypalFees::accounts($db) as $account) {
            try {
                $paypal[$account] = \CW\Profit\PaypalFees::formsSig(\CW\Profit\PaypalFees::accountShops($db, $account));
            } catch (\CW\CwException $e) {
                $paypal[$account] = 'refused:' . $e->errorCode;
            }
        }
        $num = static fn (array $rows): array => array_map(static fn (array $r): array => array_map(static fn (mixed $v): mixed => $v === null ? null : (string) $v, $r), $rows);
        return [
            'from' => $from, 'to' => $to,
            'paypal_forms' => $paypal,
            'paypal_txn' => isset($has['paypal_txn']) ? $num($db->all('SELECT alloc_channel, alloc_dest, count_state, status, COUNT(*) AS n, SUM(amount_pence) AS amount, '
                . 'SUM(fee_pence) AS fee, SUM(cost_pence) AS cost FROM paypal_txn WHERE day BETWEEN ? AND ? GROUP BY alloc_channel, alloc_dest, count_state, status '
                . 'ORDER BY alloc_channel, alloc_dest, count_state, status', [$from, $to])) : null,
            'profit_day' => isset($has['profit_day']) ? $num($db->all('SELECT channel_id, COUNT(*) AS days, SUM(orders) AS orders, SUM(resends) AS resends, '
                . 'SUM(units) AS units, SUM(sale_ex) AS sale_ex, SUM(order_refund_ex) AS order_refund_ex, SUM(cost) AS cost, SUM(units_no_cost) AS units_no_cost, '
                . 'SUM(delivery_ex) AS delivery_ex FROM profit_day WHERE day BETWEEN ? AND ? GROUP BY channel_id ORDER BY channel_id', [$from, $to])) : null,
            'delivery_party' => isset($has['delivery_party']) ? $num($db->all('SELECT id, code, name, channel_id, channel_from, first_order_no FROM delivery_party ORDER BY id')) : null,
            'rm_allocation' => isset($has['carrier_allocation']) ? $num($db->all('SELECT party_id, CAST(dest AS CHAR) AS dest, channel_id, COUNT(*) AS n, SUM(pence) AS pence '
                . 'FROM carrier_allocation WHERE ended_at IS NULL GROUP BY party_id, dest, channel_id ORDER BY party_id, dest, channel_id')) : null,
        ];
    }

    /** The printed form (the bytes the kit compares): one pretty JSON object and a newline. @param array<string, mixed> $fp */
    function cw_finance_print(array $fp): string
    {
        return json_encode(['check' => 'finance'] + $fp, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
    }
}

// Run as a command (not when bin/hayati_check.php or OrdersOnlyCheck includes it for the functions above)
if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    $usage = 'usage: php finance_fingerprint.php --release=<CW release folder> [--from=YYYY-MM-DD --to=YYYY-MM-DD] [--db=<schema>] [--admin]';
    $opts = getopt('', ['release:', 'from:', 'to:', 'db:', 'admin', 'help']);
    $opts = is_array($opts) ? $opts : [];
    if (isset($opts['help'])) {
        fwrite(STDOUT, $usage . "\n");
        exit(0);
    }
    $release = $opts['release'] ?? null;
    if (!is_string($release) || !is_file($release . '/vendor/autoload.php')) {
        fwrite(STDERR, "finance_fingerprint: --release must be a CW release folder (with vendor/autoload.php)\n{$usage}\n");
        exit(2);
    }
    foreach (['from', 'to', 'db'] as $k) {
        if (isset($opts[$k]) && !is_string($opts[$k])) {
            fwrite(STDERR, "finance_fingerprint: --{$k} once\n{$usage}\n");
            exit(2);
        }
    }
    $window = cw_finance_window($opts['from'] ?? null, $opts['to'] ?? null);
    if ($window === null) {
        fwrite(STDERR, "finance_fingerprint: --from and --to are UK days YYYY-MM-DD, from <= to\n");
        exit(2);
    }
    require $release . '/vendor/autoload.php';
    try {
        $cli = \CW\Ops\Cli::connect('finance_fingerprint', $opts);
        $out = cw_finance_print(cw_finance_fingerprint($cli->db, $window[0], $window[1]));
    } catch (\InvalidArgumentException $e) {
        fwrite(STDERR, 'finance_fingerprint: ' . $e->getMessage() . "\n");
        exit(2);
    } catch (\Throwable $e) {
        fwrite(STDERR, 'finance_fingerprint: cannot run: ' . get_class($e) . ': ' . $e->getMessage() . "\n");
        exit(3);
    }
    fwrite(STDOUT, $out);
    fwrite(STDOUT, "ok\n");
    exit(0);
}
