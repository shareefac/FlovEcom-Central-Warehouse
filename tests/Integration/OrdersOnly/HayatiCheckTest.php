<?php

declare(strict_types=1);

namespace CW\Tests\Integration\OrdersOnly;

use CW\Caller;
use CW\Tests\Support\StockTestCase;
use CW\Tests\Support\TestDb;

/**
 * CW-1145 (docs/decisions.md HY13; PLAN v3 4.2, 4.4, 7.3, 8): bin/hayati_check.php end to end, as the go-live kit runs it (a process, the
 * admin login on this slot's schema): the item codes a commit could not link, the manifest against CW's units and ledger (equal: `ok`;
 * one unit more, a parcel missing: the differences, exit 1, no `ok`), the per-item totals and the finance fingerprint (PLAN 4.4). The
 * stock is made by the engine (commit, ship) with the Hayati channel, never by an INSERT. Read only: the ledger is the same after.
 */
final class HayatiCheckTest extends StockTestCase
{
    /** @var list<string> */
    private array $files = [];
    private ?string $scratchDir = null;

    protected function tearDown(): void
    {
        foreach ($this->files as $f) {
            @unlink($f);
        }
        if ($this->scratchDir !== null) {
            \CW\Tests\Support\MigrationFixture::drop('m89f', $this->scratchDir);
        }
        parent::tearDown();
    }

