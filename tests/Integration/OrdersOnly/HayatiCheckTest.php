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
        self::assertContains('CW has units taken off with the note wpa:10, which no manifest parcel has', $d['differences']);

        $r = self::cli('--totals');
        self::assertSame(0, $r['code'], $r['err']);
        $t = self::json($r['out']);
        self::assertSame([2, 2, 1], [$t['allocated'], $t['shipped'], $t['pre_count_rows']]);

        // a broken manifest is refused whole
        $r = self::cli('--manifest=' . $this->file('{"orders": [{"woo_order_id": "seven"}]}'));
        self::assertSame(1, $r['code']);
        self::assertStringContainsString('bad_manifest', $r['err']);
    }

    /** A3 (the lead): a pinned cut (the dry run's time): what was first paid / sent after it is listed apart, not a difference; before it, it is. */
    public function testTheManifestsPinnedCutBothSides(): void
    {
        $hy = $this->hayati();
        $a = $this->item('strict', 10);
        $b = $this->item('strict', 10);
        [$ca, $cb] = [self::code($a), self::code($b)];
        $at = fn (string $t) => $this->now = new \DateTimeImmutable("2026-09-26 {$t}:00", new \DateTimeZone('UTC'));
        // before the pin (12:00): order 700 held (in the manifest); order 701 paid and sent at 10:30 (the manifest misses its parcel);
        // order 703 paid at 11:00 (the manifest misses it)
        $at('10:00');
        $this->ok($this->commit($hy, 'W700.1', [self::line($ca, 'W700.1.1', 'W700.1.2')], 'unreserved'));
        $this->ok($this->commit($hy, 'W701.1', [self::line($ca, 'W701.1.1')], 'unreserved'));
        $at('10:40');
        $this->ok($this->res->ship($hy, 'W701.1', ['W701.1.1'], '2026-09-26T10:30:00Z', $this->key('ship'), 'wpa:10'));
        $at('11:00');
        $this->ok($this->commit($hy, 'W703.1', [self::line($cb, 'W703.1.1')], 'unreserved'));
        // after the pin: order 702 first paid at 13:00; one unit of the manifest's order 700 sent at 13:30
        $at('13:00');
        $this->ok($this->commit($hy, 'W702.1', [self::line($cb, 'W702.1.1')], 'unreserved'));
        $at('14:00');
        $this->ok($this->res->ship($hy, 'W700.1', ['W700.1.1'], '2026-09-26T13:30:00Z', $this->key('ship'), 'wpa:11'));
        $manifest = ['channel' => 'hayativapes', 'pinned_at' => '2026-09-26T12:00:00Z',
            'orders' => [['woo_order_id' => 700, 'lines' => [['line_id' => 1, 'item' => $ca, 'units' => 2]]]], 'parcels' => [], 'undecided' => []];
        $r = self::cli('--manifest=' . $this->file((string) json_encode($manifest)));
        self::assertSame(1, $r['code'], 'before the pin, differences stay: ' . $r['out']);
        $d = self::json($r['out']);
        self::assertSame('2026-09-26T12:00:00.000000Z', $d['pinned_at']);
        self::assertEqualsCanonicalizing(['order 703: CW holds 1 units, the manifest holds none', 'CW has units taken off with the note wpa:10, which no manifest parcel has'],
            $d['differences'], 'order 700 is as it stood at the pin (1 held + 1 sent after it)');
        self::assertSame([['woo_order_id' => 702, 'first_paid' => '2026-09-26T13:00:00.000000Z', 'units' => 1, 'items' => [$cb => 1]]], $d['after_pin']['orders']);
        self::assertSame([['note' => 'wpa:11', 'sent' => '2026-09-26T13:30:00.000000Z', 'units' => 1, 'items' => [$ca => 1]]], $d['after_pin']['parcels']);
        self::assertSame(2, $d['after_pin']['units']);
        // the pin on the command line wins: at 09:00 everything above happened after it -> ok
        $r = self::cli('--manifest=' . $this->file((string) json_encode($manifest)), '--pinned-at=2026-09-26T09:00:00Z');
        self::assertSame(0, $r['code'], $r['out'] . $r['err']);
        self::assertStringEndsWith("\nok\n", $r['out']);
        $d = self::json($r['out']);
        self::assertSame([], $d['differences']);
        self::assertSame([702, 703], array_column($d['after_pin']['orders'], 'woo_order_id'));
        self::assertSame(['wpa:10', 'wpa:11'], array_column($d['after_pin']['parcels'], 'note'));
        // --totals covers every unit, pinned or not
        $t = self::json(self::cli('--totals')['out']);
        self::assertSame([3, 2], [$t['allocated'], $t['shipped']]);
        // a pin that is no time refuses the file
        $r = self::cli('--manifest=' . $this->file((string) json_encode(['pinned_at' => 'yesterday'] + $manifest)));
        self::assertSame(1, $r['code']);
        self::assertStringContainsString('bad_manifest', $r['err']);
    }

    /**
     * R1 (Codex #12): the BEFORE baseline is taken on the release live now, before 0089 exists: tools/finance_fingerprint.php, ONE file the
     * kit copies anywhere, prints the SAME bytes as hayati_check.php --finance (one function), needs nothing of this release (no class of it,
     * no 0089 table or column: run here on a schema migrated only to 0088).
     */
    public function testTheStandaloneBaselinePrintsTheSameBytesFromAnyFolderAndNeedsNo0089(): void
    {
        $this->site('vapeandgo');
        $this->site('electrofag');
        $root = dirname(__DIR__, 3);
        $src = "{$root}/tools/finance_fingerprint.php";
        self::assertFileExists($src);
        // its CODE (comments aside) names nothing of this release: no class, no table, no column of 0089
        $code = implode('', array_map(static fn (mixed $t): string => is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $t[1]) : $t,
            token_get_all((string) file_get_contents($src))));
        self::assertDoesNotMatchRegularExpression('/ChannelKind|OrdersOnly|orders_only|\\bkind\\b/', $code, 'nothing of this release');
        $after = self::cli('--finance', '--from=2026-10-01', '--to=2026-11-29');
        self::assertSame(0, $after['code'], $after['err']);
        $copy = $this->file((string) file_get_contents($src));
        rename($copy, $copy . '.php');
        $this->files[] = $copy . '.php';
        foreach ([$src, $copy . '.php'] as $path) {
            $r = self::tool($path, '--db=' . TestDb::name(), '--from=2026-10-01', '--to=2026-11-29');
            self::assertSame(0, $r['code'], $path . ': ' . $r['err']);
            self::assertSame(hash('sha256', $after['out']), hash('sha256', $r['out']), "{$path}: byte for byte the output of hayati_check.php --finance");
        }
        // a schema before 0089 (as production is before S1): it runs and prints the same shape
        [, $this->scratchDir] = \CW\Tests\Support\MigrationFixture::upTo('m89f', '0088_owner_view.sql');
        $r = self::tool($copy . '.php', '--db=' . \CW\Tests\Support\MigrationFixture::schema('m89f'), '--from=2026-10-01', '--to=2026-11-29');
        self::assertSame(0, $r['code'], $r['err']);
        self::assertStringEndsWith("\nok\n", $r['out']);
        self::assertSame(['check', 'from', 'to', 'paypal_forms', 'paypal_txn', 'profit_day', 'delivery_party', 'rm_allocation'], array_keys(self::json($r['out'])));
        // usage: no release folder
        self::assertSame(2, self::tool($copy . '.php', '--release=/nonexistent', '--db=' . TestDb::name())['code'], 'a second --release is a usage error');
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
