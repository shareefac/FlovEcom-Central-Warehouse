<?php

declare(strict_types=1);

/**
 * Builder A, swap release, the heavy once-only UPGRADE PATH, step 2 (the lead, 4 Dec 2026). Runs in a slot copy of the NEW release (a dev tool
 * of tests/perf/; never run by the release) as the admin login against cw_test_swapup ONLY, which step 1 (upgrade_fill.php in a
 * copy of 1ebf6492) built at 0091, filled at full size and used. Never resets it.
 *
 *  1. the NEW release's migrator (Schema\Migrator, as bin/migrate.php and install_cron.sh --migrate run it) applies 0092 + 0093: each
 *     statement's time (MySQL's session profile), and per big table its InnoDB table id and row versions before and after (the same id and
 *     one more version = changed in place, instantly; a copy would make a new table id);
 *  2. the swap bench's measurements on that upgraded schema (tests/perf/swap_bench.php's, which itself would rebuild the schema): peek, Count
 *     today's reads, the WHOLE Count today page through the UI kernel as a stock controller with its menu counts, not_on_shelf cancels (on the
 *     shelf: the rule + a mark; nothing on the shelf: only freed), the snapshot path (100 swap pairs against plain orders), and 400 swaps: the
 *     rule off + the re-work, --verify-off (in process and as bin/swap_rework.php), the rule on + the re-work.
 * Made-up rows only. Prints one JSON object.
 */

use CW\Availability;
use CW\Caller;
use CW\Counts\CountToday;
use CW\Db;
use CW\Documents\DocumentHandlers;
use CW\Profit\OrderSnapshots;
use CW\Profit\SaleSwaps;
use CW\Reservations;
use CW\Schema\Grants;
use CW\Schema\Migrator;
use CW\Staff\SecretBox;
use CW\Staff\StaffAdmin;
use CW\Staff\Totp;
use CW\Stock;
use CW\Tests\Support\KernelBrowser;
use CW\Tests\Support\RecordingStatement;
use CW\Tests\Support\TestDb;
use CW\Ui\Kernel;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
date_default_timezone_set('UTC');

