<?php

declare(strict_types=1);

/**
 * CW-1145 (docs/decisions.md HY13; PLAN 4.2, 7.3, 8): the READ-ONLY check of an orders_only shop's stock in CW (CW\Ops\OrdersOnlyCheck),
 * for the go-live kit and the daily status line. Writes nothing, locks nothing.
 *
 *   php bin/hayati_check.php [--channel=hayativapes] --codes-file=<path>   which CW item codes (one per line) a commit could NOT link, and why
 *   php bin/hayati_check.php [--channel=hayativapes] --manifest=<path> [--pinned-at=<UTC>]   the go-live manifest (JSON) against CW's units
 *                                                                         and ledger; what was first paid / sent after the pin (the dry run's
 *                                                                         time; else the manifest's `pinned_at`) is listed under after_pin
 *   php bin/hayati_check.php [--channel=hayativapes] --totals              per item: allocated, shipped, pre_count ship rows
 *   php bin/hayati_check.php --finance [--from=YYYY-MM-DD --to=YYYY-MM-DD] PLAN 4.4's fingerprint (PayPal forms, PayPal rows, profit days,
 *                                                                         delivery parties, Royal Mail allocations): the kit compares the
 *                                                                         sha256 of this output before / after; needs no channel
 *       [--db=<schema>] [--admin]
 *
 * Prints ONE JSON object on stdout, then the line `ok`, which is printed ONLY on success (lesson 29: a kit that reads the output first
 * proves the command succeeded): for --codes-file and --totals, the read finished; for --manifest, the read finished AND every entry
 * matches on both sides (exit 0). A manifest that differs prints its differences and exits 1 without `ok`; a refused file or channel
 * exits 1 (bad_manifest, not_orders_only) or 2 (usage), never with `ok`. Ids and item codes only: no customer data is read or printed.
 */

use CW\CwException;
use CW\Ops\Cli;
use CW\Ops\OrdersOnlyCheck;

require dirname(__DIR__) . '/vendor/autoload.php';

$usage = 'usage: php bin/hayati_check.php [--channel=hayativapes] (--codes-file=<path> | --manifest=<path> [--pinned-at=<UTC>] | --totals | --finance [--from=D --to=D])';
exit(Cli::main('hayati_check', ['channel:', 'codes-file:', 'manifest:', 'pinned-at:', 'totals', 'finance', 'from:', 'to:'], $usage, static function (Cli $cli, array $opts) use ($usage): int {
    $modes = array_values(array_filter(['codes-file', 'manifest', 'totals', 'finance'], static fn (string $k): bool => array_key_exists($k, $opts)));
    $channel = $opts['channel'] ?? 'hayativapes';
    if (count($modes) !== 1 || !is_string($channel) || (isset($opts['codes-file']) && !is_string($opts['codes-file']))
        || (isset($opts['manifest']) && !is_string($opts['manifest']))) {
        fwrite(STDERR, "hayati_check: give exactly one of --codes-file, --manifest, --totals, --finance (once each)\n{$usage}\n");
        return Cli::USAGE;
    }
    $check = new OrdersOnlyCheck($cli->db);
    if ($modes[0] === 'finance') {
        $yesterday = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/London')))->modify('-1 day')->format('Y-m-d');
        $day = static fn (mixed $d): bool => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $d) === 1
            && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));
        $to = $opts['to'] ?? $yesterday;
        $from = $opts['from'] ?? ($day($to) ? (new \DateTimeImmutable((string) $to))->modify('-59 days')->format('Y-m-d') : null);
        if (!$day($from) || !$day($to) || $from > $to) {
            fwrite(STDERR, "hayati_check: --from and --to are UK days YYYY-MM-DD, from <= to\n");
            return Cli::USAGE;
        }
        fwrite(STDOUT, json_encode(['check' => 'finance'] + $check->finance($from, $to), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
        fwrite(STDOUT, "ok\n");
        return Cli::OK;
    }
    try {
        $ch = $check->channel($channel);
        $read = static function (string $path): string {
            if (!is_file($path) || !is_readable($path) || filesize($path) > 50_000_000) {
                throw new CwException('bad_file', 'the file cannot be read (missing, not a file, or over 50 MB)', 422);
            }
            return (string) file_get_contents($path);
        };
        $ok = true;
        if ($modes[0] === 'codes-file') {
            $out = $check->codes(preg_split('/\R/', $read((string) $opts['codes-file'])) ?: []);
        } elseif ($modes[0] === 'manifest') {
            $m = json_decode($read((string) $opts['manifest']), true, 64);
            if (!is_array($m) || array_is_list($m)) {
                throw new CwException('bad_manifest', 'the manifest is not a JSON object', 422);
            }
            $out = $check->manifest($ch, $m, is_string($opts['pinned-at'] ?? null) ? $opts['pinned-at'] : null);
            $ok = $out['ok'];
        } else {
            $out = $check->totals($ch);
        }
    } catch (CwException $e) {
        fwrite(STDERR, "hayati_check: {$e->errorCode}: {$e->getMessage()}\n");
        return Cli::PROBLEM;
    }
    fwrite(STDOUT, json_encode(['channel' => $ch['code'], 'check' => $modes[0]] + $out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
    if (!$ok) {
        return Cli::PROBLEM;
    }
    fwrite(STDOUT, "ok\n");
    return Cli::OK;
}, false, true));
