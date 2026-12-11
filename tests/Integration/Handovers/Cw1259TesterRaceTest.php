<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Handovers;

use CW\Db;
use CW\Handovers\Handovers;
use CW\Tests\Support\TestDb;

/**
 * CW-1259 independent tester: real races between processes (each its own connection). A row lock held by the test lines both callers up
 * behind it, then lets them go at once: two "make it final" clicks, two "cancel" clicks, and a take-back's cancellation against a hand-over
 * of the same strict item.
 */
final class Cw1259TesterRaceTest extends HandoversTestCase
{
    /** @var list<array{0: resource, 1: array<int, resource>}> */
    private array $procs = [];
    private Handovers $takebacks;

    protected function setUp(): void
    {
        parent::setUp();
        $this->takebacks = Handovers::takebacks(self::$db, $this->docs);
    }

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

    private function waitWaiting(string $table, int $n, float $timeoutSec = 30.0): void
    {
        $until = microtime(true) + $timeoutSec;
        while (microtime(true) < $until) {
            $c = (int) self::$db->value("SELECT COUNT(DISTINCT ENGINE_TRANSACTION_ID) FROM performance_schema.data_locks WHERE OBJECT_SCHEMA = DATABASE() "
                . "AND OBJECT_NAME = ? AND LOCK_TYPE = 'RECORD' AND LOCK_STATUS = 'WAITING'", [$table]);
            if ($c >= $n) {
                return;
            }
            usleep(5_000);
        }
        self::fail("fewer than {$n} transactions waiting on {$table} within {$timeoutSec}s");
    }

    private static function hold(string $sql, array $params): Db
    {
        $h = TestDb::connect();
        $h->pdo()->beginTransaction();
        $h->all($sql, $params);
        return $h;
    }

    public function testTwoMakeFinalClicksAtOnceBookOnce(): void
    {
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Race Shop 1', 'unit', ['vat_code' => 'S']);
        [$a, $b] = [$this->item('strict', 0), $this->item('legacy', 0)];
        $d = $this->takebacks->createDraft($desk, ['counterparty' => $cp]);
        $d = $this->takebacks->saveLines($desk, $d->id, $d->version, [['sku_id' => $a, 'qty' => 3, 'unit_cost' => '1.00'], ['sku_id' => $b, 'qty' => 2, 'unit_cost' => '2.00']]);
        $h = self::hold('SELECT id FROM document WHERE id = ? FOR UPDATE', [$d->id]);
        $job = ['kind' => 'TRB', 'op' => 'post', 'staff' => $desk->staffUserId, 'id' => $d->id, 'version' => $d->version];
        $w1 = $this->spawn($job);
        $w2 = $this->spawn($job);
        $this->waitWaiting('document', 2);
        $h->pdo()->rollBack();
        $r = [$this->answer($w1), $this->answer($w2)];
        $ok = array_values(array_filter($r, static fn (array $x): bool => $x['ok'] === true));
        $no = array_values(array_filter($r, static fn (array $x): bool => $x['ok'] !== true));
        self::assertCount(1, $ok, json_encode($r));
        self::assertCount(1, $no, json_encode($r));
        self::assertContains($no[0]['code'] ?? $no[0]['crash'] ?? '?', ['not_draft', 'version_conflict'], json_encode($r));
        self::assertSame(409, $no[0]['http'] ?? null, json_encode($r));
        self::assertSame(2, (int) self::$db->value('SELECT COUNT(*) FROM stock_ledger WHERE document_id = ?', [$d->id]), 'booked once');
        self::assertSame([['takeback', '-8.40']], $this->entries($cp));
        self::assertSame([3, 2], [$this->onHand($a), $this->onHand($b)]);
        self::assertSame(['TRB-000001'], array_map('strval', self::$db->column("SELECT number FROM document WHERE doc_type = 'TRB' AND number IS NOT NULL")));
    }

