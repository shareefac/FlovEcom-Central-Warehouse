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
        // F2 (T2-5): 705's event names 1 of CW's 2 (the shop holds 1: CW one too many); 704's payment is before the pin and the manifest
        // does not hold it: the shop's 1 unit and CW's 1 unit are both differences
        self::assertEqualsCanonicalizing([
            "order 703 line 1 item {$cb}: CW holds 1 units the manifest does not hold and no payment after the pin explains",
            "order 704 line 1 item {$cb}: CW holds 1 units the manifest does not hold and no payment after the pin explains",
            'order 704: the shop holds 1 units for it, paid at 2026-09-26T11:00:00.000000Z, at or before the pin, and the manifest does not hold it',
            "order 705 line 1 item {$cb}: CW holds 2, the shop holds 1 after the pin",
            'CW has 1 units taken off with the note wpa:10, which no manifest parcel or label after the pin explains',
        ], $d['differences'], 'order 700 is as it stood at the pin: 2, less the 1 its parcel wpa:11 took off after it = CW\'s 1 held');
        self::assertSame([['woo_order_id' => 702, 'woo_paid_at' => '2026-09-26T13:00:00.000000Z', 'units' => 1, 'items' => [$cb => 1]],
            ['woo_order_id' => 705, 'woo_paid_at' => '2026-09-26T13:10:00.000000Z', 'units' => 1, 'items' => [$cb => 1]]], $d['after_pin']['orders']);
        self::assertSame([['note' => 'wpa:11', 'label_at' => '2026-09-26T13:25:00.000000Z', 'units' => 1, 'items' => [$ca => 1]]], $d['after_pin']['parcels']);
        // the pin on the command line wins and an --events file replaces the manifest's: at 09:00 the 11:00 payment of 704 is after it; 703
        // has no event; 701's parcel is labelled after the pin, but nothing says its order was paid after it (no `seen`, no event of 701)
        $events = $manifest['events'];
        $events['parcels'][] = ['note' => 'wpa:10', 'woo_order_id' => 701, 'label_at' => '2026-09-26T10:20:00Z', 'rows' => [['line_id' => 1, 'item' => $ca]]];
        $r = self::cli('--manifest=' . $this->file((string) json_encode($manifest)), '--pinned-at=2026-09-26T09:00:00Z', '--events=' . $this->file((string) json_encode($events)));
        $d = self::json($r['out']);
        self::assertEqualsCanonicalizing([
            "order 703 line 1 item {$cb}: CW holds 1 units the manifest does not hold and no payment after the pin explains",
            "order 705 line 1 item {$cb}: CW holds 2, the shop holds 1 after the pin",
            'parcel wpa:10 (label after the pin) is for order 701, which the manifest does not hold and no payment after the pin explains',
            'CW has 1 units taken off with the note wpa:10, which no manifest parcel or label after the pin explains',
        ], $d['differences']);
        self::assertSame([702, 704, 705], array_column($d['after_pin']['orders'], 'woo_order_id'));
        self::assertSame(['wpa:11'], array_column($d['after_pin']['parcels'], 'note'));
        // N2: with `seen` (every order the dry run saw at the pin) 701 was not there: paid after the pin, its parcel explained; 703 was seen paid
        $seen = $manifest + ['seen' => [['woo_order_id' => 700, 'status' => 'processing', 'paid' => true], ['woo_order_id' => 703, 'status' => 'processing', 'paid' => true],
            ['woo_order_id' => 704, 'status' => 'pending', 'paid' => false]]];
        $d = self::json(self::cli('--manifest=' . $this->file((string) json_encode($seen)), '--pinned-at=2026-09-26T09:00:00Z', '--events=' . $this->file((string) json_encode($events)))['out']);
        self::assertEqualsCanonicalizing([
            "order 703 line 1 item {$cb}: CW holds 1 units the manifest does not hold and the order was paid at the pin",
            "order 705 line 1 item {$cb}: CW holds 2, the shop holds 1 after the pin",
        ], $d['differences']);
        self::assertSame(['wpa:10', 'wpa:11'], array_column($d['after_pin']['parcels'], 'note'));
        self::assertSame(3, $d['seen']);
        // without events nothing is after the pin, whatever CW's own times say
        unset($manifest['events']);
        $d = self::json(self::cli('--manifest=' . $this->file((string) json_encode($manifest)))['out']);
        self::assertSame([], $d['after_pin']['orders']);
        self::assertSame([], $d['after_pin']['parcels']);
        self::assertCount(7, $d['differences'], "702, 703, 704, 705, wpa:10, wpa:11 and order 700 (1 held, the manifest 2)");
        // --totals covers every unit
        $t = self::json(self::cli('--totals')['out']);
        self::assertSame([6, 2], [$t['allocated'], $t['shipped']]);
        // L4 + F3 (M7): an event time that is no time sets that event aside ALONE (needs_look), never the whole file; it explains nothing and
        // blocks the check
        $bad = $manifest + ['events' => ['orders' => [['woo_order_id' => 702, 'woo_paid_at' => 'today', 'lines' => [['line_id' => 1, 'item' => $cb, 'units' => 1]]]], 'parcels' => []]];
        $r = self::cli('--manifest=' . $this->file((string) json_encode($bad)));
        self::assertSame(1, $r['code']);
        self::assertStringNotContainsString('bad_manifest', $r['err']);
        $d = self::json($r['out']);
        self::assertSame([['kind' => 'order', 'woo_order_id' => 702, 'reason' => 'not a UTC time', 'blocking' => true]], $d['needs_look']);
        self::assertContains('order 702: needs a look (not a UTC time): never accepted automatically', $d['differences']);
        self::assertContains("order 702 line 1 item {$cb}: CW holds 1 units the manifest does not hold and the shop's row for it needs a look", $d['differences']);
        // a field of the wrong type still refuses the file
        $r = self::cli('--manifest=' . $this->file((string) json_encode($manifest + ['events' => ['orders' => [['woo_order_id' => 'x', 'lines' => []]]]])));
        self::assertSame(1, $r['code']);
        self::assertStringContainsString('bad_manifest', $r['err']);
    }

    /**
     * F2 (Codex T2-5 + T1-3): both directions at one cutoff, every unit: what the shop says after the pin (an order's holds at the cutoff, a
     * parcel's rows) that CW holds or has taken off FEWER of is a difference, as is an order or a parcel of the shop CW has nothing of; one
     * (line, item) of an order never hides another line of the same item. Red before F2: CW holding 1 of a post-pin event's 2 passed.
     */
    public function testEveryUnitTheShopNamesAtTheCutoffIsInCwAndNoMore(): void
    {
        $hy = $this->hayati();
        $a = $this->item('strict', 20);
        $b = $this->item('strict', 20);
        [$ca, $cb] = [self::code($a), self::code($b)];
        $this->now = new \DateTimeImmutable('2026-09-26 14:30:00', new \DateTimeZone('UTC'));
        $this->ok($this->commit($hy, 'W700.1', [self::line($ca, 'W700.1.1', 'W700.1.2')], 'unreserved'));
        $this->ok($this->res->ship($hy, 'W700.1', ['W700.1.1'], '2026-09-26T13:30:00Z', $this->key('ship'), 'wpa:11'));
        $this->ok($this->commit($hy, 'W707.1', [self::line($ca, 'W707.1.1')], 'unreserved'));
        $this->ok($this->commit($hy, 'W702.1', [self::line($cb, 'W702.1.1')], 'unreserved'));
        $this->ok($this->commit($hy, 'W708.1', [self::line($ca, 'W708.1.1')], 'unreserved'));
        $this->ok($this->commit($hy, 'W708.2', [self::line($ca, 'W708.2.1', 'W708.2.2')], 'unreserved'));
        $this->ok($this->commit($hy, 'W709.1', [self::line($ca, 'W709.1.1')], 'unreserved'));
        $this->ok($this->commit($hy, 'W710.1', [self::line($cb, 'W710.1.1')], 'unreserved'));
        $manifest = ['channel' => 'hayativapes', 'pinned_at' => '2026-09-26T12:00:00Z',
            'orders' => [['woo_order_id' => 700, 'lines' => [['line_id' => 1, 'item' => $ca, 'units' => 2]]],
                ['woo_order_id' => 707, 'lines' => [['line_id' => 1, 'item' => $ca, 'units' => 1]]]],
            'parcels' => [], 'undecided' => [],
            'seen' => [['woo_order_id' => 700, 'status' => 'processing', 'paid' => true], ['woo_order_id' => 707, 'status' => 'processing', 'paid' => true],
                ['woo_order_id' => 709, 'status' => 'processing', 'paid' => true], ['woo_order_id' => 710, 'status' => 'pending', 'paid' => false]],
            'events' => ['cutoff' => '2026-09-26T15:00:00Z',
                'orders' => [
                    ['woo_order_id' => 702, 'woo_paid_at' => '2026-09-26T13:00:00Z', 'lines' => [['line_id' => 1, 'item' => $cb, 'units' => 2]]],
                    ['woo_order_id' => 706, 'woo_paid_at' => '2026-09-26T13:05:00Z', 'lines' => [['line_id' => 1, 'item' => $cb, 'units' => 1]]],
                    ['woo_order_id' => 708, 'woo_paid_at' => '2026-09-26T13:10:00Z', 'lines' => [['line_id' => 1, 'item' => $ca, 'units' => 1], ['line_id' => 2, 'item' => $ca, 'units' => 1]]],
                    ['woo_order_id' => 710, 'woo_paid_at' => '2026-09-26T11:30:00Z', 'lines' => [['line_id' => 1, 'item' => $cb, 'units' => 1]]]],
                'parcels' => [
                    ['note' => 'wpa:11', 'woo_order_id' => 700, 'label_at' => '2026-09-26T13:25:00Z', 'rows' => [['line_id' => 1, 'item' => $ca], ['line_id' => 1, 'item' => $ca]]],
                    ['note' => 'wpa:12', 'woo_order_id' => 707, 'label_at' => '2026-09-26T14:00:00Z', 'rows' => [['line_id' => 1, 'item' => $ca]]]]]];
        $ledger = $this->ledgerCount();
        $r = self::cli('--manifest=' . $this->file((string) json_encode($manifest)));
        self::assertSame(1, $r['code'], $r['out'] . $r['err']);
        self::assertStringNotContainsString("\nok\n", $r['out']);
        $d = self::json($r['out']);
        self::assertEqualsCanonicalizing([
            "order 702 line 1 item {$cb}: CW holds 1, the shop holds 2 after the pin",                 // THE red case: the shop's 2, CW's 1
            "order 706 line 1 item {$cb}: CW holds 0, the shop holds 1 after the pin",                 // an order of the shop CW has nothing of
            "order 708 line 2 item {$ca}: CW holds 2, the shop holds 1 after the pin",                 // line 1 of the same item matches: line 2 still counts
            "order 709 line 1 item {$ca}: CW holds 1 units the manifest does not hold and the order was paid at the pin",
            "parcel wpa:11 (order 700, label after the pin) line 1 item {$ca}: CW has 1 units taken off, the shop's label 2 rows",
            "order 700 line 1 item {$ca}: CW holds 1, the manifest 2 less 2 sent after the pin (= 0)",
            "parcel wpa:12 (order 707, label after the pin) line 1 item {$ca}: CW has 0 units taken off, the shop's label 1 rows", // a parcel CW has nothing of
            "order 707 line 1 item {$ca}: CW holds 1, the manifest 1 less 1 sent after the pin (= 0)",
        ], $d['differences'], 'order 710 (created before the pin, unpaid then, paid after it: N2) matches and is no difference');
        self::assertSame('2026-09-26T15:00:00.000000Z', $d['cutoff']);
        self::assertSame([702, 706, 708, 710], array_column($d['after_pin']['orders'], 'woo_order_id'));
        self::assertSame(['wpa:11', 'wpa:12'], array_column($d['after_pin']['parcels'], 'note'));
        self::assertSame([], $d['needs_look']);
        self::assertSame($ledger, $this->ledgerCount(), 'read only');
        // the same with CW matching the shop unit for unit: ok
        $fixed = $manifest;
        $fixed['events']['orders'][0]['lines'][0]['units'] = 1;
        $fixed['events']['orders'] = array_values(array_filter($fixed['events']['orders'], static fn (array $o): bool => $o['woo_order_id'] !== 706));
        $fixed['events']['orders'][1]['lines'][1]['units'] = 2;
        $fixed['events']['parcels'][0]['rows'] = [['line_id' => 1, 'item' => $ca]];
        $fixed['events']['parcels'] = [$fixed['events']['parcels'][0]];
        $fixed['seen'][2]['paid'] = false; // 709 unpaid at the pin, paid after it: its event explains CW's unit
        $fixed['events']['orders'][] = ['woo_order_id' => 709, 'woo_paid_at' => '2026-09-26T12:30:00Z', 'lines' => [['line_id' => 1, 'item' => $ca, 'units' => 1]]];
        $r = self::cli('--manifest=' . $this->file((string) json_encode($fixed)));
        self::assertSame(0, $r['code'], $r['out'] . $r['err']);
        self::assertStringEndsWith("\nok\n", $r['out']);
        self::assertSame([], self::json($r['out'])['differences']);
        // a cutoff before the pin refuses the file
        $fixed['events']['cutoff'] = '2026-09-26T11:00:00Z';
        $r = self::cli('--manifest=' . $this->file((string) json_encode($fixed)));
        self::assertSame(1, $r['code']);
        self::assertStringContainsString('bad_manifest: events.cutoff is before the pin', $r['err']);
    }

    /**
     * F2, N2 (the lead's choice a) + L4: the manifest's `seen` lists every order the dry run saw at the pin with its status. An order created
     * before the pin and paid after it (absent, or seen unpaid) is explained by that payment whatever its Woo time says; one seen PAID at the
     * pin that the manifest does not hold stays a difference. An event with no time, or after the cutoff, is set aside ALONE (needs_look).
     */
    public function testAnOrderNotPaidAtThePinIsExplainedByItsPaymentAfterIt(): void
    {
        $hy = $this->hayati();
        $a = $this->item('strict', 10);
        $b = $this->item('strict', 10);
        [$ca, $cb] = [self::code($a), self::code($b)];
        $this->now = new \DateTimeImmutable('2026-09-26 14:30:00', new \DateTimeZone('UTC'));
        $this->ok($this->commit($hy, 'W710.1', [self::line($cb, 'W710.1.1')], 'unreserved'));
        $this->ok($this->commit($hy, 'W711.1', [self::line($cb, 'W711.1.1')], 'unreserved'));
        $manifest = ['channel' => 'hayativapes', 'pinned_at' => '2026-09-26T12:00:00Z', 'orders' => [], 'parcels' => [], 'undecided' => [],
            'seen' => [['woo_order_id' => 710, 'status' => 'pending', 'paid' => false]],
            'events' => ['cutoff' => '2026-09-26T15:00:00Z',
                'orders' => [['woo_order_id' => 710, 'woo_paid_at' => '2026-09-26T11:30:00Z', 'lines' => [['line_id' => 1, 'item' => $cb, 'units' => 1]]],
                    ['woo_order_id' => 711, 'woo_paid_at' => '2026-09-26T13:00:00Z', 'lines' => [['line_id' => 1, 'item' => $cb, 'units' => 1]]]],
                'parcels' => []]];
        // 710: created 11:30 (its Woo time, before the pin), seen unpaid at the pin, paid after: explained; 711: not seen at all: paid after it
        $r = self::cli('--manifest=' . $this->file((string) json_encode($manifest)));
        self::assertSame(0, $r['code'], $r['out'] . $r['err']);
        self::assertStringEndsWith("\nok\n", $r['out']);
        $d = self::json($r['out']);
        self::assertSame([], $d['differences']);
        self::assertSame([['woo_order_id' => 710, 'woo_paid_at' => '2026-09-26T11:30:00.000000Z', 'units' => 1, 'items' => [$cb => 1]],
            ['woo_order_id' => 711, 'woo_paid_at' => '2026-09-26T13:00:00.000000Z', 'units' => 1, 'items' => [$cb => 1]]], $d['after_pin']['orders']);
        self::assertSame([], $d['needs_look']);
        // 710 seen PAID at the pin and not held by the manifest: both the shop's unit and CW's are differences (Codex final #3)
        $paid = $manifest;
        $paid['seen'][0] = ['woo_order_id' => 710, 'status' => 'processing', 'paid' => true];
        $r = self::cli('--manifest=' . $this->file((string) json_encode($paid)));
        self::assertSame(1, $r['code']);
        self::assertEqualsCanonicalizing([
            'order 710: the shop holds 1 units for it, it was paid at the pin and the manifest does not hold it',
            "order 710 line 1 item {$cb}: CW holds 1 units the manifest does not hold and the order was paid at the pin",
        ], self::json($r['out'])['differences']);
        // `seen` is read strictly
        $bad = $manifest;
        $bad['seen'][0]['paid'] = 'no';
        $r = self::cli('--manifest=' . $this->file((string) json_encode($bad)));
        self::assertSame(1, $r['code']);
        self::assertStringContainsString('bad_manifest: seen[].paid must be true or false', $r['err']);
    }

    /**
     * F3 (Codex M7, the CW side of L4): a row of the shop with no time (or one that is no UTC time), or one the shop sends as needing a look,
     * is NEVER accepted: set aside alone into needs_look, it explains nothing and is a difference, so the check cannot pass on it (with `seen`
     * too). An event after the cutoff is only listed. Red before F3: with `seen`, 711's null time was compared and the check passed.
     */
    public function testARowOfTheShopWithNoTimeIsNeverAcceptedAutomatically(): void
    {
        $hy = $this->hayati();
        $a = $this->item('strict', 10);
        $b = $this->item('strict', 10);
        [$ca, $cb] = [self::code($a), self::code($b)];
        $this->now = new \DateTimeImmutable('2026-09-26 14:30:00', new \DateTimeZone('UTC'));
        $this->ok($this->commit($hy, 'W710.1', [self::line($cb, 'W710.1.1')], 'unreserved'));
        $this->ok($this->commit($hy, 'W711.1', [self::line($cb, 'W711.1.1')], 'unreserved'));
        $manifest = ['channel' => 'hayativapes', 'pinned_at' => '2026-09-26T12:00:00Z', 'orders' => [], 'parcels' => [], 'undecided' => [],
            'seen' => [['woo_order_id' => 710, 'status' => 'pending', 'paid' => false]],
            'events' => ['cutoff' => '2026-09-26T15:00:00Z',
                'orders' => [['woo_order_id' => 710, 'woo_paid_at' => '2026-09-26T11:30:00Z', 'lines' => [['line_id' => 1, 'item' => $cb, 'units' => 1]]],
                    ['woo_order_id' => 711, 'woo_paid_at' => null, 'lines' => [['line_id' => 1, 'item' => $cb, 'units' => 1]]]],
                'parcels' => []]];
        $r = self::cli('--manifest=' . $this->file((string) json_encode($manifest)));
        self::assertSame(1, $r['code'], 'never passes on a row with no time: ' . $r['out']);
        self::assertStringNotContainsString("\nok\n", $r['out']);
        $d = self::json($r['out']);
        self::assertEqualsCanonicalizing(['order 711: needs a look (no time): never accepted automatically',
            "order 711 line 1 item {$cb}: CW holds 1 units the manifest does not hold and the shop's row for it needs a look"], $d['differences']);
        self::assertSame([['kind' => 'order', 'woo_order_id' => 711, 'reason' => 'no time', 'blocking' => true]], $d['needs_look']);
        self::assertSame([710], array_column($d['after_pin']['orders'], 'woo_order_id'), 'the rest of the file is checked');
        // the shop's own needs-a-look row (an order with no create time, sent as such): listed, blocking, its order explained by nothing
        $shop = $manifest;
        $shop['events']['orders'][1]['woo_paid_at'] = '2026-09-26T13:00:00Z';
        $shop['events']['needs_look'] = [['woo_order_id' => 715, 'reason' => 'no create time']];
        $r = self::cli('--manifest=' . $this->file((string) json_encode($shop)));
        self::assertSame(1, $r['code']);
        $d = self::json($r['out']);
        self::assertSame(['order 715: needs a look (the shop: no create time): never accepted automatically'], $d['differences']);
        self::assertSame([['kind' => 'shop', 'woo_order_id' => 715, 'reason' => 'the shop: no create time', 'blocking' => true]], $d['needs_look']);
        // a parcel with no label time blocks; an order and a parcel after the cutoff are only listed (CW is compared without them)
        $more = $manifest;
        $more['events']['orders'][1]['woo_paid_at'] = '2026-09-26T13:00:00Z';
        $more['events']['parcels'][] = ['note' => 'wp:99', 'woo_order_id' => 712, 'label_at' => null, 'rows' => [['line_id' => 1, 'item' => $ca]]];
        $more['events']['parcels'][] = ['note' => 'wp:98', 'woo_order_id' => 714, 'label_at' => '2026-09-26T16:30:00Z', 'rows' => [['line_id' => 1, 'item' => $ca]]];
        $more['events']['orders'][] = ['woo_order_id' => 713, 'woo_paid_at' => '2026-09-26T16:00:00Z', 'lines' => [['line_id' => 1, 'item' => $cb, 'units' => 1]]];
        $r = self::cli('--manifest=' . $this->file((string) json_encode($more)));
        self::assertSame(1, $r['code']);
        $d = self::json($r['out']);
        self::assertSame(['parcel wp:99 (order 712): needs a look (no time): never accepted automatically'], $d['differences']);
        self::assertSame([713, 712, 714], array_column($d['needs_look'], 'woo_order_id'));
        self::assertSame(['after the cutoff', 'no time', 'after the cutoff'], array_column($d['needs_look'], 'reason'));
        self::assertSame([null, 'wp:99', 'wp:98'], array_map(static fn (array $n): ?string => $n['note'] ?? null, $d['needs_look']));
        self::assertSame([false, true, false], array_column($d['needs_look'], 'blocking'));
        // without the parcel with no time: ok, the two after the cutoff listed only
        array_splice($more['events']['parcels'], 0, 1);
        $r = self::cli('--manifest=' . $this->file((string) json_encode($more)));
        self::assertSame(0, $r['code'], $r['out'] . $r['err']);
        self::assertSame([false, false], array_column(self::json($r['out'])['needs_look'], 'blocking'));
        // the shop's needs_look rows are read strictly
        $shop['events']['needs_look'] = [['woo_order_id' => 715, 'reason' => '']];
        $r = self::cli('--manifest=' . $this->file((string) json_encode($shop)));
        self::assertStringContainsString('bad_manifest: reason must be 1-200 printable characters', $r['err']);
    }

    /**
     * F3 (Codex M4): an order with only a sent parcel at the pin that ships one more unit after it (a line added after the pin) is compared
     * with the shop's own holds at the cutoff (its order event, for an order the manifest has too), and the new parcel on its own; never
     * "CW holds 0, expected -1". With no order event for it, a clear difference for a person, never -1. Red before F3.
     */
    public function testAnOrderThatShipsMoreAfterThePinIsComparedWithTheShopsHoldsAtTheCutoff(): void
    {
        $hy = $this->hayati();
        $a = $this->item('strict', 10);
        $b = $this->item('strict', 10);
        [$ca, $cb] = [self::code($a), self::code($b)];
        $this->now = new \DateTimeImmutable('2026-09-26 14:30:00', new \DateTimeZone('UTC'));
        $this->ok($this->commit($hy, 'W800.1', [self::line($ca, 'W800.1.1')], 'unreserved'));
        $this->ok($this->res->ship($hy, 'W800.1', ['W800.1.1'], '2026-09-26T10:00:00Z', $this->key('ship'), 'wpa:20'));
        // after the pin: line 2 added and sent (wpa:21), line 3 added and still held
        $this->ok($this->commit($hy, 'W800.2', [self::line($ca, 'W800.2.1')], 'unreserved'));
        $this->ok($this->res->ship($hy, 'W800.2', ['W800.2.1'], '2026-09-26T13:00:00Z', $this->key('ship'), 'wpa:21'));
        $this->ok($this->commit($hy, 'W800.3', [self::line($cb, 'W800.3.1')], 'unreserved'));
        $manifest = ['channel' => 'hayativapes', 'pinned_at' => '2026-09-26T12:00:00Z', 'orders' => [], 'undecided' => [],
            'parcels' => [['parcel_id' => 20, 'woo_order_id' => 800, 'note' => 'wpa:20', 'rows' => [['row_id' => 200, 'line_id' => 1, 'item' => $ca]]]],
            'seen' => [['woo_order_id' => 800, 'status' => 'completed', 'paid' => true]],
            'events' => ['cutoff' => '2026-09-26T15:00:00Z',
                'orders' => [['woo_order_id' => 800, 'woo_paid_at' => '2026-09-26T09:00:00Z', 'lines' => [['line_id' => 3, 'item' => $cb, 'units' => 1]]]],
                'parcels' => [['note' => 'wpa:21', 'woo_order_id' => 800, 'label_at' => '2026-09-26T13:00:00Z', 'rows' => [['line_id' => 2, 'item' => $ca]]]]]];
        $r = self::cli('--manifest=' . $this->file((string) json_encode($manifest)));
        self::assertSame(0, $r['code'], $r['out'] . $r['err']);
        self::assertStringEndsWith("\nok\n", $r['out']);
        $d = self::json($r['out']);
        self::assertSame([], $d['differences']);
        self::assertSame([['woo_order_id' => 800, 'woo_paid_at' => '2026-09-26T09:00:00.000000Z', 'units' => 1, 'items' => [$ca => 0, $cb => 1], 'pinned' => true]],
            $d['after_pin']['orders'], 'its holds moved after the pin: listed, so the kit leaves its items out of the sample');
        self::assertSame(['wpa:21'], array_column($d['after_pin']['parcels'], 'note'));
        self::assertSame(2, $d['units_shipped']);
        // the shop's holds at the cutoff say 2 of line 3, CW holds 1: a difference (the shop's number, not the manifest's)
        $two = $manifest;
        $two['events']['orders'][0]['lines'][0]['units'] = 2;
        self::assertSame(["order 800 line 3 item {$cb}: CW holds 1, the shop holds 2 at the cutoff"], self::json(self::cli('--manifest=' . $this->file((string) json_encode($two)))['out'])['differences']);
        // no order event for it: never "expect -1", a difference for a person
        $none = $manifest;
        $none['events']['orders'] = [];
        $r = self::cli('--manifest=' . $this->file((string) json_encode($none)));
        self::assertSame(1, $r['code']);
        self::assertEqualsCanonicalizing([
            "order 800 line 2 item {$ca}: the shop sent 1 after the pin, more than the manifest's 0, and its holds at the cutoff are not in the events (CW holds 0): a person looks",
            "order 800 line 3 item {$cb}: CW holds 1, the manifest 0",
        ], self::json($r['out'])['differences']);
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
        self::assertSame(['check', 'format', 'code', 'pins', 'from', 'to', 'paypal_forms', 'paypal_txn', 'profit_day', 'profit_item_day', 'owner_day_fact', 'gp_fee_order',
            'delivery_party', 'rm_allocation'], array_keys(self::json($r['out'])));
        self::assertSame(2, self::tool("{$dir}/finance_fingerprint.php", '--release=/nonexistent', '--db=' . TestDb::name())['code'], 'a second --release is a usage error');
        @rmdir($dir);
    }

    /**
     * F2 (Codex T2-10): the fingerprint says what it is - its format, the sha256 of the class file that printed it, the release pins the kit
     * gave (both or neither, 40 lowercase hex each) and its window - and the three runners print the same bytes for the same pins; other pins
     * or another window print other bytes, so the kit refuses a stale finance_before.json before it switches anything.
     */
    public function testTheFingerprintSaysItsFormatCodePinsAndWindow(): void
    {
        $this->site('vapeandgo');
        $root = dirname(__DIR__, 3);
        [$tip, $live] = [str_repeat('a', 40), str_repeat('b', 40)];
        $args = ['--from=2026-10-01', '--to=2026-11-29', "--pin-cw-tip={$tip}", "--pin-cw-live={$live}"];
        $r = self::cli('--finance', ...$args);
        self::assertSame(0, $r['code'], $r['err']);
        self::assertStringEndsWith("\nok\n", $r['out']);
        $d = self::json($r['out']);
        self::assertSame(['check', 'format', 'code', 'pins', 'from', 'to'], array_slice(array_keys($d), 0, 6));
        self::assertSame(['finance', 2, hash_file('sha256', "{$root}/src/Ops/FinanceFingerprint.php"), ['cw_tip' => $tip, 'cw_live' => $live], '2026-10-01', '2026-11-29'],
            [$d['check'], $d['format'], $d['code'], $d['pins'], $d['from'], $d['to']]);
        $bin = self::proc([PHP_BINARY, "{$root}/bin/finance_fingerprint.php", '--admin', '--db=' . TestDb::name(), ...$args]);
        self::assertSame(hash('sha256', $r['out']), hash('sha256', $bin['out']), 'bin/finance_fingerprint.php: the same bytes for the same pins');
        $tool = self::tool("{$root}/tools/finance_fingerprint.php", '--db=' . TestDb::name(), ...$args);
        self::assertSame(hash('sha256', $r['out']), hash('sha256', $tool['out']), 'the BEFORE runner: the same bytes for the same pins');
        // no pins: null; other pins, another window: other bytes
        self::assertNull(self::json(self::cli('--finance', '--from=2026-10-01', '--to=2026-11-29')['out'])['pins']);
        self::assertNotSame(hash('sha256', $r['out']), hash('sha256', self::cli('--finance', '--from=2026-10-01', '--to=2026-11-29', "--pin-cw-tip={$tip}",
            '--pin-cw-live=' . str_repeat('c', 40))['out']));
        self::assertNotSame(hash('sha256', $r['out']), hash('sha256', self::cli('--finance', '--from=2026-10-01', '--to=2026-11-28', "--pin-cw-tip={$tip}",
            "--pin-cw-live={$live}")['out']));
        // half the pins, a short id, an upper-case id: a usage error (2), never `ok`, from all three runners
        foreach ([["--pin-cw-tip={$tip}"], ["--pin-cw-tip={$tip}", '--pin-cw-live=abc123'], ['--pin-cw-tip=' . strtoupper($tip), "--pin-cw-live={$live}"]] as $bad) {
            foreach ([self::cli('--finance', ...$bad), self::proc([PHP_BINARY, "{$root}/bin/finance_fingerprint.php", '--admin', '--db=' . TestDb::name(), ...$bad]),
                self::tool("{$root}/tools/finance_fingerprint.php", '--db=' . TestDb::name(), ...$bad)] as $i => $x) {
                self::assertSame(2, $x['code'], "runner {$i}: " . implode(' ', $bad) . ': ' . $x['err']);
                self::assertStringNotContainsString("ok\n", $x['out']);
            }
        }
        // the pins go with --finance only
        self::assertSame(2, self::cli('--totals', "--pin-cw-tip={$tip}", "--pin-cw-live={$live}")['code']);
    }

    /**
     * F4 (the final review's #4, the kit compares two codes at one moment, not a frozen baseline): the BASE release (the live one before
     * CW-1145, 04953cc7: no runner of its own) read through the kit's BEFORE runner (tools/finance_fingerprint.php + the tip's class file,
     * loaded before the base's autoload) and the tip (bin/hayati_check.php --finance) print the SAME bytes on the same data - after 0089 and
     * with the Hayati channel made; a closed day moved by a normal job moves both alike; a difference of code (an orders_only shop named in a
     * PayPal list: the tip refuses it, the base does not) makes them differ, so the comparison can fail. Needs CW_BASE_RELEASE (the base
     * release folder with its vendor/), which the F4 run gives; skipped otherwise.
     */
    public function testTheBaseReleaseAndTheTipPrintTheSameFingerprintOnTheSameData(): void
    {
        $base = getenv('CW_BASE_RELEASE');
        if (!is_string($base) || $base === '' || !is_file("{$base}/vendor/autoload.php") || !is_file("{$base}/src/Profit/PaypalFees.php")) {
            self::markTestSkipped('CW_BASE_RELEASE (the base release folder with its vendor/) is not given');
        }
        self::assertStringNotContainsString('ORDERS_ONLY', (string) file_get_contents("{$base}/src/Profit/PaypalFees.php"), 'the base code, not the tip');
        self::assertFileDoesNotExist("{$base}/src/Ops/FinanceFingerprint.php", 'the base has no fingerprint class: the kit brings the tip\'s');
        $vpg = $this->site('vapeandgo');
        $this->site('electrofag');
        $ch = $vpg->channelId;
        $sku = $this->item('strict', 1);
        $day = '2026-11-10';
        self::$db->exec('INSERT INTO profit_day (channel_id, day, orders, units, sale_ex, cost) VALUES (?, ?, 1, 1, 1000, 500)', [$ch, $day]);
        self::$db->exec('INSERT INTO profit_item_day (channel_id, day, sku_id, units, sale_ex, cost) VALUES (?, ?, ?, 1, 1000, 500)', [$ch, $day, $sku]);
        self::$db->exec('INSERT INTO owner_day_fact (channel_id, day, paid, goods_inc) VALUES (?, ?, 1, 1200)', [$ch, $day]);
        (new \CW\ChannelAdmin(self::$db))->create('hayativapes', 'Hayati Vapes', 'MAIN', ['127.0.0.1'], 'off', 2400, [], 'orders_only');
        $root = dirname(__DIR__, 3);
        $args = ['--from=2026-11-01', '--to=2026-11-29', '--pin-cw-tip=' . str_repeat('a', 40), '--pin-cw-live=' . str_repeat('b', 40)];
        $both = function () use ($root, $base, $args): array {
            $tip = self::cli('--finance', ...$args);
            self::assertSame(0, $tip['code'], $tip['err']);
            $old = self::proc([PHP_BINARY, '-d', 'memory_limit=256M', "{$root}/tools/finance_fingerprint.php", "--release={$base}", "--code={$root}/src/Ops/FinanceFingerprint.php",
                '--admin', '--db=' . TestDb::name(), ...$args]);
            self::assertSame(0, $old['code'], 'the base release runs the tip\'s class: ' . $old['err']);
            self::assertStringEndsWith("\nok\n", $old['out']);
            return [$tip['out'], $old['out']];
        };
        [$tip, $old] = $both();
        self::assertSame(hash('sha256', $tip), hash('sha256', $old), 'base and tip: the same bytes on the same data');
        self::assertArrayHasKey('vapeandgo', self::json($tip)['paypal_forms']);
        // a normal job moves a closed day: both move alike (no frozen baseline to trip on)
        self::$db->exec('UPDATE profit_day SET fee_other = fee_other + 1000 WHERE channel_id = ?', [$ch]);
        [$tip2, $old2] = $both();
        self::assertNotSame(hash('sha256', $tip), hash('sha256', $tip2));
        self::assertSame(hash('sha256', $tip2), hash('sha256', $old2));
        // a difference of CODE shows: a PayPal list naming the orders_only shop (create refuses this; set by hand here)
        $shops = (string) self::$db->value("SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = 'profit.paypal_shops_vapeandgo'");
        self::$db->exec("UPDATE app_setting SET value_json = ? WHERE setting_key = 'profit.paypal_shops_vapeandgo'", [(string) json_encode(json_decode($shops, true) . ',hayativapes')]);
        self::$db->exec("INSERT INTO app_setting (setting_key, value_type, value_json, description) VALUES ('profit.paypal_form_hayativapes', 'string', ?, 'test')", [(string) json_encode('^(\\d+)$')]);
        try {
            [$tip3, $old3] = $both();
            self::assertNotSame(hash('sha256', $tip3), hash('sha256', $old3), 'the two codes read it differently: the comparison fails');
            self::assertSame('refused:paypal_bad_shops', self::json($tip3)['paypal_forms']['vapeandgo']);
        } finally {
            self::$db->exec("UPDATE app_setting SET value_json = ? WHERE setting_key = 'profit.paypal_shops_vapeandgo'", [$shops]);
            self::$db->exec("DELETE FROM app_setting WHERE setting_key = 'profit.paypal_form_hayativapes'");
            foreach (['DELETE FROM owner_day_fact', 'DELETE FROM profit_item_day', 'DELETE FROM profit_day'] as $sql) {
                self::$db->exec($sql . ' WHERE channel_id = ?', [$ch]);
            }
        }
    }

    /** Codex final #18: a GBP 10 change in any figure    /** Codex final #18: a GBP 10 change in any figure the profit pages read (fee_other, fee_cost, gp_fee, delivery_cost, a card fee, a PayPal allocation, the Dashboard's daily facts) moves the fingerprint. */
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