$opt = ['reps' => 15, 'pairs' => 100, 'marks' => 1000, 'cancels' => 20];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--(reps|pairs|marks|cancels)=([0-9]{1,6})$/', $a, $m) === 1) {
        $opt[$m[1]] = (int) $m[2];
    } else {
        fwrite(STDERR, "usage: upgrade_new.php [--reps=N] [--pairs=N] [--marks=N] [--cancels=N]\n");
        exit(2);
    }
}
if (TestDb::name() !== 'cw_test_swapup') {
    fwrite(STDERR, "refused: only cw_test_swapup\n");
    exit(3);
}
$t0 = microtime(true);
// whatever happens later, what was measured so far is printed (the migration's numbers above all)
register_shutdown_function(static function () use (&$out): void {
    if (!isset($out['total_s'])) {
        echo json_encode(['UNFINISHED' => error_get_last()] + ($out ?? []), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
    }
});
$out = [];
$db = TestDb::db();
$schema = TestDb::name();
$out = ['schema' => $schema, 'opts' => $opt, 'before' => ['migrated_to' => (string) $db->value('SELECT MAX(version) FROM schema_migrations')]];
if ($out['before']['migrated_to'] !== '0091_reservation_revision.sql') {
    fwrite(STDERR, "refused: the schema is at {$out['before']['migrated_to']}, not 0091\n");
    exit(3);
}

// ---- 1. the migration ---------------------------------------------------------------------------------------------------------------
$tables = ['sale_line', 'sale_order', 'profit_day', 'stock_ledger', 'stock_balance', 'count_review'];
$inno = static function (Db $db) use ($schema, $tables): array {
    $o = [];
    foreach ($tables as $t) {
        $r = $db->one('SELECT TABLE_ID, TOTAL_ROW_VERSIONS FROM information_schema.INNODB_TABLES WHERE NAME = ?', ["{$schema}/{$t}"]);
        $o[$t] = ['table_id' => (int) ($r['TABLE_ID'] ?? 0), 'row_versions' => (int) ($r['TOTAL_ROW_VERSIONS'] ?? -1),
            'rows' => (int) $db->value("SELECT COUNT(*) FROM `{$t}`")];
    }
    return $o;
};
$out['before']['tables'] = $inno($db);
$out['mysql'] = (string) $db->value('SELECT VERSION()');
$mig = TestDb::connect();
$mig->pdo()->exec('SET SESSION profiling_history_size = 100');
$mig->pdo()->exec('SET SESSION profiling = 1');
// a second, independent source of each statement's time: performance_schema's statement history of the migrator's thread (when the server keeps it)
$thread = $db->value('SELECT THREAD_ID FROM performance_schema.threads WHERE PROCESSLIST_ID = ?', [(int) $mig->value('SELECT CONNECTION_ID()')]);
$out['ps_consumer_history_long'] = (string) ($db->value("SELECT ENABLED FROM performance_schema.setup_consumers WHERE NAME = 'events_statements_history_long'") ?? 'unknown');
$log = [];
$tm = microtime(true);
$done = (new Migrator($mig, Migrator::defaultDir(), static function (string $m) use (&$log): void {
    $log[] = $m;
}))->migrate();
$out['migration'] = ['applied' => $done, 'wall_ms' => round((microtime(true) - $tm) * 1000, 1), 'log' => $log];
$profiles = $mig->all('SHOW PROFILES');
$mig->pdo()->exec('SET SESSION profiling = 0');
$steps = [];
foreach ($profiles as $p) {
    $q = (string) preg_replace('/\s+/', ' ', (string) $p['Query']);
    if (preg_match('/^(CREATE TABLE|SET @cw_|PREPARE|EXECUTE|DEALLOCATE|INSERT INTO (app_setting|config_change|schema_migrations))/', $q) !== 1) {
        continue;
    }
    $steps[] = ['ms' => round((float) $p['Duration'] * 1000, 3), 'sql' => substr($q, 0, 110)];
}
$out['migration']['statements'] = $steps;
$out['migration']['profile_complete'] = count(array_filter($steps, static fn (array $x): bool => str_starts_with($x['sql'], 'EXECUTE cw_0092_'))) === 3;
$ps = [];
if ($thread !== null) {
    foreach ($db->all('SELECT TIMER_WAIT, SQL_TEXT FROM performance_schema.events_statements_history_long WHERE THREAD_ID = ? ORDER BY EVENT_ID', [(int) $thread]) as $r) {
        $q = (string) preg_replace('/\s+/', ' ', (string) $r['SQL_TEXT']);
        if (preg_match('/^(CREATE TABLE|SET @cw_|PREPARE|EXECUTE|DEALLOCATE|ALTER TABLE|INSERT INTO (app_setting|config_change|schema_migrations))/', $q) === 1) {
            $ps[] = ['ms' => round((int) $r['TIMER_WAIT'] / 1e9, 3), 'sql' => substr($q, 0, 110)];
        }
    }
}
$out['migration']['statements_performance_schema'] = $ps;
$out['migration']['durations_recorded'] = $db->all("SELECT version, duration_ms FROM schema_migrations WHERE version IN ('0092_swap_links.sql', '0093_cancel_reason.sql') ORDER BY version");
$out['after']['tables'] = $inno($db);
foreach (['sale_line', 'sale_order', 'profit_day'] as $t) {
    $b = $out['before']['tables'][$t];
    $a = $out['after']['tables'][$t];
    $out['after']['in_place'][$t] = $a['table_id'] === $b['table_id'] && $a['row_versions'] === $b['row_versions'] + 1 && $a['rows'] === $b['rows'];
}
$out['after']['migrated_to'] = (string) $db->value('SELECT MAX(version) FROM schema_migrations');

// ---- 2. the bench on the upgraded schema --------------------------------------------------------------------------------------------
$main = (int) $db->value("SELECT id FROM warehouse WHERE code = 'MAIN'");
$vpg = (int) $db->value("SELECT id FROM channel WHERE code = 'vapeandgo'");
$items = (int) $db->value('SELECT COUNT(*) FROM sku');
mt_srand(20261205);
// the open not_on_shelf marks a month of the new release makes (the bench's 1,000)
$cr = [];
for ($i = 1; $i <= $opt['marks']; $i++) {
    $sku = $i * 7 % $items + 1;
    $rep = ['at' => '2026-12-0' . mt_rand(1, 3) . ' 10:00:00.000000', 'channel_id' => $vpg, 'order_ref' => (string) (1500000 + $i), 'unit_id' => (string) (8800000 + $i),
        'on_hand' => 3, 'incoming' => 0];
    $cr[] = [$main, $sku, 'not_on_shelf', "{$vpg}:" . (1500000 + $i) . ':' . (8800000 + $i), json_encode(['times' => mt_rand(1, 3), 'first' => $rep, 'last' => $rep]),
        "not_on_shelf:{$main}:{$sku}", 'open', null];
}
foreach (array_chunk($cr, 500) as $chunk) {
    $db->exec('INSERT IGNORE INTO count_review (warehouse_id, sku_id, source, ref, detail, dedupe_key, status, resolved_at) VALUES '
        . implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, ?, ?, ?)')), array_merge(...$chunk));
}
unset($cr);
$db->all('ANALYZE TABLE count_review');
$rec = TestDb::connect();
$rec->pdo()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class, []]);
$time = static function (callable $fn, int $reps): array {
    $ms = [];
    $st = 0;
    for ($i = 0; $i < $reps; $i++) {
        RecordingStatement::$sql = [];
        $t = hrtime(true);
        $fn();
        $ms[] = (hrtime(true) - $t) / 1e6;
        $st = count(RecordingStatement::$sql);
    }
    sort($ms);
    return ['median_ms' => round($ms[intdiv(count($ms), 2)], 2), 'max_ms' => round(end($ms), 2), 'statements' => $st];
};
$per = static function (array $samples): array {
    if ($samples === []) {
        throw new \LogicException('no samples to time');
    }
    sort($samples);
    return ['n' => count($samples), 'median_ms' => round($samples[intdiv(count($samples), 2)], 2), 'max_ms' => round(end($samples), 2)];
};

