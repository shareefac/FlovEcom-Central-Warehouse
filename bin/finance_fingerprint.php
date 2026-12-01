<?php

declare(strict_types=1);

/**
 * CW-1145 (docs/decisions.md HY11, HY22; Codex final review #1): the finance fingerprint of THIS release (CW\Ops\FinanceFingerprint), read only,
 * for the go-live kit's AFTER runs (the BEFORE run on the release live then: tools/finance_fingerprint.php with this release's class file).
 *
 *   php bin/finance_fingerprint.php [--from=YYYY-MM-DD --to=YYYY-MM-DD] [--db=<schema>] [--admin]
 *
 * Prints ONE JSON object (the same bytes as bin/hayati_check.php --finance), then `ok` only on success. Exit 0; 2 usage; 3 cannot run.
 */

use CW\Ops\Cli;
use CW\Ops\FinanceFingerprint;

require dirname(__DIR__) . '/vendor/autoload.php';

$usage = 'usage: php bin/finance_fingerprint.php [--from=YYYY-MM-DD --to=YYYY-MM-DD]';
exit(Cli::main('finance_fingerprint', ['from:', 'to:'], $usage, static function (Cli $cli, array $opts) use ($usage): int {
    $window = FinanceFingerprint::window($opts['from'] ?? null, $opts['to'] ?? null);
    if ($window === null) {
        fwrite(STDERR, "finance_fingerprint: --from and --to are UK days YYYY-MM-DD, from <= to\n{$usage}\n");
        return Cli::USAGE;
    }
    fwrite(STDOUT, FinanceFingerprint::print(FinanceFingerprint::of($cli->db, $window[0], $window[1])));
    fwrite(STDOUT, "ok\n");
    return Cli::OK;
}, false, true));
