<?php

declare(strict_types=1);

/**
 * A Royal Mail bill read on the server (delivery cost, phase 1; docs/decisions.md DL52-DL55, DL70; CW\Profit\RoyalMailBills): what the screen's
 * upload would store, checked first. Prints the bill's top (account, number, days, net / VAT / gross, rows) and where its money would go
 * (per destination and shop, party or reason); never a row's content. Also the way to prove a new account's first bill ties by the day rule
 * before it is switched on (bin/carrier_account.php).
 *
 *   php bin/rm_bill.php --file=<saved page or pasted text> --account=<account number> [--upload | --replace=<bill id>] [--hold-sec=<N>]
 *   php bin/rm_bill.php --undo=<bill id> [--hold-sec=<N>]
 *
 *   --hold-sec  a bill too big for the standard hold of its orders' guards (2.5 s: every Store of it says "an order of this bill is being
 *               stored right now"): its ONE store may hold them up to N whole seconds (5 to 60; DL92, CW\Profit\GuardHold). Only with --upload,
 *               --replace or --undo. Meanwhile a snapshot of one of its orders is worked out by the next minute's run (never lost) and other delivery
 *               writes wait, then say busy: run it at a quiet hour. Says how long they were held. Without it: the standard hold, as always.
 *   --undo      "Undo this upload" of a live Royal Mail bill from the server (RoyalMailBills::undo): its guarded write is as big as its store,
 *               so a bill stored with --hold-sec is undone with it too (the screen's Undo of it stays busy). Nothing else.
 *
 * Who it writes as: system:delivery_cli; with --hold-sec system:rm_bill_long (GuardHold::JOB: the only job that may make and use a long hold).
 * The hold is a deadline: no statement of the write starts more than N seconds after its first guard attempt (all its tries); one running
 * then is not cut short (the guards are let go when it ends).
 *
 * Exit codes: 0 done (a check that finds another run of the tool holding its lock: skipped, 0) · 1 refused (the reason printed; nothing
 * written) · 2 usage · 3 cannot run · 4 not run: an --upload, --replace or --undo found another run of the tool holding its lock (nothing
 * read or written; run it again).
 */

use CW\Caller;
use CW\CwException;
use CW\Ops\Cli;
use CW\Profit\DpdInvoiceFile;
use CW\Profit\GuardHold;
use CW\Profit\RoyalMailBills;

require dirname(__DIR__) . '/vendor/autoload.php';

