<?php

declare(strict_types=1);

/**
 * CW-1145 (docs/decisions.md HY13; PLAN 4.2, 7.3, 8): the READ-ONLY check of an orders_only shop's stock in CW (CW\Ops\OrdersOnlyCheck),
 * for the go-live kit and the daily status line. Writes nothing, locks nothing.
 *
 *   php bin/hayati_check.php [--channel=hayativapes] --codes-file=<path>   which CW item codes (one per line) a commit could NOT link, and why
 *   php bin/hayati_check.php [--channel=hayativapes] --manifest=<path> [--pinned-at=<UTC>] [--events=<path>]   the go-live manifest (JSON)
 *                                                                         and the shop's events after the pin up to their cutoff (the
 *                                                                         manifest's `events` or --events) against CW's units and ledger, both
 *                                                                         directions, every unit (OrdersOnlyCheck::manifest); what the
 *                                                                         explained events name is listed under after_pin, an event set aside
 *                                                                         alone under needs_look
 *   php bin/hayati_check.php [--channel=hayativapes] --totals              per item: allocated, shipped, pre_count ship rows
 *   php bin/hayati_check.php --finance [--from=YYYY-MM-DD --to=YYYY-MM-DD] [--pin-cw-tip=<40 hex> --pin-cw-live=<40 hex>]
 *                                                                         PLAN 4.4's fingerprint (PayPal forms, PayPal rows, profit days,
 *                                                                         delivery parties, Royal Mail allocations; F2: its format, class sha256,
 *                                                                         pins and window): the kit compares the sha256 of this output before /
 *                                                                         after; needs no channel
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

$usage = 'usage: php bin/hayati_check.php [--channel=hayativapes] (--codes-file=<path> | --manifest=<path> [--pinned-at=<UTC>] [--events=<path>] | --totals '
    . '| --finance [--from=D --to=D] [--pin-cw-tip=<40 hex> --pin-cw-live=<40 hex>])';
exit(Cli::main('hayati_check', ['channel:', 'codes-file:', 'manifest:', 'pinned-at:', 'events:', 'totals', 'finance', 'from:', 'to:', 'pin-cw-tip:', 'pin-cw-live:'], $usage, static function (Cli $cli, array $opts) use ($usage): int {
    $modes = array_values(array_filter(['codes-file', 'manifest', 'totals', 'finance'], static fn (string $k): bool => array_key_exists($k, $opts)));
    $channel = $opts['channel'] ?? 'hayativapes';
    if (count($modes) !== 1 || !is_string($channel) || (isset($opts['codes-file']) && !is_string($opts['codes-file']))
        || (isset($opts['manifest']) && !is_string($opts['manifest']))) {
        fwrite(STDERR, "hayati_check: give exactly one of --codes-file, --manifest, --totals, --finance (once each)\n{$usage}\n");
        return Cli::USAGE;
    }
    $only = ['pinned-at' => 'manifest', 'events' => 'manifest', 'from' => 'finance', 'to' => 'finance', 'pin-cw-tip' => 'finance', 'pin-cw-live' => 'finance'];
    foreach ($only as $opt => $mode) {
        if (array_key_exists($opt, $opts) && $modes[0] !== $mode) {
            fwrite(STDERR, "hayati_check: --{$opt} goes with --{$mode} only\n{$usage}\n");
            return Cli::USAGE;
        }
    }
    $check = new OrdersOnlyCheck($cli->db);
    if ($modes[0] === 'finance') {
        // the same class and bytes as bin/finance_fingerprint.php (and the BEFORE runner tools/finance_fingerprint.php with this release's class file)
        $window = \CW\Ops\FinanceFingerprint::window($opts['from'] ?? null, $opts['to'] ?? null);
        if ($window === null || (isset($opts['from']) && !is_string($opts['from'])) || (isset($opts['to']) && !is_string($opts['to']))) {
            fwrite(STDERR, "hayati_check: --from and --to are UK days YYYY-MM-DD, from <= to\n");
            return Cli::USAGE;
        }
        $pins = \CW\Ops\FinanceFingerprint::pins($opts['pin-cw-tip'] ?? null, $opts['pin-cw-live'] ?? null); // a bad pin: usage (Cli::main)
        fwrite(STDOUT, \CW\Ops\FinanceFingerprint::print($check->finance($window[0], $window[1], $pins)));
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
            $events = null;
            if (isset($opts['events'])) {
                $events = is_string($opts['events']) ? json_decode($read($opts['events']), true, 64) : null;
                if (!is_array($events) || ($events !== [] && array_is_list($events))) {
                    throw new CwException('bad_manifest', 'the events file is not a JSON object {orders, parcels}', 422);
                }
            }
            $out = $check->manifest($ch, $m, is_string($opts['pinned-at'] ?? null) ? $opts['pinned-at'] : null, $events);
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