    /** @return array{code: int, out: string, err: string} the standalone tool at $path with --release = this tree */
    private static function tool(string $path, string ...$args): array
    {
        $root = dirname(__DIR__, 3);
        $p = proc_open([PHP_BINARY, '-d', 'memory_limit=256M', $path, "--release={$root}", '--admin', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, sys_get_temp_dir());
        self::assertIsResource($p);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return ['code' => proc_close($p), 'out' => $out, 'err' => $err];
    }

    /** @return array{code: int, out: string, err: string} */
    private static function cli(string ...$args): array
    {
        $root = dirname(__DIR__, 3);
        $p = proc_open([PHP_BINARY, '-d', 'memory_limit=256M', "{$root}/bin/hayati_check.php", '--admin', '--db=' . TestDb::name(), ...$args],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        self::assertIsResource($p);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return ['code' => proc_close($p), 'out' => $out, 'err' => $err];
    }

    /** @param list<string> $cmd @return array{code: int, out: string, err: string} */
    private static function proc(array $cmd): array
    {
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        self::assertIsResource($p);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return ['code' => proc_close($p), 'out' => $out, 'err' => $err];
    }

    /** @return array<string, mixed> the JSON object before the final line */
    private static function json(string $out): array
    {
        $body = preg_replace('/\nok\n$/D', "\n", $out);
        $d = json_decode((string) $body, true);
        self::assertIsArray($d, 'one JSON object: ' . substr($out, 0, 400));
        return $d;
    }

    private function file(string $content): string
    {
        $f = (string) tempnam(sys_get_temp_dir(), 'hycheck');
        file_put_contents($f, $content);
        $this->files[] = $f;
        return $f;
    }

    private function hayati(): Caller
    {
        $c = $this->site('hayativapes', 'shadow');
        self::$db->exec("UPDATE channel SET kind = 'orders_only', name = 'Hayati Vapes' WHERE id = ?", [$c->channelId]);
        return $c;
    }

    private static function code(int $sku): string
    {
        return (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$sku]);
    }

    public function testTheCodesACommitCouldNotLink(): void
    {
        $this->hayati();
        $vb = $this->site('vapebig');
        $a = $this->item('strict', 1);
        $kept = $this->item('strict', 1);
        $old = $this->item('strict');
        self::$db->exec('UPDATE sku SET merged_into_sku_id = ? WHERE id = ?', [$kept, $old]);
        $own = $this->item('strict', 1);
        self::$db->exec("INSERT INTO item_owner (sku_id, channel_id, from_at, add_reason, added_actor, added_at) VALUES (?, ?, '2026-11-01 00:00:00', 'own', 'test', "
            . "'2026-11-01 00:00:00')", [$own, $vb->channelId]);
        $r = self::cli('--codes-file=' . $this->file(implode("\n", [self::code($a), self::code($old), 'CW-999999', self::code($own), '', 'not a code']) . "\n"));
        self::assertSame(0, $r['code'], $r['err']);
        self::assertStringEndsWith("\nok\n", $r['out']);
        $d = self::json($r['out']);
        self::assertSame(['hayativapes', 'codes-file', 5, 2, false], [$d['channel'], $d['check'], $d['codes'], $d['linkable'], $d['all_linkable']]);
        self::assertEqualsCanonicalizing([['code' => 'CW-999999', 'reason' => 'unknown_item'], ['code' => self::code($own), 'reason' => 'own_item'],
            ['code' => 'not a code', 'reason' => 'unknown_item']], $d['not_linkable']);
        self::assertSame([['code' => self::code($old), 'kept' => self::code($kept)]], $d['merged']);
        // not an orders_only channel: refused, never `ok`
        $r = self::cli('--channel=vapebig', '--totals');
        self::assertSame(1, $r['code']);
        self::assertStringNotContainsString('ok', $r['out']);
        self::assertStringContainsString('not_orders_only', $r['err']);
    }

    public function testTheManifestAgainstCwsUnitsAndLedgerAndTheTotals(): void
    {
        $hy = $this->hayati();
        $a = $this->item('strict', 10);
        $b = $this->item('strict', 10);
        [$ca, $cb] = [self::code($a), self::code($b)];
        // order 700: line 1 = 2 x A held; line 2 = 1 x B sent in parcel 9; order 701: line 1 = 1 x A sent in parcel 10 counted after (pre_count)
        $this->ok($this->commit($hy, 'W700.1', [self::line($ca, 'W700.1.1', 'W700.1.2'), self::line($cb, 'W700.2.1')], 'unreserved'));
        $this->ok($this->res->ship($hy, 'W700.1', ['W700.2.1'], '2026-09-26T10:00:00Z', $this->key('ship'), 'wpa:9'));
        $this->ok($this->commit($hy, 'W701.1', [self::line($ca, 'W701.1.1')], 'unreserved'));
        $this->book('count', $a, 8, 'MAIN', '2026-09-26T11:00:00Z');
        $this->ok($this->res->ship($hy, 'W701.1', ['W701.1.1'], '2026-09-26T10:30:00Z', $this->key('ship'), 'wpa:10'));
        $manifest = ['channel' => 'hayativapes',
            'orders' => [['woo_order_id' => 700, 'lines' => [['line_id' => 1, 'item' => $ca, 'units' => 2]]]],
            'parcels' => [['parcel_id' => 9, 'woo_order_id' => 700, 'note' => 'wpa:9', 'rows' => [['row_id' => 90, 'line_id' => 2, 'item' => $cb]]],
                ['parcel_id' => 10, 'woo_order_id' => 701, 'note' => 'wpa:10', 'rows' => [['row_id' => 100, 'line_id' => 1, 'item' => $ca]]]],
            'undecided' => []];
        $ledger = $this->ledgerCount();
        $r = self::cli('--manifest=' . $this->file((string) json_encode($manifest)));
        self::assertSame(0, $r['code'], $r['out'] . $r['err']);
        self::assertStringEndsWith("\nok\n", $r['out']);
        $d = self::json($r['out']);
        self::assertSame([true, [], 2, 2], [$d['ok'], $d['differences'], $d['units_held'], $d['units_shipped']]);
        self::assertSame([['parcel' => '10', 'unit_id' => 'W701.1.1', 'item' => $ca]], $d['pre_count'], 'the pre_count dispatch, for the count review');
        self::assertSame($ledger, $this->ledgerCount(), 'read only');

        // the manifest holds 3, CW 2; and a parcel CW has is missing from it: differences, exit 1, no ok
        $manifest['orders'][0]['lines'][0]['units'] = 3;
        array_pop($manifest['parcels']);
        $r = self::cli('--manifest=' . $this->file((string) json_encode($manifest)));
        self::assertSame(1, $r['code']);
        self::assertStringNotContainsString("\nok\n", $r['out']);
        $d = self::json($r['out']);
        self::assertFalse($d['ok']);
        self::assertContains("order 700 line 1 item {$ca}: CW holds 2, the manifest 3", $d['differences']);
        self::assertContains('CW has 1 units taken off with the note wpa:10, which no manifest parcel or label after the pin explains', $d['differences']);

        $r = self::cli('--totals');
        self::assertSame(0, $r['code'], $r['err']);
        $t = self::json($r['out']);
        self::assertSame([2, 2, 1], [$t['allocated'], $t['shipped'], $t['pre_count_rows']]);

        // a broken manifest is refused whole
        $r = self::cli('--manifest=' . $this->file('{"orders": [{"woo_order_id": "seven"}]}'));
        self::assertSame(1, $r['code']);
        self::assertStringContainsString('bad_manifest', $r['err']);
    }

    /**
     * A3 + Codex final #3: a pinned cut (the dry run's time) and the SHOP's own events after it: only what a post-pin event explains is listed
     * apart (woo_paid_at per order, label_at per parcel, at most the units each names); CW's own times explain nothing; a pre-pin order or
     * parcel the manifest misses, or units beyond an event, are differences.
     */
    public function testTheManifestsPinnedCutTakesOnlyWhatTheShopsEventsExplain(): void
    {
        $hy = $this->hayati();
        $a = $this->item('strict', 10);
        $b = $this->item('strict', 10);
        [$ca, $cb] = [self::code($a), self::code($b)];
        $at = fn (string $t) => $this->now = new \DateTimeImmutable("2026-09-26 {$t}:00", new \DateTimeZone('UTC'));
        // all committed by the backfill at 14:00 (CW's times are the backfill's): 700 (in the manifest, 2 held), 701 (sent 10:30, its parcel
        // missing from the manifest), 702 (paid 13:00 by its event), 703 (no event), 704 (event paid 11:00, before the pin), 705 (event names 1 of its 2)
        $at('14:00');
        $this->ok($this->commit($hy, 'W700.1', [self::line($ca, 'W700.1.1', 'W700.1.2')], 'unreserved'));
        $this->ok($this->commit($hy, 'W701.1', [self::line($ca, 'W701.1.1')], 'unreserved'));
        $this->ok($this->commit($hy, 'W702.1', [self::line($cb, 'W702.1.1')], 'unreserved'));
        $this->ok($this->commit($hy, 'W703.1', [self::line($cb, 'W703.1.1')], 'unreserved'));
        $this->ok($this->commit($hy, 'W704.1', [self::line($cb, 'W704.1.1')], 'unreserved'));
        $this->ok($this->commit($hy, 'W705.1', [self::line($cb, 'W705.1.1', 'W705.1.2')], 'unreserved'));
        $this->ok($this->res->ship($hy, 'W701.1', ['W701.1.1'], '2026-09-26T10:30:00Z', $this->key('ship'), 'wpa:10'));
        $this->ok($this->res->ship($hy, 'W700.1', ['W700.1.1'], '2026-09-26T13:30:00Z', $this->key('ship'), 'wpa:11'));
        $manifest = ['channel' => 'hayativapes', 'pinned_at' => '2026-09-26T12:00:00Z',
            'orders' => [['woo_order_id' => 700, 'lines' => [['line_id' => 1, 'item' => $ca, 'units' => 2]]]], 'parcels' => [], 'undecided' => [],
            'events' => [
                'orders' => [['woo_order_id' => 702, 'woo_paid_at' => '2026-09-26T13:00:00Z', 'lines' => [['line_id' => 1, 'item' => $cb, 'units' => 1]]],
                    ['woo_order_id' => 704, 'woo_paid_at' => '2026-09-26T11:00:00Z', 'lines' => [['line_id' => 1, 'item' => $cb, 'units' => 1]]],
                    ['woo_order_id' => 705, 'woo_paid_at' => '2026-09-26T13:10:00Z', 'lines' => [['line_id' => 1, 'item' => $cb, 'units' => 1]]]],
                'parcels' => [['note' => 'wpa:11', 'woo_order_id' => 700, 'label_at' => '2026-09-26T13:25:00Z', 'rows' => [['line_id' => 1, 'item' => $ca]]]],
            ]];
        $r = self::cli('--manifest=' . $this->file((string) json_encode($manifest)));
        self::assertSame(1, $r['code'], $r['out']);
        $d = self::json($r['out']);
        self::assertSame('2026-09-26T12:00:00.000000Z', $d['pinned_at']);
        self::assertEqualsCanonicalizing([
            "order 703 line 1 item {$cb}: CW holds 1 units the manifest does not hold and no payment after the pin explains",
            "order 704 line 1 item {$cb}: CW holds 1 units the manifest does not hold and no payment after the pin explains",
            "order 705 line 1 item {$cb}: CW holds 1 units the manifest does not hold and no payment after the pin explains",
            'CW has 1 units taken off with the note wpa:10, which no manifest parcel or label after the pin explains',
        ], $d['differences'], 'order 700 is as it stood at the pin: 1 held + 1 taken off by the explained wpa:11');
        self::assertSame([['woo_order_id' => 702, 'woo_paid_at' => '2026-09-26T13:00:00.000000Z', 'units' => 1, 'items' => [$cb => 1]],
            ['woo_order_id' => 705, 'woo_paid_at' => '2026-09-26T13:10:00.000000Z', 'units' => 1, 'items' => [$cb => 1]]], $d['after_pin']['orders']);
        self::assertSame([['note' => 'wpa:11', 'label_at' => '2026-09-26T13:25:00.000000Z', 'units' => 1, 'items' => [$ca => 1]]], $d['after_pin']['parcels']);
        // the pin on the command line wins and an --events file replaces the manifest's: at 09:00 the 11:00 payment of 704 is after it; 703 and
        // 701's parcel have no event: still differences
        $events = $manifest['events'];
        $events['parcels'][] = ['note' => 'wpa:10', 'woo_order_id' => 701, 'label_at' => '2026-09-26T10:20:00Z', 'rows' => [['line_id' => 1, 'item' => $ca]]];
        $r = self::cli('--manifest=' . $this->file((string) json_encode($manifest)), '--pinned-at=2026-09-26T09:00:00Z', '--events=' . $this->file((string) json_encode($events)));
        $d = self::json($r['out']);
        self::assertEqualsCanonicalizing([
            "order 703 line 1 item {$cb}: CW holds 1 units the manifest does not hold and no payment after the pin explains",
            "order 705 line 1 item {$cb}: CW holds 1 units the manifest does not hold and no payment after the pin explains",
        ], $d['differences']);
        self::assertSame([702, 704, 705], array_column($d['after_pin']['orders'], 'woo_order_id'));
        self::assertSame(['wpa:10', 'wpa:11'], array_column($d['after_pin']['parcels'], 'note'));
        // without events nothing is after the pin, whatever CW's own times say
        unset($manifest['events']);
        $d = self::json(self::cli('--manifest=' . $this->file((string) json_encode($manifest)))['out']);
        self::assertSame([], $d['after_pin']['orders']);
        self::assertSame([], $d['after_pin']['parcels']);
        self::assertCount(7, $d['differences'], "702, 703, 704, 705, wpa:10, wpa:11 and order 700 (1 held, the manifest 2)");
        // --totals covers every unit
        $t = self::json(self::cli('--totals')['out']);
        self::assertSame([6, 2], [$t['allocated'], $t['shipped']]);
        // an event time that is no time refuses the file
        $bad = $manifest + ['events' => ['orders' => [['woo_order_id' => 702, 'woo_paid_at' => 'today', 'lines' => []]], 'parcels' => []]];
        $r = self::cli('--manifest=' . $this->file((string) json_encode($bad)));
        self::assertSame(1, $r['code']);
        self::assertStringContainsString('bad_manifest', $r['err']);
    }

    /**
     * R1 (Codex #12) + final #1: the BEFORE baseline is taken on the release live then, before 0089 exists: tools/finance_fingerprint.php with
     * the release's own class file src/Ops/FinanceFingerprint.php copied beside it prints the SAME bytes as bin/finance_fingerprint.php and
     * bin/hayati_check.php --finance (one class), and says the class file's sha256; neither file names anything of 0089; it runs on a schema
     * migrated only to 0088.
     */
    public function testTheStandaloneBaselinePrintsTheSameBytesFromAnyFolderAndNeedsNo0089(): void
    {
        $this->site('vapeandgo');
        $this->site('electrofag');
        $root = dirname(__DIR__, 3);
        $runner = "{$root}/tools/finance_fingerprint.php";
        $class = "{$root}/src/Ops/FinanceFingerprint.php";
        foreach ([$runner, $class] as $f) {
            self::assertFileExists($f);
            // its CODE (comments aside) names nothing of this release: no class, no table, no column of 0089
            $code = implode('', array_map(static fn (mixed $t): string => is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $t[1]) : $t,
                token_get_all((string) file_get_contents($f))));
            self::assertDoesNotMatchRegularExpression('/ChannelKind|OrdersOnly|orders_only|\\bkind\\b/', $code, basename($f) . ': nothing of this release');
        }
        $after = self::cli('--finance', '--from=2026-10-01', '--to=2026-11-29');
        self::assertSame(0, $after['code'], $after['err']);
        $bin = self::proc([PHP_BINARY, "{$root}/bin/finance_fingerprint.php", '--admin', '--db=' . TestDb::name(), '--from=2026-10-01', '--to=2026-11-29']);
        self::assertSame(hash('sha256', $after['out']), hash('sha256', $bin['out']), 'bin/finance_fingerprint.php: the same bytes');
        // the kit's copy: the runner and the class file side by side in a folder of their own
        $dir = sys_get_temp_dir() . '/cw-hybase-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        copy($runner, "{$dir}/finance_fingerprint.php");
        copy($class, "{$dir}/FinanceFingerprint.php");
        $this->files[] = "{$dir}/finance_fingerprint.php";
        $this->files[] = "{$dir}/FinanceFingerprint.php";
        foreach ([$runner, "{$dir}/finance_fingerprint.php"] as $path) {
            $r = self::tool($path, '--db=' . TestDb::name(), '--from=2026-10-01', '--to=2026-11-29');
            self::assertSame(0, $r['code'], $path . ': ' . $r['err']);
            self::assertSame(hash('sha256', $after['out']), hash('sha256', $r['out']), "{$path}: byte for byte the output of hayati_check.php --finance");
            self::assertStringContainsString('code ' . hash_file('sha256', $class), $r['err'], 'it says which class file printed');
        }
        // a schema before 0089 (as production is before S1): it runs and prints the same shape
        [, $this->scratchDir] = \CW\Tests\Support\MigrationFixture::upTo('m89f', '0088_owner_view.sql');
        $r = self::tool("{$dir}/finance_fingerprint.php", '--db=' . \CW\Tests\Support\MigrationFixture::schema('m89f'), '--from=2026-10-01', '--to=2026-11-29');
        self::assertSame(0, $r['code'], $r['err']);
        self::assertStringEndsWith("\nok\n", $r['out']);
        self::assertSame(['check', 'from', 'to', 'paypal_forms', 'paypal_txn', 'profit_day', 'profit_item_day', 'owner_day_fact', 'gp_fee_order', 'delivery_party',
            'rm_allocation'], array_keys(self::json($r['out'])));
        self::assertSame(2, self::tool("{$dir}/finance_fingerprint.php", '--release=/nonexistent', '--db=' . TestDb::name())['code'], 'a second --release is a usage error');
        @rmdir($dir);
    }