exit(Cli::main('rm_bill', ['file:', 'account:', 'upload', 'replace:', 'hold-sec:', 'undo:'],
    "usage: php bin/rm_bill.php --file=<path> --account=<account number> [--upload | --replace=<bill id>] [--hold-sec=<5-60>]\n"
    . '       php bin/rm_bill.php --undo=<bill id> [--hold-sec=<5-60>]',
    static function (Cli $cli, array $opts): int {
        // a longer hold of the order guards (DL92): whole seconds in GuardHold's range, for a write only; refused before anything is read
        $hold = null;
        if (array_key_exists('hold-sec', $opts)) {
            $sec = $opts['hold-sec'];
            if (!is_string($sec) || preg_match('/^[1-9][0-9]?$/D', $sec) !== 1 || (int) $sec < GuardHold::LONG_MIN_SEC || (int) $sec > GuardHold::LONG_MAX_SEC) {
                throw new InvalidArgumentException(sprintf('--hold-sec must be a whole number of seconds from %d to %d', GuardHold::LONG_MIN_SEC, GuardHold::LONG_MAX_SEC));
            }
            if (!array_key_exists('upload', $opts) && !array_key_exists('replace', $opts) && !array_key_exists('undo', $opts)) {
                throw new InvalidArgumentException('--hold-sec goes with --upload, --replace or --undo: a check writes nothing');
            }
            $hold = GuardHold::long(Caller::system(GuardHold::JOB), (int) $sec);
        }
        // who writes: the long hold's own job, or the tool as always
        $caller = Caller::system($hold === null ? 'delivery_cli' : GuardHold::JOB);
        // One run at a time (the job's lock, taken here, not by Cli::main: a write asked for by hand that finds it held says so and exits 4, never
        // "skipped" with 0; the final Astra review of DL92, Medium). A check keeps its old answer.
        if (!$cli->tryLock()) {
            if (array_key_exists('upload', $opts) || array_key_exists('replace', $opts) || array_key_exists('undo', $opts)) {
                $cli->error('not run: another run of this tool holds its lock; nothing was read or written (run it again in a minute)');
                return Cli::BUSY;
            }
            $cli->log('skipped: another run of this job holds its lock');
            return Cli::OK;
        }
        // the undo of a live bill: no file, no account (the bill names its own); nothing else on the line
        if (array_key_exists('undo', $opts)) {
            $undo = $opts['undo'];
            if (!is_string($undo) || preg_match('/^[1-9][0-9]{0,17}$/D', $undo) !== 1) {
                throw new InvalidArgumentException('--undo must be a bill id');
            }
            foreach (['file', 'account', 'upload', 'replace'] as $other) {
                if (array_key_exists($other, $opts)) {
                    throw new InvalidArgumentException("--undo undoes a live bill by its id: --{$other} is not given with it");
                }
            }
            $inv = $cli->db->one("SELECT i.invoice_no, i.account FROM carrier_invoice i JOIN carrier c ON c.code = i.carrier AND c.family = 'pooled' WHERE i.id = ?",
                [(int) $undo]);
            if ($inv === null) {
                $cli->error("there is no Royal Mail bill {$undo}: nothing was changed");
                return Cli::PROBLEM;
            }
            if ($hold !== null) {
                $cli->log(sprintf('undoing with a longer hold of the order guards: no new statement after %d s (DL92)', (int) $hold->holdSec));
            }
            $rm = new RoyalMailBills($cli->db);
            try {
                $rm->undo($caller, (int) $undo, null, $hold);
            } catch (CwException $e) {
                $cli->error($e->getMessage());
                return Cli::PROBLEM;
            }
            $cli->log("Royal Mail account {$inv['account']} bill {$inv['invoice_no']} (bill id {$undo}) undone: it counts nowhere now");
            if ($hold !== null) {
                $cli->log(sprintf('the order guards were held %.1f s (deadline %d s)', (float) $rm->lastHeldSec(), (int) $hold->holdSec));
            }
            return Cli::OK;
        }
        $file = $opts['file'] ?? null;
        if (!is_string($file) || $file === '' || !is_file($file)) {
            throw new InvalidArgumentException('--file must name a file');
        }
        $no = is_string($opts['account'] ?? null) ? $opts['account'] : null;
        $account = $no === null ? null : $cli->db->value("SELECT a.id FROM carrier_account a JOIN carrier c ON c.code = a.carrier AND c.family = 'pooled' WHERE a.account_no = ?",
            [$no]);
        if ($account === null) {
            throw new InvalidArgumentException('--account must be the number of a Royal Mail account CW has');
        }
        $replace = $opts['replace'] ?? null;
        if ($replace !== null && (!is_string($replace) || preg_match('/^[1-9][0-9]{0,17}$/D', $replace) !== 1)) {
            throw new InvalidArgumentException('--replace must be a bill id');
        }
        if ($replace !== null && array_key_exists('upload', $opts)) {
            throw new InvalidArgumentException('--upload stores a new bill and --replace a corrected file of one: give one of them');
        }
        $bytes = (string) file_get_contents($file);
        $rm = new RoyalMailBills($cli->db);
        try {
            $p = $rm->preview((int) $account, $bytes);
        } catch (CwException $e) {
            $cli->error($e->getMessage());
            return Cli::PROBLEM;
        }
        $cli->log(sprintf('Royal Mail account %s (%s) bill %s of %s: %s to %s, %d rows, net %s, VAT %s, gross %s (the rows add up to them); fingerprint %s',
            $p['account'], $p['state'], $p['invoice_no'], $p['invoice_date'], $p['period_from'], $p['period_to'], $p['rows'], DpdInvoiceFile::gbp($p['net']),
            DpdInvoiceFile::gbp($p['vat']), DpdInvoiceFile::gbp($p['gross']), $p['sha256']));
        foreach ($p['where'] as $k => $pence) {
            [$dest, $ch, $party, $reason, $line] = explode('|', $k);
            $who = $ch !== '' ? (string) $cli->db->value('SELECT name FROM channel WHERE id = ?', [(int) $ch])
                : ($party !== '' ? (string) $cli->db->value('SELECT name FROM delivery_party WHERE id = ?', [(int) $party]) : $reason);
            $cli->log(sprintf('  %-13s %-28s %12s', $dest . ($line !== '' ? ' (day line)' : ''), $who, DpdInvoiceFile::gbp($pence)));
        }
        // the "needs a look" of its days (DL86 7): counts only, never a parcel or a label named here
        $red = count(array_filter($p['look'] ?? [], static fn (array $i): bool => $i['red']));
        $cli->log(sprintf('needs a look: %d (%d red: billed more than labels by more than the setting)', count($p['look'] ?? []), $red));
        if ($p['live_id'] !== null) {
            $cli->log($p['same_file'] ? "this very bill is live already as bill id {$p['live_id']}" : "a bill of this number is live already (id {$p['live_id']}): --replace={$p['live_id']} loads this one in its place");
        }
        if (!array_key_exists('upload', $opts) && $replace === null) {
            $cli->log('checked only: nothing written (--upload stores it)');
            return Cli::OK;
        }
        if ($hold !== null) {
            $cli->log(sprintf('storing with a longer hold of the order guards: no new statement after %d s (DL92)', (int) $hold->holdSec));
        }
        try {
            $r = $replace === null ? $rm->upload($caller, (int) $account, $bytes, $hold) : $rm->replace($caller, (int) $replace, $bytes, $hold);
        } catch (CwException $e) {
            $cli->error($e->getMessage());
            return Cli::PROBLEM;
        }
        $cli->log($r['result'] === 'same' ? "this very bill is loaded already (bill id {$r['invoice_id']}): nothing changed" : "stored as bill id {$r['invoice_id']}");
        if ($hold !== null && $r['result'] === 'stored') {
            $cli->log(sprintf('the order guards were held %.1f s (deadline %d s)', (float) $rm->lastHeldSec(), (int) $hold->holdSec));
        }
        return Cli::OK;
    }, false, true));