// peek and Count today's reads
$ids = array_map(static fn (int $i): string => (string) (40000 + $i * 61 % $items + 1), range(1, 200));
$out['peek'] = $time(static fn () => (new Availability($rec))->peek($vpg, $ids), $opt['reps']);
$out['count_today_reads'] = $time(static function () use ($rec): void {
    $c = new CountToday($rec);
    $c->marks();
    $c->belowZero();
    $c->openCount();
}, $opt['reps']);
$out['count_today_reads']['marks_listed'] = count((new CountToday($db))->marks()['rows']);
$out['count_today_reads']['open_marks'] = (int) $db->value("SELECT COUNT(*) FROM count_review WHERE status = 'open' AND source = 'not_on_shelf'");
$out['count_today_reads']['below_total'] = (new CountToday($db))->belowZero()['total'];

// the whole Count today page through the UI kernel (the app login, a signed-in stock controller), with its menu counts
$config = TestDb::config();
$appUser = (string) $config->appDbUser();
Grants::apply($db, $schema, $appUser);
$app = Db::connect($config->dbApp()->withDatabase($schema));
$app->pdo()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class, []]);
$uiKey = (string) $config->get('ui_secret_key');
$box = SecretBox::fromBase64($uiKey);
$kernel = new Kernel(static fn (): Db => $app, static fn (): string => $uiKey, static function (string $m): void {
}, static fn (Db $d): array => DocumentHandlers::all($d));
$made = (new StaffAdmin($db))->create(Caller::system('bench'), 'k-stock-controller-bench@test.example', ['stock_controller'], $box, 'Stock controller bench');
$db->exec('UPDATE staff_user SET password_must_change = 0, totp_last_step = NULL WHERE id = ?', [$made['id']]);
parse_str((string) parse_url($made['otpauth'], PHP_URL_QUERY), $q);
$web = new KernelBrowser($kernel);
$login = $web->get('/ui/login');
$csrf = $login->form('/ui/login')['csrf'] ?? '';
$signed = $web->post('/ui/login', ['csrf' => $csrf, 'email' => $made['email'], 'password' => $made['password'],
    'code' => Totp::code((string) $q['secret'], intdiv(time(), Totp::PERIOD))]);