    public function testTwoCancelClicksAtOnceCancelOnce(): void
    {
        $desk = $this->staffUser('purchasing_desk');
        $other = $this->staffUser('purchasing_manager');
        $cp = $this->customer('Race Shop 2', 'unit', ['vat_code' => 'S']);
        $a = $this->item('strict', 0);
        $d = $this->takebacks->createDraft($desk, ['counterparty' => $cp]);
        $d = $this->takebacks->saveLines($desk, $d->id, $d->version, [['sku_id' => $a, 'qty' => 4, 'unit_cost' => '1.00']]);
        $p = $this->takebacks->post($desk, $d->id, $d->version);
        $h = self::hold('SELECT id FROM document WHERE id = ? FOR UPDATE', [$p->id]);
        $w1 = $this->spawn(['kind' => 'TRB', 'op' => 'reverse', 'staff' => $desk->staffUserId, 'id' => $p->id, 'version' => 0]);
        $w2 = $this->spawn(['kind' => 'TRB', 'op' => 'reverse', 'staff' => $other->staffUserId, 'id' => $p->id, 'version' => 0]);
        $this->waitWaiting('document', 2);
        $h->pdo()->rollBack();
        $r = [$this->answer($w1), $this->answer($w2)];
        $ok = array_values(array_filter($r, static fn (array $x): bool => $x['ok'] === true));
        $no = array_values(array_filter($r, static fn (array $x): bool => $x['ok'] !== true));
        self::assertCount(1, $ok, json_encode($r));
        self::assertSame(['not_reversible', 409], [$no[0]['code'] ?? $no[0]['crash'] ?? '?', $no[0]['http'] ?? null], json_encode($r));
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM document WHERE reverses_id = ?', [$p->id]));
        self::assertSame([['takeback', '-4.80'], ['takeback_reversal', '4.80']], $this->entries($cp));
        self::assertSame(0, $this->onHand($a));
    }

    /**
     * A take-back's cancellation and a hand-over of the same strict item, both queued behind the item's balance row: whichever goes first,
     * the other is refused; never both (the item would end below zero).
     */
    public function testATakeBackCancelAndAHandOverRaceForTheLastUnits(): void
    {
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Race Shop 3', 'unit', ['vat_code' => 'S']);
        $a = $this->item('strict', 0);
        $d = $this->takebacks->createDraft($desk, ['counterparty' => $cp]);
        $d = $this->takebacks->saveLines($desk, $d->id, $d->version, [['sku_id' => $a, 'qty' => 5, 'unit_cost' => '1.00']]);
        $tb = $this->takebacks->post($desk, $d->id, $d->version);
        $out = $this->draftTo($desk, $cp, [['sku_id' => $a, 'qty' => 1, 'unit_cost' => '1.00']]);
        $h = self::hold('SELECT on_hand FROM stock_balance WHERE warehouse_id = (SELECT id FROM warehouse WHERE code = ?) AND sku_id = ? FOR UPDATE', ['MAIN', $a]);
        $w1 = $this->spawn(['kind' => 'TRB', 'op' => 'reverse', 'staff' => $desk->staffUserId, 'id' => $tb->id, 'version' => 0]);
        $this->waitWaiting('stock_balance', 1);
        $w2 = $this->spawn(['kind' => 'TRD', 'op' => 'post', 'staff' => $desk->staffUserId, 'id' => $out->id, 'version' => $out->version]);
        $this->waitWaiting('stock_balance', 2);
        $h->pdo()->rollBack();
        $r = [$this->answer($w1), $this->answer($w2)];
        $ok = array_values(array_filter($r, static fn (array $x): bool => $x['ok'] === true));
        self::assertCount(1, $ok, 'exactly one goes through: ' . json_encode($r));
        $no = array_values(array_filter($r, static fn (array $x): bool => $x['ok'] !== true));
        self::assertSame('below_zero', $no[0]['code'] ?? $no[0]['crash'] ?? '?', json_encode($r));
        self::assertGreaterThanOrEqual(0, $this->onHand($a), json_encode($r));
        fwrite(STDERR, '[cw1259-tester] race cancel vs hand-over: ' . json_encode($r) . ' on hand ' . $this->onHand($a) . "\n");
    }
}
