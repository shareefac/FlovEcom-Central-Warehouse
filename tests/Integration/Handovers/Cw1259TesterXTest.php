<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Handovers;

use CW\Handovers\Handovers;
use CW\Tests\Support\TestDb;

/**
 * CW-1259 tester, final landing check: X3 (lines() of the other kind is 404) and X4 (a take-back's posting queued behind a warehouse given to
 * another account reads the new owner). In the suite (the lead's N1, docs/decisions.md PH38): the hand-over's posting is held to the same
 * rule, asserted (the tester recorded it booking two units into the other account's warehouse).
 */
final class Cw1259TesterXTest extends HandoversTestCase
{
    /** @var list<array{0: resource, 1: array<int, resource>}> */
    private array $procs = [];

    protected function tearDown(): void
    {
        foreach ($this->procs as [$p, $pipes]) {
            foreach ($pipes as $pp) {
                if (is_resource($pp)) {
                    fclose($pp);
                }
            }
            if (is_resource($p)) {
                proc_terminate($p);
                proc_close($p);
            }
        }
        $this->procs = [];
        parent::tearDown();
    }

    /** @param array<string, mixed> $job */
    private function spawn(array $job): int
    {
        $pipes = [];
        $p = proc_open([PHP_BINARY, '-d', 'memory_limit=256M', __DIR__ . '/cw1259_tester_worker.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($p);
        fwrite($pipes[0], json_encode($job, JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        unset($pipes[0]);
        $this->procs[] = [$p, $pipes];
        return array_key_last($this->procs);
    }

    /** @return array<string, mixed> */
    private function answer(int $i, int $timeoutSec = 90): array
    {
        [$p, $pipes] = $this->procs[$i];
        $until = time() + $timeoutSec;
        $out = '';
        $err = '';
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        while (time() < $until) {
            $out .= (string) stream_get_contents($pipes[1]);
            $err .= (string) stream_get_contents($pipes[2]);
            if (!proc_get_status($p)['running']) {
                $out .= (string) stream_get_contents($pipes[1]);
                $err .= (string) stream_get_contents($pipes[2]);
                break;
            }
            usleep(20_000);
        }
        $j = json_decode(trim($out), true);
        self::assertIsArray($j, "worker {$i}: no answer: " . substr($out . ' | ' . $err, 0, 600));
        return $j;
    }

    private function waitWaiting(string $table, int $n, float $timeoutSec = 30.0): bool
    {
        $until = microtime(true) + $timeoutSec;
        while (microtime(true) < $until) {
            $c = (int) self::$db->value("SELECT COUNT(DISTINCT ENGINE_TRANSACTION_ID) FROM performance_schema.data_locks WHERE OBJECT_SCHEMA = DATABASE() "
                . "AND OBJECT_NAME = ? AND LOCK_TYPE = 'RECORD' AND LOCK_STATUS = 'WAITING'", [$table]);
            if ($c >= $n) {
                return true;
            }
            usleep(5_000);
        }
        return false;
    }

    /** @return array<string, mixed> the posting's answer, queued behind a session that gives $warehouse to another account */
    private function postBehindAnOwnerChange(string $kind, int $docId, int $version, int $staff, int $warehouse): array
    {
        $h = TestDb::connect();
        $h->pdo()->beginTransaction();
        $h->all('SELECT id FROM warehouse WHERE id = ? FOR UPDATE', [$warehouse]);
        $w = $this->spawn(['kind' => $kind, 'op' => 'post', 'staff' => $staff, 'id' => $docId, 'version' => $version]);
        $queued = $this->waitWaiting('warehouse', 1, 10.0);
        $h->exec("UPDATE warehouse SET stock_owner = 'other', owner_entity = 'VPG Two Ltd' WHERE id = ?", [$warehouse]);
        $h->pdo()->commit();
        $r = $this->answer($w) + ['queued' => $queued];
        return $r;
    }

    public function testLinesOfTheOtherKindAreNotFound(): void
    {
        $tb = Handovers::takebacks(self::$db, $this->docs);
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('X3 Unit', 'unit', ['vat_code' => 'S']);
        $sku = $this->item('legacy', 5);
        $t = $tb->createDraft($desk, ['counterparty' => $cp]);
        $t = $tb->saveLines($desk, $t->id, $t->version, [['sku_id' => $sku, 'qty' => 1, 'unit_cost' => '1.00']]);
        $h = $this->draftTo($desk, $cp, [['sku_id' => $sku, 'qty' => 1, 'unit_cost' => '3.00']]);
        self::assertSame(404, self::refusedWith('not_handover', fn () => $this->handovers->lines($t->id))->httpStatus);
        self::assertSame(404, self::refusedWith('not_handover', fn () => $tb->lines($h->id))->httpStatus);
        self::assertSame(404, self::refusedWith('not_handover', fn () => $tb->lines(999_999_999))->httpStatus, 'no such record');
        self::assertCount(1, $tb->lines($t->id));
        self::assertCount(1, $this->handovers->lines($h->id));
    }

    public function testATakeBacksPostingQueuedBehindAnOwnerChangeReadsTheNewOwner(): void
    {
        $this->warehouse('SHOPX4');
        $w = self::warehouseId('SHOPX4');
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('X4 Unit', 'unit', ['vat_code' => 'S']);
        $sku = $this->item('legacy', 0);
        $tb = Handovers::takebacks(self::$db, $this->docs);
        $d = $tb->createDraft($desk, ['counterparty' => $cp, 'warehouse' => $w]);
        $d = $tb->saveLines($desk, $d->id, $d->version, [['sku_id' => $sku, 'qty' => 5, 'unit_cost' => '1.00']]);
        $ledger = (int) self::$db->value('SELECT COUNT(*) FROM stock_ledger');
        $r = $this->postBehindAnOwnerChange('TRB', $d->id, $d->version, (int) $desk->staffUserId, $w);
        fwrite(STDERR, '[cw1259-tester] X4 take-back post queued: ' . json_encode($r) . "\n");
        self::assertTrue($r['queued'], 'the posting waited on the warehouse row');
        self::assertSame(['not_own_stock', 422], [$r['code'] ?? $r['crash'] ?? '?', $r['http'] ?? null], json_encode($r));
        self::assertSame(['draft', $ledger, []], [$this->docs->get($d->id)->status, (int) self::$db->value('SELECT COUNT(*) FROM stock_ledger'), $this->entries($cp)],
            'nothing booked, no entry, still a draft');
        // Ours again: it is made final as before.
        self::$db->exec("UPDATE warehouse SET stock_owner = 'own', owner_entity = NULL WHERE id = ?", [$w]);
        self::assertSame('posted', $tb->post($desk, $d->id, $d->version)->status);
        self::assertSame(5, $this->onHand($sku, 'SHOPX4'));
        // The same race for a hand-over's posting (N1): refused in words, nothing booked. 5 out again, leaving SHOPX4 empty.
        $out = $this->draftTo($desk, $cp, [['sku_id' => $sku, 'qty' => 5, 'unit_cost' => '1.00']], ['warehouse' => $w]);
        $out = $this->handovers->post($desk, $out->id, $out->version);
        $legacy2 = $this->item('legacy', 0);
        $h2 = $this->draftTo($desk, $cp, [['sku_id' => $legacy2, 'qty' => 2, 'unit_cost' => '1.00']], ['warehouse' => $w]);
        $ledger2 = (int) self::$db->value('SELECT COUNT(*) FROM stock_ledger');
        $r2 = $this->postBehindAnOwnerChange('TRD', $h2->id, $h2->version, (int) $desk->staffUserId, $w);
        $after = [$this->docs->get($h2->id)->status, $this->onHand($legacy2, 'SHOPX4')];
        fwrite(STDERR, '[cw1259-tester] N1 hand-over post queued: ' . json_encode($r2) . ' then ' . json_encode($after) . "\n");
        self::assertTrue($r2['queued'], 'the hand-over\'s posting waited on the warehouse row');
        self::assertSame(['not_own_stock', 422], [$r2['code'] ?? $r2['crash'] ?? '?', $r2['http'] ?? null], json_encode($r2));
        self::assertSame(['draft', 0, $ledger2], [$after[0], $after[1], (int) self::$db->value('SELECT COUNT(*) FROM stock_ledger')], 'nothing booked, still a draft');
        // Put the room back as ours and the stock as it was, so the checks after the test hold.
        self::$db->exec("UPDATE warehouse SET stock_owner = 'own', owner_entity = NULL WHERE id = ?", [$w]);
        if ($after[0] === 'posted') {
            $this->handovers->reverse($desk, $h2->id, 'entered_in_error', null);
        }
    }
}
