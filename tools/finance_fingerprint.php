<?php

declare(strict_types=1);

/**
 * CW-1145 (docs/decisions.md HY11, HY22; PLAN 4.4; Codex final review #1): the BEFORE runner of the finance fingerprint, for the release that is
 * live before CW-1145 (it has no src/Ops/FinanceFingerprint.php yet). The kit copies TWO files anywhere (e.g. /tmp): this runner and the reviewed
 * tip's src/Ops/FinanceFingerprint.php - THE code the release ships and that bin/finance_fingerprint.php and bin/hayati_check.php --finance run
 * AFTER - and runs:
 *
 *   php finance_fingerprint.php --release=<the live release folder> [--code=<FinanceFingerprint.php>] [--from=D --to=D]
 *       [--pin-cw-tip=<40 hex> --pin-cw-live=<40 hex>] [--db=<schema>] [--admin]
 *
 * --code: the class file to run (default: FinanceFingerprint.php next to this runner, else ../src/Ops/FinanceFingerprint.php); it is loaded
 * BEFORE the release's autoload, so the class that prints is exactly that file; its sha256 goes to STDERR ("code <sha256>": the kit compares it
 * with the tip's). Everything else comes from the live release (its vendor/autoload.php: PaypalFees, Ops\Cli::connect, Db, CwException) and its
 * login (/etc/cw/app.env; --admin: db.env). No schema-version check. Prints the same bytes as `bin/finance_fingerprint.php` of the new release on
 * the same data, then `ok` only on success; exit 0; 2 usage; 3 cannot run. Writes nothing.
 * F2 (T2-10): the printed object carries the format, the class file's sha256 (`code`), the pins given (the kit's PIN_CW_TIP and PIN_CW_LIVE,
 * both or neither; the AFTER runs are given the same) and the window, so a baseline made by another class, for other pins or another
 * window is told apart before anything is switched.
 */

$usage = 'usage: php finance_fingerprint.php --release=<CW release folder> [--code=<FinanceFingerprint.php>] [--from=YYYY-MM-DD --to=YYYY-MM-DD] '
    . '[--pin-cw-tip=<40 hex> --pin-cw-live=<40 hex>] [--db=<schema>] [--admin]';
$opts = getopt('', ['release:', 'code:', 'from:', 'to:', 'pin-cw-tip:', 'pin-cw-live:', 'db:', 'admin', 'help']);
$opts = is_array($opts) ? $opts : [];
if (isset($opts['help'])) {
    fwrite(STDOUT, $usage . "\n");
    exit(0);
}
foreach (['release', 'code', 'from', 'to', 'pin-cw-tip', 'pin-cw-live', 'db'] as $k) {
    if (isset($opts[$k]) && !is_string($opts[$k])) {
        fwrite(STDERR, "finance_fingerprint: --{$k} once\n{$usage}\n");
        exit(2);
    }
}
$release = $opts['release'] ?? null;
if (!is_string($release) || !is_file($release . '/vendor/autoload.php')) {
    fwrite(STDERR, "finance_fingerprint: --release must be a CW release folder (with vendor/autoload.php)\n{$usage}\n");
    exit(2);
}
$code = $opts['code'] ?? (is_file(__DIR__ . '/FinanceFingerprint.php') ? __DIR__ . '/FinanceFingerprint.php' : dirname(__DIR__) . '/src/Ops/FinanceFingerprint.php');
if (!is_file($code) || !is_readable($code)) {
    fwrite(STDERR, "finance_fingerprint: the class file {$code} cannot be read (give --code=<FinanceFingerprint.php>)\n");
    exit(2);
}
require $code;                               // THE class, before the release's autoload can offer another copy
require $release . '/vendor/autoload.php';   // the rest from the live release
fwrite(STDERR, 'code ' . hash_file('sha256', $code) . "\n");
$window = \CW\Ops\FinanceFingerprint::window($opts['from'] ?? null, $opts['to'] ?? null);
if ($window === null) {
    fwrite(STDERR, "finance_fingerprint: --from and --to are UK days YYYY-MM-DD, from <= to\n");
    exit(2);
}
try {
    $pins = \CW\Ops\FinanceFingerprint::pins($opts['pin-cw-tip'] ?? null, $opts['pin-cw-live'] ?? null);
} catch (\InvalidArgumentException $e) {
    fwrite(STDERR, 'finance_fingerprint: ' . $e->getMessage() . "\n");
    exit(2);
}
try {
    $cli = \CW\Ops\Cli::connect('finance_fingerprint', $opts);
    $out = \CW\Ops\FinanceFingerprint::print(\CW\Ops\FinanceFingerprint::of($cli->db, $window[0], $window[1], $pins));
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
