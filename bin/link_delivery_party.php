<?php

declare(strict_types=1);

/**
 * CW-1230 (docs/decisions.md MC8; DESIGN D4): links a Royal Mail delivery party to a MONEY channel (an orders_only WooCommerce shop with its money
 * switch on) from a day, or takes that link back (--unlink). A DRY RUN unless --apply: it says what it would change and writes nothing. With
 * --apply: only while the Royal Mail writes are held (delivery.rm_writes_held, the go-live kit's), under the party's row lock, audited
 * (delivery_party.link / delivery_party.unlink), read back. The bills' allocations move on the next replan (the kit runs it under its hold,
 * checks the drift and proves the three shops unchanged to the penny before it lets the writes go).
 *
 *   php bin/link_delivery_party.php --party=hayativapes --channel=hayativapes --from=2026-11-01 [--actor=<who>] [--apply --run=<hold run>]
 *   php bin/link_delivery_party.php --party=hayativapes --unlink [--actor=<who>] [--apply --run=<hold run>]
 *   php bin/link_delivery_party.php --cutover-replan --run=<hold run> [--account=<id>]
 *       [--db=<schema>] [--admin]
 *
 * Round 2 (Codex 1, A-H2, A-M5, A-M9; docs/decisions.md MC8): --apply needs --run, EXACTLY the run that holds the Royal Mail writes now; only the
 * designated pairs (party hayativapes to shop hayativapes, party eluxsalt to shop eluxsalt); an unlink unpins the shop's labels with it.
 * --cutover-replan: the kit's replan of every key of the window UNDER its own hold (the hold checked again under the bills' lock at every step),
 * so the kit can link, replan, check the drift and compare the three shops to the penny before it lets the writes go.
 *
 * Exit codes: 0 done (a dry run, or nothing to change, included) · 1 refused (named) · 2 usage · 3 cannot run.
 */

use CW\Caller;
use CW\CwException;
use CW\Ops\Cli;
use CW\Profit\PartyLink;

require dirname(__DIR__) . '/vendor/autoload.php';

const USAGE = 'usage: php bin/link_delivery_party.php --party=<code> (--channel=<code> --from=<day> | --unlink) [--actor=<who>] [--apply --run=<hold run>]'
    . "\n       php bin/link_delivery_party.php --cutover-replan --run=<hold run> [--account=<id>]";

exit(Cli::main('link_delivery_party', ['party:', 'channel:', 'from:', 'unlink', 'actor:', 'apply', 'run:', 'cutover-replan', 'account:'], USAGE,
    static function (Cli $cli, array $opts): int {
    foreach (['party', 'channel', 'from', 'actor', 'run', 'account'] as $k) {
        if (is_array($opts[$k] ?? null) || (is_string($opts[$k] ?? null) && ($opts[$k] === '' || str_starts_with($opts[$k], '--')))) {
            throw new InvalidArgumentException("--{$k} needs one value");
        }
    }
    $run = is_string($opts['run'] ?? null) ? $opts['run'] : null;
    if (array_key_exists('cutover-replan', $opts)) {
        if ($run === null || isset($opts['party']) || isset($opts['channel']) || isset($opts['from']) || array_key_exists('unlink', $opts) || array_key_exists('apply', $opts)) {
            throw new InvalidArgumentException(USAGE);
        }
        $account = is_string($opts['account'] ?? null) ? (preg_match('/^[1-9][0-9]{0,9}$/D', $opts['account']) === 1 ? (int) $opts['account']
            : throw new InvalidArgumentException('--account is an account id')) : null;
        try {
            $n = (new PartyLink($cli->db))->cutoverReplan(Caller::system('link_delivery_party'), $run, $account);
        } catch (CwException $e) {
            $cli->error("refused ({$e->errorCode}): " . $e->getMessage());
            return Cli::PROBLEM;
        }
        fwrite(STDOUT, "cutover replan under the hold {$run} [{$cli->schema}]: {$n} allocations ended or added; the writes are still held\n");
        return Cli::OK;
    }
    if (array_key_exists('apply', $opts) && $run === null) {
        throw new InvalidArgumentException('--apply needs --run=<the run that holds the Royal Mail writes>');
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
        $r = (new PartyLink($cli->db))->link(Caller::system('link_delivery_party'), $party, $channel, $from, $apply, trim((string) $actor), $run);
    } catch (CwException $e) {
        $cli->error("refused ({$e->errorCode}): " . $e->getMessage());
        return Cli::PROBLEM;
    }
    $say = static fn (array $s): string => $s['channel'] === null ? 'no shop' : "{$s['channel']} from {$s['from']}";
    fwrite(STDOUT, "delivery party {$r['party']} [{$cli->schema}]: " . $say($r['before'])
        . ($r['result'] === 'same' ? ' (unchanged: nothing to do)' : ' -> ' . $say($r['after'])) . "\n"
        . ($r['result'] === 'same' ? '' : ($r['applied'] ? "applied ({$r['result']}); audited delivery_party.{$r['result']}; read back: " . $say($r['after'])
            . (($r['unpinned'] ?? 0) > 0 ? "; {$r['unpinned']} labels unpinned" : '') . "\nthe bills follow on the cutover replan (--cutover-replan --run=..., under the hold)"
            : 'dry run: nothing written; run again with --apply --run=<hold run>')) . "\n");
    return Cli::OK;
}, true, true));