    /** Codex final #18: a GBP 10 change in any figure the profit pages read (fee_other, fee_cost, gp_fee, delivery_cost, a card fee, a PayPal allocation, the Dashboard's daily facts) moves the fingerprint. */
    public function testATenPoundChangeInAnyProfitFigureMovesTheFingerprint(): void
    {
        $vpg = $this->site('vapeandgo');
        $this->site('electrofag');
        $ch = $vpg->channelId;
        $sku = $this->item('strict', 1);
        $day = '2026-11-10';
        self::$db->exec("INSERT INTO profit_day (channel_id, day, orders, units, sale_ex, cost) VALUES (?, ?, 1, 1, 1000, 500)", [$ch, $day]);
        self::$db->exec('INSERT INTO profit_item_day (channel_id, day, sku_id, units, sale_ex, cost) VALUES (?, ?, ?, 1, 1000, 500)', [$ch, $day, $sku]);
        self::$db->exec('INSERT INTO owner_day_fact (channel_id, day, paid, goods_inc) VALUES (?, ?, 1, 1200)', [$ch, $day]);
        self::$db->exec("INSERT INTO sale_order (channel_id, order_ref, order_no, paid_at, day, vat_bp, snapshot_version, first_at, updated_at) "
            . "VALUES (?, 'O1', '1', ?, ?, 2000, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))", [$ch, $day . ' 10:00:00', $day]);
        self::$db->exec("INSERT INTO gp_fee_order (channel_id, order_ref, account, day, base_pence, state, fee_pence, rate_e4, updated_at) "
            . "VALUES (?, 'O1', 'vpg_online', ?, 1200, 'estimate', 12, 101, UTC_TIMESTAMP(6))", [$ch, $day]);
        $run = (int) self::$db->insert("INSERT INTO paypal_run (account, channel_id, kind, from_day, to_day, actor, started_at) VALUES ('vapeandgo', ?, 'nightly', ?, ?, 'test', UTC_TIMESTAMP(6))",
            [$ch, $day, $day]);
        self::$db->exec("INSERT INTO paypal_txn (account, channel_id, txn_id, event_code, status, initiated_at, day, currency, amount_pence, invoice_state, custom_state, kind, "
            . "count_state, first_run, last_run, read_at, changed_at) VALUES ('vapeandgo', ?, 'TX10', 'T0006', 'S', ?, ?, 'GBP', 1200, 'none', 'none', 'ignore', 'not_counted', ?, ?, "
            . 'UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))', [$ch, $day . ' 10:00:00', $day, $run, $run]);
        $fp = static fn (): string => hash('sha256', self::cli('--finance', '--from=2026-11-01', '--to=2026-11-29')['out']);
        $base = $fp();
        $changes = [
            'profit_day.fee_other' => 'UPDATE profit_day SET fee_other = fee_other + ? WHERE channel_id = ?',
            'profit_day.fee_cost' => 'UPDATE profit_day SET fee_cost = fee_cost + ? WHERE channel_id = ?',
            'profit_day.gp_fee' => 'UPDATE profit_day SET gp_fee = gp_fee + ? WHERE channel_id = ?',
            'profit_day.gp_other' => 'UPDATE profit_day SET gp_other = gp_other + ? WHERE channel_id = ?',
            'profit_day.delivery_cost' => 'UPDATE profit_day SET delivery_cost = delivery_cost + ? WHERE channel_id = ?',
            'profit_item_day.sale_ex' => 'UPDATE profit_item_day SET sale_ex = sale_ex + ? WHERE channel_id = ?',
            'owner_day_fact.goods_inc' => 'UPDATE owner_day_fact SET goods_inc = goods_inc + ? WHERE channel_id = ?',
            'gp_fee_order.fee_pence' => 'UPDATE gp_fee_order SET fee_pence = fee_pence + ? WHERE channel_id = ?',
            'paypal_txn.amount_pence' => 'UPDATE paypal_txn SET amount_pence = amount_pence + ? WHERE channel_id = ?',
        ];
        foreach ($changes as $what => $sql) {
            self::$db->exec($sql, [1000, $ch]);
            self::assertNotSame($base, $fp(), "{$what} + GBP 10 moves the fingerprint");
            self::$db->exec($sql, [-1000, $ch]);
        }
        // paypal_txn.alloc_pence: a decided row (counts, on the shop's own line) moved by GBP 10
        self::$db->exec("UPDATE paypal_txn SET count_state = 'counts', kind = 'fee', shop_channel = ?, alloc_dest = 'shop', alloc_channel = ?, alloc_day = ?, alloc_pence = 100, "
            . 'cost_pence = 100 WHERE channel_id = ?', [$ch, $ch, $day, $ch]);
        $decided = $fp();
        self::$db->exec('UPDATE paypal_txn SET alloc_pence = alloc_pence + 1000 WHERE channel_id = ?', [$ch]);
        self::assertNotSame($decided, $fp(), 'paypal_txn.alloc_pence + GBP 10 moves the fingerprint');
        foreach (['DELETE FROM paypal_txn', 'DELETE FROM paypal_run', 'DELETE FROM gp_fee_order', 'DELETE FROM sale_order', 'DELETE FROM owner_day_fact', 'DELETE FROM profit_item_day',
            'DELETE FROM profit_day'] as $sql) {
            self::$db->exec($sql . ' WHERE channel_id = ?', [$ch]);
        }
    }

    public function testTheFinanceFingerprintIsTheSameBeforeAndAfterTheChannelIsMade(): void
    {
        $this->site('vapeandgo');
        $this->site('electrofag');
        $before = self::cli('--finance', '--from=2026-10-01', '--to=2026-11-29');
        self::assertSame(0, $before['code'], $before['err']);
        self::assertStringEndsWith("\nok\n", $before['out']);
        $d = self::json($before['out']);
        self::assertSame(['finance', '2026-10-01', '2026-11-29'], [$d['check'], $d['from'], $d['to']]);
        self::assertArrayHasKey('vapeandgo', $d['paypal_forms']);
        (new \CW\ChannelAdmin(self::$db))->create('hayativapes', 'Hayati Vapes', 'MAIN', ['127.0.0.1'], 'off', 2400, [], 'orders_only');
        self::assertSame(hash('sha256', $before['out']), hash('sha256', self::cli('--finance', '--from=2026-10-01', '--to=2026-11-29')['out']),
            'byte for byte the same (PLAN 4.4)');
    }
}
