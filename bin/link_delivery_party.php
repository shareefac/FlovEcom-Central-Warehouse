<?php

declare(strict_types=1);

/**
 * CW-1230 (docs/decisions.md MC8; DESIGN D4): links a Royal Mail delivery party to a MONEY channel (an orders_only WooCommerce shop with its money
 * switch on) from a day, or takes that link back (--unlink). A DRY RUN unless --apply: it says what it would change and writes nothing. With
 * --apply: only while the Royal Mail writes are held (delivery.rm_writes_held, the go-live kit's), under the party's row lock, audited
 * (delivery_party.link / delivery_party.unlink), read back. The bills' allocations move on the next replan (the kit runs it under its hold,
 * checks the drift and proves the three shops unchanged to the penny before it lets the writes go).
 *
 *   php bin/link_delivery_party.php --party=hayativapes --channel=hayativapes --from=2026-11-01 [--actor=<who>] [--apply]
 *   php bin/link_delivery_party.php --party=hayativapes --unlink [--actor=<who>] [--apply]
 *       [--db=<schema>] [--admin]
 *
 * Exit codes: 0 done (a dry run, or nothing to change, included) · 1 refused (named) · 2 usage · 3 cannot run.
 */

use CW\Caller;
use CW\CwException;
use CW\Ops\Cli;
use CW\Profit\PartyLink;

require dirname(__DIR__) . '/vendor/autoload.php';

const USAGE = 'usage: php bin/link_delivery_party.php --party=<code> (--channel=<code> --from=<day> | --unlink) [--actor=<who>] [--apply]';

exit(Cli::main('link_delivery_party', ['party:', 'channel:', 'from:', 'unlink', 'actor:', 'apply'], USAGE, static function (Cli $cli, array $opts): int {
    foreach (['party', 'channel', 'from', 'actor'] as $k) {
        if (is_array($opts[$k] ?? null) || (is_string($opts[$k] ?? null) && ($opts[$k] === '' || str_starts_with($opts[$k], '--')))) {
            throw new InvalidArgumentException("--{$k} needs one value");
        }
    }
    $party = is_string($opts['party'] ?? null) ? $opts['party'] : throw new InvalidArgumentException(USAGE);
    $unlink = array_key_exists('unlink', $opts);
    $channel = is_string($opts['channel'] ?? null) ? $opts['channel'] : null;
    $from = is_string($opts['from'] ?? null) ? $opts['from'] : null;
    if ($unlink === ($channel !== null) || ($unlink && $from !== null) || (!$unlink && $from === null)) {
        throw new InvalidArgumentException(USAGE);
    }
    $actor = is_string($opts['actor'] ?? null) ? $opts['actor']
        : (getenv('SUDO_USER') ?: (function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '') : '') ?: get_current_user());
    $apply = array_key_exists('apply', $opts);
    try {
        $r = (new PartyLink($cli->db))->link(Caller::system('link_delivery_party'), $party, $channel, $from, $apply, trim((string) $actor));
    } catch (CwException $e) {
        $cli->error("refused ({$e->errorCode}): " . $e->getMessage());
        return Cli::PROBLEM;
    }
    $say = static fn (array $s): string => $s['channel'] === null ? 'no shop' : "{$s['channel']} from {$s['from']}";
    fwrite(STDOUT, "delivery party {$r['party']} [{$cli->schema}]: " . $say($r['before'])
        . ($r['result'] === 'same' ? ' (unchanged: nothing to do)' : ' -> ' . $say($r['after'])) . "\n"
        . ($r['result'] === 'same' ? '' : ($r['applied'] ? "applied ({$r['result']}); audited delivery_party.{$r['result']}; read back: " . $say($r['after'])
            . "\nthe bills follow on the next replan (under the hold)" : 'dry run: nothing written; run again with --apply')) . "\n");
    return Cli::OK;
}, true, true));