$out['count_today_page']['sign_in_status'] = $signed->status;
$status = null;
$page = null;
$out['count_today_page'] += $time(static function () use ($web, &$status, &$page): void {
    $page = $web->get('/ui/stock/count-today');
    $status = $page->status;
}, $opt['reps']);
$out['count_today_page']['status'] = $status;
$out['count_today_page']['bytes'] = strlen($page?->body ?? '');
$nav = [];
if ($page !== null && $status === 200) {
    $xp = new DOMXPath($page->dom());
    foreach ($xp->query('//nav[@aria-label="Main"]/ul[@class="nav"]/li/a[contains(concat(" ", @class, " "), " nav-item ")]') ?: [] as $a) {
        $label = trim((string) $xp->evaluate('string(span[@class="nav-label"])', $a));
        $count = trim((string) $xp->evaluate('string(span[contains(concat(" ", @class, " "), " count ")])', $a));
        $nav[$label] = (int) preg_replace('/[^0-9]/', '', $count);
    }
    $out['count_today_page']['rows_shown'] = (int) $xp->evaluate('count(//table//tbody/tr)');
}
$out['count_today_page']['menu_counts'] = $nav;

// not_on_shelf cancels: on the shelf (the rule as before + one Count today mark) and nothing on the shelf (only freed)
$stock = new Stock($rec);
$res = new Reservations($rec, $stock, static fn (): \DateTimeImmutable => new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
$site = Caller::channel($vpg, 'vapeandgo');
$k = 0;
$key = static function (string $p) use (&$k): string {
    return 'new-' . $p . '-' . (++$k);
};
// (items no reservation of step 1 holds, sold one unit to the item: not every 20th, which sells packs of 6)
$pick = static fn (string $shelf): array => array_map('intval', $db->column('SELECT b.sku_id FROM stock_balance b WHERE b.warehouse_id = ? AND ' . $shelf
    . ' AND b.sku_id % 20 <> 0 AND NOT EXISTS (SELECT 1 FROM reservation_unit u WHERE u.sku_id = b.sku_id) ORDER BY b.sku_id DESC LIMIT ' . $opt['cancels'], [$main]));
$cases = ['on_shelf' => $pick('b.on_hand > 5'), 'nothing_on_shelf' => $pick('b.on_hand <= 0')];
foreach ($cases as $case => $skus) {
    if (count($skus) < $opt['cancels']) {
        throw new \RuntimeException("not_on_shelf cancels, {$case}: only " . count($skus) . " items to sell, {$opt['cancels']} wanted");
    }
}
$marksBefore = (int) $db->value("SELECT COUNT(*) FROM count_review WHERE source = 'not_on_shelf'");
foreach ($cases as $case => $skus) {
    $ms = [];
    $st = [];
    $outcomes = [];
    foreach ($skus as $j => $sku) {
        $stock->setPolicy(Caller::staff(1), $sku, $case === 'on_shelf' ? 'strict' : 'backorder', $key('policy'));
        $ref = (string) ($case === 'on_shelf' ? 1900000 + $j : 1910000 + $j);
        $c = $res->commit($site, $ref, [['variant_id' => (string) (40000 + $sku), 'qty' => 1, 'unit_ids' => ["n{$ref}"]]], 'reserved', $key('commit'));
        if (!$c->ok()) {
            throw new \RuntimeException("commit {$case}: " . json_encode($c->body));
        }
        RecordingStatement::$sql = [];
        $t = hrtime(true);
        $x = $res->cancel($site, $ref, ["n{$ref}"], false, $key('cancel'), 'not_on_shelf');
        $ms[] = (hrtime(true) - $t) / 1e6;
        $st[] = count(RecordingStatement::$sql);
        if (!$x->ok()) {
            throw new \RuntimeException("cancel {$case}: " . json_encode($x->body));
        }
        $u = $x->body['units'][0] ?? [];
        $o = ($u['result'] ?? '?') . '|' . ($u['outcome'] ?? '-');
        $outcomes[$o] = ($outcomes[$o] ?? 0) + 1;
    }
    sort($st);
    $out['cancel_not_on_shelf'][$case] = $per($ms) + ['statements_median' => $st[intdiv(count($st), 2)] ?? 0, 'outcomes' => $outcomes];
}
$out['cancel_not_on_shelf']['marks_added'] = (int) $db->value("SELECT COUNT(*) FROM count_review WHERE source = 'not_on_shelf'") - $marksBefore;

// the snapshot path: swap pairs against plain orders of the same shape (as swap_bench.php)
$clock = static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-03 18:00:00', new \DateTimeZone('UTC'));
$svc = new OrderSnapshots($rec, $clock);
$body = static function (string $ref, array $lines, array $over = []): array {
    return $over + ['v' => 1, 'version' => 1000, 'order_no' => $ref, 'status' => 'completed', 'placed_at' => '2026-12-02T09:59:00Z', 'paid_at' => '2026-12-02T10:00:00Z',
        'gateway' => 'globalpay', 'currency' => 'GBP', 'parent_ref' => null, 'sub_of' => null, 'lines' => $lines,
        'delivery' => ['method_id' => '12', 'method' => null, 'charged_inc' => 399, 'refund_inc' => 0], 'order_refund_inc' => 0, 'grand_inc' => 1399, 'parcels' => []];
};
$line = static fn (string $id, int $variant, int $price, array $over = []): array => $over + ['line_id' => $id, 'variant_id' => (string) $variant, 'qty' => 1,
    'price_inc' => $price, 'discount_inc' => 0, 'cancelled' => false, 'refund_inc' => 0, 'free' => false];
$run = static function (callable $store): array {
    RecordingStatement::$sql = [];
    $t = hrtime(true);
    $store();
    return [(hrtime(true) - $t) / 1e6, count(RecordingStatement::$sql)];
};
$plain = ['ms' => [], 'st' => []];
$swapO = ['ms' => [], 'st' => []];
$swapS = ['ms' => [], 'st' => []];
$pairs = $opt['pairs'];
for ($i = 0; $i < $pairs; $i++) {
    $o = (string) (2000000 + 3 * $i);
    $s = (string) (2000000 + 3 * $i + 1);
    $p = (string) (2000000 + 3 * $i + 2);
    $va = 40001 + $i;
    $vb = 41001 + $i;
    [$ms, $st] = $run(static fn () => $svc->store($vpg, $p, $body($p, [$line("3{$p}", $va, 1000, ['cancelled' => true]), $line("4{$p}", $vb, 1200)]), 'api'));
    $plain['ms'][] = $ms;
    $plain['st'][] = $st;
    $origBody = $body($o, [$line("1{$o}", $va, 1000, ['cancelled' => true]), $line("2{$o}", $vb, 1200)]);
    $subBody = $body($s, [$line("1{$s}", $vb, 0, ['free' => true, 'replaces' => ["1{$o}"], 'reason' => 'not_on_shelf'])],
        ['sub_of' => $o, 'gateway' => 'office', 'grand_inc' => 0, 'paid_at' => '2026-12-02T15:00:00Z', 'delivery' => null]);
    foreach ($i % 2 === 0 ? [[$o, $origBody, 'o'], [$s, $subBody, 's']] : [[$s, $subBody, 's'], [$o, $origBody, 'o']] as [$ref, $b, $kind]) {
        [$ms, $st] = $run(static fn () => $svc->store($vpg, $ref, $b, 'api'));
        if ($kind === 'o') {
            $swapO['ms'][] = $ms;
            $swapO['st'][] = $st;
        } else {
            $swapS['ms'][] = $ms;
            $swapS['st'][] = $st;
        }
    }
}
$med = static function (array $v): int {
    sort($v);
    return (int) ($v[intdiv(count($v), 2)] ?? 0);
};
$out['snapshot'] = ['plain_order' => $per($plain['ms']) + ['statements_median' => $med($plain['st'])],
    'swap_original' => $per($swapO['ms']) + ['statements_median' => $med($swapO['st'])],
    'swap_sub_order' => $per($swapS['ms']) + ['statements_median' => $med($swapS['st'])],
    'resolved_links' => (int) $db->value('SELECT COUNT(*) FROM sale_swap WHERE resolved = 1')];

// 400 swaps: the way back (rule off, re-work, verify) and forward again
for ($i = $pairs; $i < 4 * $pairs; $i++) {
    $o = (string) (2000000 + 3 * $i);
    $s = (string) (2000000 + 3 * $i + 1);
    $svc->store($vpg, $o, $body($o, [$line("1{$o}", 40001 + $i % 1000, 1000, ['cancelled' => true])]), 'api');
    $svc->store($vpg, $s, $body($s, [$line("1{$s}", 41001 + $i % 1000, 0, ['free' => true, 'replaces' => ["1{$o}"], 'reason' => 'not_on_shelf'])],
        ['sub_of' => $o, 'gateway' => 'office', 'grand_inc' => 0, 'paid_at' => '2026-12-02T15:00:00Z', 'delivery' => null]), 'api');
}
$out['swaps']['links'] = (int) $db->value('SELECT COUNT(*) FROM sale_swap');
$out['swaps']['resolved'] = (int) $db->value('SELECT COUNT(*) FROM sale_swap WHERE resolved = 1');
$rework = static function () use ($db, $clock): array {
    $t = microtime(true);
    $after = null;
    $n = 0;
    $busy = 0;
    do {
        $r = SaleSwaps::reworkAll($db, new OrderSnapshots($db, $clock), $after, SaleSwaps::REWORK_MAX, true);
        $n += $r['reworked'];
        $busy += $r['busy'];
        $after = $r['next'];
    } while ($after !== null);
    return ['orders' => $n, 'busy' => $busy, 'seconds' => round(microtime(true) - $t, 1), 'resolved_after' => (int) $db->value('SELECT COUNT(*) FROM sale_swap WHERE resolved = 1')];
};
$cli = static function (string ...$args) use ($schema): array {
    $root = dirname(__DIR__, 2);
    $t = microtime(true);
    $p = proc_open([PHP_BINARY, '-d', 'memory_limit=512M', "{$root}/bin/swap_rework.php", '--db=' . $schema, '--admin', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    $o = (string) stream_get_contents($pipes[1]);
    $e = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($p);
    return ['exit' => $code, 'seconds' => round(microtime(true) - $t, 2), 'last' => trim((string) preg_replace('/^\S+ \S+ \[[^]]+\] /m', '', implode("\n", array_slice(explode("\n", trim($o . "\n" . $e)), -3))))];
};
$db->exec("UPDATE app_setting SET value_json = JSON_QUOTE('off') WHERE setting_key = 'profit.swap_rule'");
$out['swaps']['rework_off'] = $rework();
$t = microtime(true);
$v = SaleSwaps::verifyOff($db);
$out['swaps']['verify_off_in_process'] = $v + ['seconds' => round(microtime(true) - $t, 2)];
$out['swaps']['verify_off_cli'] = $cli('--verify-off');
$db->exec("UPDATE app_setting SET value_json = JSON_QUOTE('on') WHERE setting_key = 'profit.swap_rule'");
$out['swaps']['rework_on'] = $rework();
$out['total_s'] = round(microtime(true) - $t0, 1);
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
