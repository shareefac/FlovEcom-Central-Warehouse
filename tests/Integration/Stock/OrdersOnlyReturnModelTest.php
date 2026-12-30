<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Stock;

use CW\Caller;
use CW\Clock;
use CW\Counts\CountPosting;
use CW\Counts\CountReviews;
use CW\Counts\CountSheets;
use CW\CwException;
use CW\Db;
use CW\Documents\DocumentHandlers;
use CW\Documents\Documents;
use CW\Invariants;
use CW\Mapping\DecisionService;
use CW\Movements;
use CW\Reservations;
use CW\Stock;
use CW\Tests\Integration\Counts\CountsTestCase;
use CW\Tests\Support\TestDb;

/**
 * CW-1327: goods of a WooCommerce shop's sent order that came back, against a MODEL of the shelf. Every sequence of steps up to a length, from small
 * alphabets, is done with the real services (Reservations, CountSheets / CountPosting, CountReviews, DecisionService); beside it the model knows
 * only what is physically where and when, and what each count saw. It is written from the spec "What must be true (the shelf, not the code)"
 * (30 Dec 2026), never from the rule in Reservations.
 *
 * THE WORLD. Item A (7 left) and item B (2 left). A unit of A was sent at 12:00 in order W<n>.1. It is on the shelf again at a moment P between
 * `earliest` (16:50) and `at` (17:00). P is not chosen beforehand: a count between the two finds the goods or not (both are tried), and what one found
 * the later ones find too. The shop asks after 17:00, always with the same `at` and `earliest`. A count finds the truth of its own moment.
 *
 * A STEP is written <phase><what><found>. Phase (the clock goes on a minute a step): b before `earliest`; m between `earliest` and `at`; n 1 to 9
 * minutes after `at`; l more than ten minutes after it (two units: q, l, z, see PHASES); e the end, 17:40. What:
 *   c / d   a count of the item sold now, final at once: d on a sheet whose first line (another item) was counted ten minutes before
 *   o / p   the same, but the sheet stays open;   f   the open sheet is made final
 *   C D O P the same for B while it is another item;   x / r   the newest final count is taken back: its line rejected / its sheet cancelled
 *   M / N   A merged into B / B merged into A, with their stock;   s   the merge undone
 *   k / K   the shop says that unit 1 / unit 2 is back (families "label": that its label was cancelled);   y   a person accepts the question
 * Found, in m only: 0 the goods are not there yet, 1 they are (two units: the sum of 1 and 2).
 * Each sequence ends with k, and when CW still asks, with one honest count at 17:40 and k again (point 4).
 *
 * WHAT IS CHECKED after every step (the spec's numbers):
 *   1  on hand is never above what is on the shelf (each item, and both together);
 *   2  it is exactly that when the unit is back; before, it is lower by no more than the goods CW still asks about;
 *   3  the goods are added once at most; needs_count changes nothing; asked again at once: the same answer, nothing changed;
 *   4  not for ever: the last count of the item sold now was taken more than ten minutes after `at`, stands, and no items were joined or taken apart
 *      since: the next try succeeds (whether CW asked before or not: a count that late is trusted by itself). So does the next try after an accepted question;
 *   5  one open question per unit at most, after a try on the item sold now, none when the unit is back;
 *   6  a count up to ten minutes after `at` is not trusted by itself (the spec's "known and accepted"): CW asks.
 *
 * ALLOWED, not hidden: counted and printed with their shortest sequence.
 *   1  (the spec) a look from before the goods were back, made final after CW answered, and a count put back after CW answered: too low by the unit.
 *   2  (older: DecisionService M33) counted as ONE item and taken apart: the undo takes back what the merge moved, so the goods that were counted stay on
 *      the other item. Both together are right until one of the two is counted alone; then the other is checked again from its own next count on.
 *   3  (older: the count sheets) a look from before a merge or its undo, made final after it "as counted": the figure is not checked until the next count.
 *   4  (older: D35, HY10; the label cancel only) a look between `earliest` and `at` that saw the unit, made final after CW put it back on hand: the
 *      count rule adds the unit again. ONE TOO HIGH until the next count. The press does not have this: only ships and unships are added to a count.
 *   5  questions that were not needed: a nuisance, no wrong figure.
 * NOT HERE: two sheets open at once, taking back a count that is not the newest, both units in one request, a press and a label cancel of the same unit,
 * merges around a label cancel, accepting a label cancel's question (it changes nothing: CW asks the shop again until the item is counted), sales meanwhile.
 * Found by the full size and kept by name: testAnAcceptedQuestionIsAboutTheFigureOfThatMoment.
 *
 * Two sizes: this suite's (small: about 1,300 steps) and CW_RETURN_MODEL=full (once per change of the rule: about 20 minutes). CW_RETURN_MODEL=small prints the
 * numbers of the small one. To make thousands of sequences possible each operation of CW is a savepoint of one transaction, so a common beginning is
 * done once; some sequences are done again on the ordinary connection, in ordinary transactions, and must give the same answers.
 */
final class OrdersOnlyReturnModelTest extends CountsTestCase
{
    // the times of the world (seconds of 26 Sep 2026, UTC)
    private const DAY = '2026-09-26';
    private const SENT = 12 * 3600;
    private const EARLIEST = 16 * 3600 + 50 * 60;
    /** the press (or the label cancel) of unit 1, and of unit 2 where there are two */
    private const AT = [1 => 17 * 3600, 2 => 17 * 3600 + 5 * 60];
    /** phase => the time of its first step (every further step of the phase: a minute later) and the most steps it has room for */
    private const PHASES = [
        'b' => [16 * 3600 + 40 * 60, 9],      // before the goods can be back
        'm' => [16 * 3600 + 55 * 60, 5],      // between `earliest` and `at`: the goods may be back or not
        'n' => [17 * 3600 + 60, 9],           // 1 to 9 minutes after `at` (two units: 1 to 4 minutes after unit 1's, before unit 2's)
        'q' => [17 * 3600 + 6 * 60, 4],       // two units: 1 to 4 minutes after unit 2's
        'l' => [17 * 3600 + 10 * 60 + 30, 9], // more than ten minutes after `at` (two units: of unit 1, not yet of unit 2)
        'z' => [17 * 3600 + 15 * 60 + 30, 9], // two units: more than ten minutes after both
        'e' => [17 * 3600 + 40 * 60, 9],      // the end: the honest count of point 4
    ];
    private const TEN_MINUTES = 600;
    private const REFUSALS = ['not_open', 'counted_again', 'nothing_to_put_back', 'line_put_back', 'line_counted_again', 'merged_item', 'not_reversible', 'not_merged', 'rejected_pair'];

    /** @var array{site: Caller, ref: string, left: array{A: int, B: int}, sku: array{A: int, B: int}, listing: array{A: int, B: int}, first: list<int>, wh: int} the world's rows */
    private array $rows;
    private Caller $counter;
    /** @var list<Caller> */
    private array $leads = [];
    /** @var array<string, mixed> the family of sequences that runs */
    private array $family;
    /** @var array<string, mixed>|null held() after the step that runs, when the step read it itself */
    private ?array $found = null;
    /** @var array<string, int> what happened, counted */
    private array $tally = [];
    /** @var list<array{seq: list<string>, point: string, message: string}> */
    private array $broken = [];
    /** @var array<string, array{n: int, shortest: list<string>, why: string}> questions that were not needed */
    private array $nuisance = [];
    /** @var array<string, array{n: int, shortest: list<string>, why: string}> figures that are wrong by older behaviour (the head comment: ALLOWED) */
    private array $allowed = [];
    /** @var list<array{family: string, seq: list<string>, trace: list<string>}> sequences to run again in ordinary transactions */
    private array $again = [];

    public static function tearDownAfterClass(): void
    {
        self::$db = TestDb::db();
        parent::tearDownAfterClass();
    }

    // ---- the connection: every operation of CW is a savepoint, so a sequence's common beginning is run once ----------------------------

    /** A connection like Db::connect()'s; while keep() is on, a transaction of CW's is a savepoint of one that is never committed. */
    private static function nested(): Db
    {
        $s = TestDb::config()->dbAdmin()->withDatabase(TestDb::name());
        $pdo = new class(sprintf('mysql:host=%s;port=%d;charset=utf8mb4;dbname=%s', $s->host, $s->port, $s->database), $s->user, $s->password(), [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_EMULATE_PREPARES => false, \PDO::ATTR_STRINGIFY_FETCHES => false,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC, \PDO::MYSQL_ATTR_SSL_CA => $s->sslCa ?? Db::SYSTEM_CA_BUNDLE,
            \PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => $s->verifiesServerCert()]) extends \PDO {
            public bool $keep = false;
            private bool $open = false;
            /** @var array<string, \PDOStatement> prepared once: half of a statement's time */
            private array $prepared = [];

            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                if ($options !== []) {
                    return parent::prepare($query, $options);
                }
                if (isset($this->prepared[$query])) {
                    $this->prepared[$query]->closeCursor();
                    return $this->prepared[$query];
                }
                if (count($this->prepared) > 1500) {
                    $this->prepared = [];
                }
                return $this->prepared[$query] = parent::prepare($query);
            }

            public function beginTransaction(): bool
            {
                if (!$this->keep) {
                    return parent::beginTransaction();
                }
                parent::exec('SAVEPOINT cw_op');
                return $this->open = true;
            }

            public function commit(): bool
            {
                if (!$this->keep) {
                    return parent::commit();
                }
                parent::exec('RELEASE SAVEPOINT cw_op');
                $this->open = false;
                return true;
            }

            public function rollBack(): bool
            {
                if (!$this->keep) {
                    return parent::rollBack();
                }
                parent::exec('ROLLBACK TO SAVEPOINT cw_op');
                $this->open = false;
                return true;
            }

            public function inTransaction(): bool
            {
                return $this->keep ? $this->open : parent::inTransaction();
            }

            /** What $fn does is undone after it. */
            public function undone(int $level, \Closure $fn): void
            {
                if ($level === 0) {
                    parent::beginTransaction();
                    $this->keep = true;
                } else {
                    parent::exec("SAVEPOINT cw_level_{$level}");
                }
                try {
                    $fn();
                } finally {
                    if ($level === 0) {
                        $this->keep = $this->open = false;
                        parent::rollBack();
                    } else {
                        parent::exec("ROLLBACK TO SAVEPOINT cw_level_{$level}");
                        $this->open = false;
                    }
                }
            }
        };
        $pdo->exec("SET SESSION time_zone = '+00:00', SESSION transaction_isolation = 'READ-COMMITTED', SESSION sql_mode = '" . Db::SQL_MODE . "', "
            . "SESSION collation_connection = 'utf8mb4_0900_ai_ci'");
        return \Closure::bind(static fn (): Db => new Db($pdo, $s), null, Db::class)();
    }

    protected function setUp(): void
    {
        self::$db = self::nested();
        parent::setUp(); // the services of this connection
        $this->counter = $this->staffUser('stock_controller');
        $this->leads = [$this->staffUser('mapping_lead'), $this->staffUser('mapping_lead')];
    }

    protected function tearDown(): void
    {
        self::$db->exec('SET timestamp = DEFAULT');
        parent::tearDown();
    }

    /** The same services on the ordinary connection. */
    private function ordinary(): void
    {
        self::$db = TestDb::db();
        $clock = fn (): \DateTimeImmutable => $this->now;
        $this->stock = new Stock(self::$db);
        $this->res = new Reservations(self::$db, $this->stock, $clock);
        $this->moves = new Movements(self::$db, $this->stock, $clock);
        $this->ds = new DecisionService(self::$db, $this->stock, $this->res);
        $this->docs = new Documents(self::$db, DocumentHandlers::all(self::$db, $clock), $clock);
        $this->sheets = new CountSheets(self::$db, $this->docs, $clock);
        $this->reviews = new CountReviews(self::$db, $this->docs, $clock);
    }

    // ---- the world --------------------------------------------------------------------------------------------------------------------

    private function clock(int $t): void
    {
        $this->now = new \DateTimeImmutable(self::DAY . ' 00:00:00', Clock::utc());
        $this->now = $this->now->modify("+{$t} seconds");
        self::$db->exec('SET timestamp = ' . $this->now->getTimestamp()); // DecisionService and the rows' own times read the database's
    }

    private static function iso(int $t): string
    {
        return self::DAY . 'T' . self::hms($t) . 'Z';
    }

    private static function hms(int $t): string
    {
        return sprintf('%02d:%02d:%02d', intdiv($t, 3600), intdiv($t, 60) % 60, $t % 60);
    }

    /** The rows of a new world: items A and B, the order W<n>.1 of the family's units of A, sent at 12:00, and a website that sells both. */
    private function world(): void
    {
        static $n = 700;
        $units = $this->family['units'];
        $left = $this->family['left'];
        $this->clock(self::SENT - 3600);
        $shop = fn (string $code): Caller => Caller::channel((int) (self::$db->value('SELECT id FROM channel WHERE code = ?', [$code])
            ?? $this->site($code, 'shadow')->channelId), $code);
        [$site, $vpg] = [$shop('hayativapes'), $shop('vapeandgo')];
        self::$db->exec("UPDATE channel SET kind = 'orders_only' WHERE id = ?", [$site->channelId]);
        $ref = 'W' . $n++ . '.1';
        $sku = ['A' => $this->item('legacy', $left['A'] + count($units)), 'B' => $this->item('legacy', $left['B'])];
        $listing = ['A' => $this->listing($vpg, $ref . 'A', $sku['A']), 'B' => $this->listing($vpg, $ref . 'B', $sku['B'])];
        $first = [];
        for ($i = 0; $i < 7; $i++) {
            $first[] = $this->item('legacy', 5); // the other line of a sheet, counted before ours
        }
        $ids = array_map(static fn (int $u): string => "{$ref}.{$u}", $units);
        $this->ok($this->commit($site, $ref, [self::line((string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$sku['A']]), ...$ids)], 'unreserved'));
        $this->clock(self::SENT + 60);
        $this->ok($this->ship($site, $ref, $ids, self::iso(self::SENT)));
        $this->rows = ['site' => $site, 'ref' => $ref, 'left' => $left, 'sku' => $sku, 'listing' => $listing, 'first' => $first, 'wh' => self::warehouseId('MAIN')];
    }

    /** @return array<string, mixed> what the model knows at the start: nothing happened since the goods were sent */
    private function start(): array
    {
        $each = static fn (mixed $v, array $keys): array => array_fill_keys($keys, $v);
        $u = $this->family['units'];
        return ['seq' => [], 'phase' => 'b', 'n' => 0, 't' => 0, 'seen' => $each(false, $u), 'kept' => '', 'joined' => null, 'counts' => [], 'open' => null,
            'last' => null, 'lastOf' => ['A' => null, 'B' => null], 'back' => $each(false, $u), 'added' => $each(false, $u), 'firstAsk' => null,
            'asked' => $each(false, $u), 'question' => $each(false, $u), 'accepted' => $each(false, $u),
            // is a figure right but for goods that CW still asks about (`low`: and goods ALLOWED 1 lost)? Not after ALLOWED 2, 3 and 4 (`late`: which)
            'sure' => ['A' => true, 'B' => true, 'sum' => true], 'low' => false, 'late' => '', 'countedJoined' => false, 'apart' => null, 'trace' => []];
    }

    // ---- the model: what is on the shelf ----------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $w @return list<int> the units that are on the shelf at $t */
    private function onShelf(array $w, int $t): array
    {
        return array_values(array_filter($this->family['units'], static fn (int $u): bool => $t >= self::AT[$u] || $w['seen'][$u]));
    }

    /** @param array<string, mixed> $w @return array{A: int, B: int, sum: int} */
    private function truth(array $w, int $t): array
    {
        $a = $this->rows['left']['A'] + count($this->onShelf($w, $t));
        $b = $this->rows['left']['B'];
        return match ($w['kept']) {
            '' => ['A' => $a, 'B' => $b, 'sum' => $a + $b],
            'A' => ['A' => $a + $b, 'B' => 0, 'sum' => $a + $b],
            'B' => ['A' => 0, 'B' => $a + $b, 'sum' => $a + $b],
        };
    }

    /** @param array<string, mixed> $w the item that is sold now */
    private static function sold(array $w): string
    {
        return $w['kept'] === '' ? 'A' : $w['kept'];
    }

    // ---- what CW holds ----------------------------------------------------------------------------------------------------------------

    /** @return array{A: int, B: int, sum: int, allocated: int, rows: int, units: array<int, string>, questions: array<int, list<string>>, labels: array<int, int>,
     *               counted: array<string, ?int>} */
    private function held(): array
    {
        ['A' => $a, 'B' => $b] = $this->rows['sku'];
        [$ch, $ref] = [$this->rows['site']->channelId, $this->rows['ref']];
        $out = ['A' => 0, 'B' => 0, 'sum' => 0, 'allocated' => 0, 'rows' => 0, 'units' => [], 'questions' => [], 'labels' => [], 'counted' => []];
        foreach ($this->family['units'] as $u) {
            $out['units'][$u] = null;
            $out['questions'][$u] = [];
            $out['labels'][$u] = 0;
        }
        foreach (self::$db->all('SELECT b.sku_id, b.on_hand, b.allocated, TIME_TO_SEC(TIME(b.counted_at)) AS counted, '
            . '(SELECT COUNT(*) FROM stock_ledger l WHERE l.warehouse_id = b.warehouse_id AND l.sku_id = b.sku_id) AS n, '
            . "(SELECT GROUP_CONCAT(unit_id, '=', state) FROM reservation_unit WHERE channel_id = ? AND unit_id IN (?, ?)) AS units, "
            . "(SELECT GROUP_CONCAT(ref, '=', source, '=', sku_id ORDER BY id) FROM count_review WHERE source IN ('orders_only_back', 'orders_only_return') AND status = 'open' "
            . 'AND ref IN (?, ?)) AS questions FROM stock_balance b WHERE b.warehouse_id = ? AND b.sku_id IN (?, ?)',
            [$ch, "{$ref}.1", "{$ref}.2", "{$ch}:{$ref}:{$ref}.1", "{$ch}:{$ref}:{$ref}.2", $this->rows['wh'], $a, $b]) as $i => $r) {
            $out[(int) $r['sku_id'] === $a ? 'A' : 'B'] = (int) $r['on_hand'];
            $out['sum'] += (int) $r['on_hand'];
            $out['allocated'] += (int) $r['allocated'];
            $out['rows'] += (int) $r['n'];
            $out['counted'][(int) $r['sku_id'] === $a ? 'A' : 'B'] = $r['counted'] === null ? null : (int) $r['counted'];
            if ($i > 0) {
                continue; // the order's columns are the same on both rows
            }
            foreach (explode(',', (string) $r['units']) as $x) {
                [$unit, $state] = explode('=', $x);
                $out['units'][(int) substr($unit, -1)] = $state;
            }
            foreach ($r['questions'] === null ? [] : explode(',', (string) $r['questions']) as $x) {
                [$of, $source, $item] = explode('=', $x);
                if ($source === 'orders_only_back') {
                    $out['questions'][(int) substr($of, -1)][] = (int) $item === $a ? 'A' : 'B';
                } else {
                    $out['labels'][(int) substr($of, -1)]++;
                }
            }
        }
        return $out;
    }

    // ---- the steps --------------------------------------------------------------------------------------------------------------------

    /**
     * One step of a sequence, done on CW and on the model, and the points checked after it.
     *
     * @param array<string, mixed> $w
     * @return array<string, mixed>|null the model after it; null: CW refuses the step (impossible), counted by its code
     */
    private function step(array $w, string $step): ?array
    {
        preg_match('/^([a-z])([cdopCDOPfxrMNskKy])([0-3]?)$/D', $step, $m) === 1 || throw new \LogicException("bad step {$step}");
        [, $phase, $op, $found] = $m;
        $w['n'] = $phase === $w['phase'] && $w['seq'] !== [] ? $w['n'] + 1 : 0;
        $w['phase'] = $phase;
        [$from, $room] = self::PHASES[$phase];
        if ($w['n'] >= (count($this->family['units']) === 1 ? $room : min($room, 4))) {
            $this->tallied('skipped: no room in the phase');
            return null;
        }
        $t = $w['t'] = $from + 60 * $w['n'];
        $w['seq'][] = $step;
        $this->found = null;
        $this->clock($t);
        if ($found !== '') {
            foreach ($this->family['units'] as $u) {
                $w['seen'][$u] = $w['seen'][$u] || ((int) $found & $u) !== 0;
            }
        }
        try {
            $w = match ($op) {
                'c', 'd', 'o', 'p' => $this->look($w, self::sold($w), $t, in_array($op, ['d', 'p'], true), in_array($op, ['c', 'd'], true)),
                'C', 'D', 'O', 'P' => $this->look($w, 'B', $t, in_array($op, ['D', 'P'], true), in_array($op, ['C', 'D'], true)),
                'f' => $this->makeFinal($w, (int) $w['open']),
                'x', 'r' => $this->putBack($w, $op),
                'M', 'N' => $this->merge($w, $op === 'M' ? 'B' : 'A'),
                's' => $this->split($w),
                'k' => $this->ask($w, 1),
                'K' => $this->ask($w, 2),
                'y' => $this->accept($w),
            };
        } catch (CwException $e) {
            in_array($e->errorCode, self::REFUSALS, true) || $this->broken($w, 'refusal', "{$op}: {$e->errorCode} {$e->getMessage()}");
            $this->tallied("skipped as impossible, CW refuses: {$op} {$e->errorCode}");
            return null;
        }
        $this->check($w);
        return $w;
    }

    /** Somebody counts $item at $t: what is there. $under: the sheet's first line (another item) was counted ten minutes before. */
    private function look(array $w, string $item, int $t, bool $under, bool $final): array
    {
        $qty = $this->truth($w, $t)[$item];
        $sku = $this->rows['sku'][$item];
        $i = count($w['counts']);
        $c = ['sheet' => null, 'line' => null, 'item' => $item, 't' => $t, 'qty' => $qty, 'saw' => $this->onShelf($w, $t), 'state' => 'open', 'joined' => $w['joined'], 'was' => null];
        if ($final && !$under && ($item !== self::sold($w) || $w['phase'] === 'e')) {
            // no step takes these back: entered without a sheet (the same engine, a fifth of the statements)
            $this->book('count', $sku, $qty, 'MAIN', self::iso($t));
            return $this->onTheFigure(['counts' => [$i => $c] + $w['counts']] + $w, $i);
        }
        $first = $this->rows['first'][$i];
        if ($under) {
            $this->clock($t - self::TEN_MINUTES);
        }
        $sheet = $this->sheets->open($this->counter, ['warehouse' => $this->rows['wh']], $under ? [$first, $sku] : [$sku]);
        if ($under) {
            $this->sheets->setQuantities($this->counter, $sheet->id, [1 => 5]);
            $this->clock($t);
        }
        $this->sheets->setQuantities($this->counter, $sheet->id, [$under ? 2 : 1 => $qty]);
        $w['counts'][$i] = ['sheet' => $sheet->id, 'line' => $under ? 2 : 1] + $c;
        if (!$final) {
            $w['open'] = $i;
            return $w;
        }
        return $this->makeFinal($w, $i);
    }

    /** A sheet is made final. Told that stock moved since a line was counted, the person says "as counted": an honest count stands for its own moment. */
    private function makeFinal(array $w, int $i): array
    {
        $c = $w['counts'][$i];
        try {
            $this->sheets->post($this->counter, $c['sheet'], $this->docs->get($c['sheet'])->version);
        } catch (CwException $e) {
            if ($e->errorCode !== 'moved_since') {
                throw $e;
            }
            $w['trace'][] = 'told that stock moved';
            foreach (CountPosting::plan(self::$db, $c['sheet'], $this->now)['lines'] as $l) {
                if ($l['needs_choice']) {
                    $this->sheets->postAsCounted($this->counter, $c['sheet'], $l['line_no'], $l['moved']['max_id']);
                }
            }
            $this->sheets->post($this->counter, $c['sheet'], $this->docs->get($c['sheet'])->version);
        }
        if ($w['open'] === $i) {
            $w['open'] = null;
        }
        if (self::$db->value('SELECT outcome FROM count_sheet_line WHERE document_id = ? AND line_no = ?', [$c['sheet'], $c['line']]) === 'stale') {
            $w['counts'][$i]['state'] = 'left out'; // a later look is on the figure already
            $w['trace'][] = 'left out';
            return $w;
        }
        return $this->onTheFigure($w, $i);
    }

    /** The model after a count went onto the figure. */
    private function onTheFigure(array $w, int $i): array
    {
        $c = $w['counts'][$i];
        $w['counts'][$i] = ['state' => 'final', 'was' => ['sure' => $w['sure'], 'low' => $w['low'], 'last' => $w['last']]] + $c;
        $w['last'] = $c['sheet'] === null ? $w['last'] : $i;
        $w['lastOf'][$c['item']] = $i;
        $w['countedJoined'] = $w['countedJoined'] || $w['kept'] !== '';
        $w['trace'][] = 'final';
        if ($c['joined'] !== $w['joined']) {
            // ALLOWED 3
            $w['sure'][$c['item']] = $w['sure']['sum'] = false;
            $w['late'] = 'a look from before items were joined or taken apart, made final after it';
            return $w;
        }
        $w['sure'][$c['item']] = true;
        $w['sure']['sum'] = $w['sure']['A'] && $w['sure']['B'];
        if ($c['item'] === self::sold($w)) {
            // a cancelled label's unit went on hand at `at`: the count rule (D35) adds it to every look from before `at`
            $later = array_filter($this->family['units'], fn (int $u): bool => $this->family['label'] && $w['added'][$u] && $c['t'] < self::AT[$u]);
            if (array_intersect($later, $c['saw']) !== []) {
                // ALLOWED 4: also to a look that saw it
                $w['sure'][$c['item']] = $w['sure']['sum'] = false;
                $w['late'] = 'a look that saw the unit before its label was cancelled, made final after the cancel';
                return $w;
            }
            // ALLOWED 1: goods CW was told of already, that this look did not see
            $w['low'] = array_filter($this->onShelf($w, $w['t']), static fn (int $u): bool => $w['back'][$u] && !in_array($u, [...$c['saw'], ...$later], true)) !== [];
        }
        return $w;
    }

    /** The newest final count is taken back: its line rejected, or its whole sheet cancelled. */
    private function putBack(array $w, string $op): array
    {
        $c = $w['counts'][$w['last']];
        if ($op === 'x') {
            $this->reviews->rejectLine($this->counter, $c['sheet'], $c['line'], 'counted the wrong shelf');
        } else {
            $this->sheets->reverse($this->counter, $c['sheet'], 'entered_in_error', 'the wrong warehouse');
        }
        $w['counts'][$w['last']]['state'] = 'put back';
        $w['trace'][] = 'put back';
        $was = $c['was']['sure'];
        $other = $c['item'] === 'A' ? 'B' : 'A';
        $w['sure'] = match (true) {
            $c['joined'] !== $w['joined'] => ['A' => false, 'B' => false, 'sum' => $was['sum'] && $w['sure']['sum']],
            $w['sure'][$other] === $was[$other] => $was, // the figures of before that count
            default => [$c['item'] => $was[$c['item']], $other => $w['sure'][$other], 'sum' => $was[$c['item']] && $w['sure'][$other]],
        };
        $w['low'] = $c['was']['low'] || in_array(true, $w['back'], true); // ALLOWED 1: the sheet's page tells the person who puts it back
        return $w;
    }

    /** All the stock of the other item onto $kept, decided by two mapping leads. */
    private function merge(array $w, string $kept): array
    {
        $other = $kept === 'B' ? 'A' : 'B';
        $this->decided('merge_skus', $this->rows['listing'][$other], ['sku_id' => $this->rows['sku'][$kept], 'merge_from_sku_id' => $this->rows['sku'][$other]]);
        $w['apart'] = $w['sure'];
        $w['sure'] = [$kept => $w['sure']['sum'], $other => true, 'sum' => $w['sure']['sum']];
        $w['kept'] = $kept;
        $w['joined'] = $w['t'];
        $w['countedJoined'] = false;
        $w['trace'][] = 'merged';
        return $w;
    }

    private function split(array $w): array
    {
        $this->decided('split', $this->rows['listing'][$w['kept'] === 'B' ? 'A' : 'B'], []);
        // ALLOWED 2: counted as one item meanwhile, only the sum is known until each is counted again
        $w['sure'] = $w['countedJoined'] ? ['A' => false, 'B' => false, 'sum' => $w['sure']['sum']] : $w['apart'];
        $w['kept'] = '';
        $w['joined'] = $w['t'];
        $w['trace'][] = 'apart';
        return $w;
    }

    private function decided(string $action, int $listing, array $req): void
    {
        $d = $this->decide($this->leads[0], $action, $listing, $req);
        if ($d['state'] === 'pending_second') {
            $d = $this->ds->approve($this->leads[1], $d['decision_id']);
        }
        self::assertSame('applied', $d['state'], json_encode($d));
    }

    private function accept(array $w): array
    {
        $stays = [];
        foreach ($this->reviews->open()['engine'] as $r) {
            if (in_array($r['source'], ['orders_only_back', 'orders_only_return'], true)
                && str_starts_with((string) $r['ref'], "{$this->rows['site']->channelId}:{$this->rows['ref']}:")) {
                try {
                    $this->reviews->acceptEngine($this->counter, $r['id'], 'the figure has them already');
                } catch (\CW\CwException $e) {
                    self::assertSame('count_put_back', $e->errorCode); // the count it is about does not stand any more: the question stays, somebody counts
                    $stays[(int) substr((string) strrchr((string) $r['ref'], '.'), 1)] = true;
                }
            }
        }
        foreach (array_diff_key($w['question'], $stays) as $u => $q) {
            // said of the figure the question was asked about: when items were joined or taken apart since, CW asks again (RW4)
            $w['accepted'][$u] = $q === "asked after {$w['joined']}" ? count($w['seq']) : $w['accepted'][$u];
        }
        $w['question'] = array_replace($w['question'], array_fill_keys(array_keys(array_diff_key($w['question'], $stays)), false));
        $w['trace'][] = 'accepted' . ($stays === [] ? '' : ' (refused: the count was put back)');
        return $w;
    }

    private function call(int $u): string
    {
        $unit = "{$this->rows['ref']}.{$u}";
        [$at, $early] = [self::iso(self::AT[$u]), self::iso(self::EARLIEST)];
        $r = $this->family['label'] ? $this->res->unship($this->rows['site'], $this->rows['ref'], [$unit], $at, $this->key('unship'), $early)
            : $this->res->returnUnits($this->rows['site'], $this->rows['ref'], [$unit], $this->key('back'), $at, $early, 'wp:9');
        return (string) $this->ok($r)->body['units'][0]['result'];
    }

    /** The shop says that unit $u is back (or its label was cancelled), and says it again. */
    private function ask(array $w, int $u): array
    {
        $w['firstAsk'] ??= $w['t'];
        $before = $this->held();
        $r = $this->call($u);
        $after = $this->held();
        $w['trace'][] = $r;
        [$plain, $has] = $this->family['label'] ? ['unshipped', 'unshipped_pre_count'] : ['returned', 'returned_pre_count'];
        in_array($r, [$plain, $has, 'needs_count'], true) || $this->broken($w, '3', "answered {$r}");
        $last = $w['lastOf'][self::sold($w)] === null ? null : $w['counts'][$w['lastOf'][self::sold($w)]];
        // the newest final count of the item sold now stands: not put back, taken since items were last joined or taken apart
        $stands = $last !== null && $last['state'] === 'final' && $last['joined'] === $w['joined'];
        $same = static fn (array $h): array => [$h['A'], $h['B'], $h['allocated'], $h['rows'], $h['units']];
        if ($r === 'needs_count') {
            $same($after) === $same($before) || $this->broken($w, '3', 'needs_count, and something changed: ' . json_encode([$before, $after]));
            $stands && $last['t'] > self::AT[$u] + self::TEN_MINUTES && $this->broken($w, '4', 'the item was counted at ' . self::hms($last['t']) . ', more than ten minutes after '
                . self::hms(self::AT[$u]) . ', that count stands, and CW still asks');
            $w['accepted'][$u] !== false && preg_match('/^([a-z][kK] ?)*$/D', implode(' ', array_slice($w['seq'], $w['accepted'][$u]))) === 1
                && $this->broken($w, '4', 'a person accepted the question, nothing happened since, and CW asks again');
            $this->needless($w, $u, $last, $stands);
            $w['asked'][$u] = true;
            $w['question'][$u] = "asked after {$w['joined']}";
            // asked again at once: the same answer, the same question
            $r2 = $this->call($u);
            $r2 === 'needs_count' || $this->broken($w, '3', "asked again with nothing between: {$r2}");
            ($this->found = $h = $this->held()) == $after || $this->broken($w, '3', 'asked again with nothing between, and something changed: ' . json_encode([$after, $h]));
            $open = $this->family['label'] ? $after['labels'][$u] : $after['questions'][$u];
            $open === ($this->family['label'] ? 1 : [self::sold($w)]) || $this->broken($w, '5', 'open questions after a try: ' . json_encode($open) . ', sold now: ' . self::sold($w));
            return $w;
        }
        $add = $r === $plain ? 1 : 0;
        $item = self::sold($w);
        $expect = [$item => $before[$item] + $add] + $before;
        [$after['A'], $after['B']] === [$expect['A'], $expect['B']] || $this->broken($w, '3', "{$r}, on hand {$before['A']}/{$before['B']} -> {$after['A']}/{$after['B']}");
        !$this->family['label'] && !$w['asked'][$u] && $stands && $last['t'] > self::AT[$u] && $last['t'] <= self::AT[$u] + self::TEN_MINUTES
            && $this->broken($w, '6', 'the only word for the goods is a count ' . intdiv($last['t'] - self::AT[$u], 60) . ' minutes after `at`, and CW did not ask');
        $low = $w['low'] ? count(array_filter($w['back'])) : 0;
        $w['back'][$u] = true;
        $w['added'][$u] = $add === 1;
        $w['question'][$u] = false;
        $truth = $this->truth($w, $w['t']);
        $waiting = count(array_filter($this->onShelf($w, $w['t']), static fn (int $x): bool => !$w['back'][$x]));
        if ($w['sure'][$item] || $w['sure']['sum']) {
            $k = $w['sure'][$item] ? $item : 'sum';
            $off = $truth[$k] - $after[$k];
            ($off >= 0 && $off <= $waiting + $low) || $this->broken($w, '2', "{$r}: on hand {$after[$k]} ({$k}), on the shelf {$truth[$k]}");
        } else {
            $this->tallied('answers whose figure was not judged (allowed 2, 3, 4)');
        }
        // asked again: once back, always back, and nothing is added
        $r2 = $this->call($u);
        $r2 === ($this->family['label'] ? 'not_shipped' : 'already_returned') || $this->broken($w, '3', "asked again after {$r}: {$r2}");
        ($this->found = $h = $this->held()) == $after || $this->broken($w, '3', "asked again after {$r}, and something changed: " . json_encode([$after, $h]));
        return $w;
    }

    /** A question that CW did not have to ask: the papers say whether the goods are in the figure. Counted, never a failure. */
    private function needless(array $w, int $u, ?array $last, bool $stands): void
    {
        $why = match (true) {
            $stands && $last['t'] > self::AT[$u] => 'a count up to ten minutes after `at` has the goods',
            $last !== null && $last['state'] === 'put back' => 'the newest count was put back',
            array_filter($w['counts'], static fn (array $c): bool => $c['state'] === 'final' && $c['t'] >= self::EARLIEST) === [] => $w['joined'] === null
                ? 'nobody counted since `earliest`' : 'nobody counted since `earliest`, items were joined or taken apart',
            default => null,
        };
        if ($why !== null) {
            $this->note($this->nuisance, $why, $w['seq'], '');
        }
    }

    /** Counts a kind of sequence and keeps the shortest of them. @param array<string, array{n: int, shortest: list<string>, why: string}> $where @param list<string> $seq */
    private function note(array &$where, string $kind, array $seq, string $why): void
    {
        $n = $where[$kind]['n'] ?? 0;
        if ($n === 0 || count($seq) < count($where[$kind]['shortest'])) {
            $where[$kind] = ['n' => $n, 'shortest' => $seq, 'why' => $why];
        }
        $where[$kind]['n'] = $n + 1;
    }

    private function tallied(string $what): void
    {
        $this->tally[$what] = ($this->tally[$what] ?? 0) + 1;
    }

    /** @param array<string, mixed> $w */
    private function broken(array $w, string $point, string $message): never
    {
        throw new \DomainException("{$point}|{$message}");
    }

    /** Points 1, 2 and 5 after any step. */
    private function check(array $w): void
    {
        $h = $this->found ?? $this->held();
        $truth = $this->truth($w, $w['t']);
        $waiting = count(array_filter($this->onShelf($w, $w['t']), static fn (int $u): bool => !$w['back'][$u]));
        $low = $w['low'] ? count(array_filter($w['back'])) : 0;
        foreach (['sum', 'A', 'B'] as $k) {
            if (!$w['sure'][$k]) {
                $k === 'sum' && ($h['sum'] > $truth['sum'] || $h['sum'] < $truth['sum'] - $waiting - $low) && $this->note($this->allowed, ($w['late'] !== '' ? $w['late']
                    : 'counted as one item, taken apart, one of the two counted again') . ($h['sum'] > $truth['sum'] ? ': TOO HIGH' : ': too low'), $w['seq'],
                    "on hand {$h['A']} + {$h['B']}, on the shelf {$truth['A']} + {$truth['B']}");
                continue;
            }
            $mine = $k === 'sum' || $k === self::sold($w); // the goods that came back are in this figure
            $h[$k] <= $truth[$k] || $this->broken($w, '1', "on hand {$h[$k]} ({$k}), on the shelf {$truth[$k]}");
            $h[$k] >= $truth[$k] - ($mine ? $waiting + $low : 0)
                || $this->broken($w, '2', "on hand {$h[$k]} ({$k}), on the shelf {$truth[$k]}, goods that CW still asks about: {$waiting}");
        }
        foreach ($this->family['units'] as $u) {
            $open = $this->family['label'] ? $h['labels'][$u] : count($h['questions'][$u]);
            $open <= ($w['back'][$u] ? 0 : 1) || $this->broken($w, '5', "{$open} questions open, the unit is " . ($w['back'][$u] ? 'back' : 'not back'));
            $state = $w['back'][$u] ? ($this->family['label'] ? 'allocated' : 'returned') : 'shipped';
            $h['units'][$u] === $state || $this->broken($w, '3', "the unit is {$h['units'][$u]}, not {$state}");
        }
        $c = $w['last'] === null ? null : $w['counts'][$w['last']];
        if ($c !== null && $c['state'] === 'final' && ($h['counted'][$c['item']] ?? $c['t']) < $c['t'] && in_array(end($w['seq'])[1], ['d', 'D', 'f'], true)) {
            foreach (['`earliest`' => self::EARLIEST, '`at`' => self::AT[1], 'ten minutes after `at`' => self::AT[1] + self::TEN_MINUTES, 'the first ask' => $w['firstAsk'],
                'a merge or its undo' => $w['joined']] as $what => $t) {
                $t !== null && $h['counted'][$c['item']] < $t && $t <= $c['t'] && $this->tallied("a count booked under an earlier time, across {$what}");
            }
        }
        $h['allocated'] === ($this->family['label'] ? count(array_filter($w['back'])) : 0) || $this->broken($w, '3', "allocated {$h['allocated']}");
    }

    // ---- all the sequences ------------------------------------------------------------------------------------------------------------

    /** @return list<string> the steps that may come next */
    private function next(array $w): array
    {
        $out = [];
        $before = $w['seq'] === [] ? '' : substr(end($w['seq']), 1);
        $last = $w['last'] === null ? null : $w['counts'][$w['last']];
        $from = true;
        $asks = [];
        foreach ($this->family['steps'] as $phase => $ops) {
            if ($from && $w['seq'] !== [] && $phase !== $w['phase']) {
                continue;
            }
            $first = $from;
            $from = false;
            foreach ($ops as $op) {
                // Of these steps only the order counts, not the minute: each as early as it can be. A count's own time matters, and a merge's (and its undo's)
                if ((in_array($op, ['f', 'x', 'r', 'y'], true) && !$first) || (in_array($op, ['k', 'K'], true) && isset($asks[$op]))) {
                    continue;
                }
                $asks[$op] = true;
                $may = match ($op) {
                    'c' => true,
                    'd' => $phase !== 'b' || $w['joined'] !== null,           // nothing before it to be booked under: the same as `c`
                    'o' => $w['open'] === null,
                    'p' => $w['open'] === null && ($phase !== 'b' || $w['joined'] !== null),
                    'C', 'D' => $w['kept'] === '',
                    'O', 'P' => $w['kept'] === '' && $w['open'] === null,
                    'f' => $w['open'] !== null && !in_array($before[0], ['o', 'p', 'O', 'P'], true), // at once: the same as `c`
                    'x', 'r' => $last !== null && $last['state'] === 'final' && $last['sheet'] !== null,
                    'M', 'N' => $w['kept'] === '' && $w['joined'] === null,   // once taken apart, CW never joins the two again (rejected_pair)
                    's' => $w['kept'] !== '',
                    'k' => !$w['back'][1] && $before !== 'k',                 // asked twice inside the step
                    'K' => !$w['back'][2] && $before !== 'K',
                    'y' => array_filter($w['question']) !== [] && $this->figureHasThem($w),
                };
                if (!$may) {
                    continue;
                }
                if (!in_array($op, ['c', 'd', 'o', 'p'], true)) {
                    $out[] = $phase . $op;
                    continue;
                }
                foreach ($this->finds($w, $phase) as $found) {
                    $out[] = $phase . $op . $found;
                }
            }
        }
        return $out;
    }

    /** @return list<string> what a count in this phase can find of the goods: '' where there is one answer only */
    private function finds(array $w, string $phase): array
    {
        $t = self::PHASES[$phase][0];
        $open = array_filter($this->family['units'], static fn (int $u): bool => $t >= self::EARLIEST && $t < self::AT[$u] && !$w['seen'][$u]);
        $out = [''];
        if ($open !== []) {
            $out = [0];
            foreach ($open as $u) {
                $out = [...$out, ...array_map(static fn (int $f): int => $f + $u, $out)];
            }
        }
        return array_map(strval(...), $out);
    }

    /** "The figure already has them": is that true now? */
    private function figureHasThem(array $w): bool
    {
        $k = self::sold($w);
        return $w['sure'][$k] && $this->held()[$k] === $this->truth($w, $w['t'])[$k];
    }

    private function explore(array $w, int $level): void
    {
        $steps = count($w['seq']) >= $this->family['length'] ? [] : $this->next($w);
        foreach ($steps as $step) {
            self::$db->pdo()->undone($level, function () use ($w, $step, $level): void {
                $v = $this->tried($w, $step);
                if ($v !== null) {
                    $this->explore($v, $level + 1);
                }
            });
        }
        if (count($w['seq']) === $this->family['length']) {
            $this->finish($w, $level);
        }
    }

    /** @return array<string, mixed>|null */
    private function tried(array $w, string $step): ?array
    {
        $this->tallied('steps');
        try {
            return $this->step($w, $step);
        } catch (\DomainException $e) {
            [$point, $message] = explode('|', $e->getMessage(), 2);
            $this->broken[] = ['seq' => [...$w['seq'], $step], 'point' => $point, 'message' => $message];
            return null;
        } catch (\Throwable $e) {
            throw new \RuntimeException(implode(' ', [...$w['seq'], $step]) . ': ' . $e->getMessage(), 0, $e);
        }
    }

    /** A sequence's end: the shop asks once more; still "count it": one honest count and one more try (point 4). */
    private function finish(array $w, int $level): void
    {
        $this->tallied('sequences');
        $keep = $this->tally['sequences'] % $this->family['again'] === 1;
        foreach (array_filter([1 => 'k', 2 => 'K'], fn (string $op, int $u): bool => isset($w['back'][$u]) && !$w['back'][$u], ARRAY_FILTER_USE_BOTH) as $op) {
            self::$db->pdo()->undone($level, function () use ($w, $op, $keep): void {
                $at = array_search(max(self::PHASES[$w['phase']][0], self::PHASES[$op === 'k' ? 'n' : 'q'][0]), array_map(static fn (array $p): int => $p[0], self::PHASES), true);
                $v = str_ends_with((string) end($w['seq']), $op) ? $w : $this->tried($w, $at . $op);
                if ($v !== null && !$v['back'][$op === 'k' ? 1 : 2]) {
                    $v = $this->tried($v, 'ec');
                    $v = $v === null ? null : $this->tried($v, 'e' . $op);
                    if ($v !== null && !$v['back'][$op === 'k' ? 1 : 2]) {
                        $this->broken[] = ['seq' => $v['seq'], 'point' => '4', 'message' => 'counted, and CW still asks'];
                    }
                }
                if ($keep && $v !== null) {
                    $this->again[] = ['family' => $this->family['name'], 'seq' => $v['seq'], 'trace' => $v['trace']];
                }
            });
        }
        if ($keep) {
            $wrong = Invariants::check(self::$db);
            $wrong === [] || $this->broken[] = ['seq' => $w['seq'], 'point' => 'invariants', 'message' => json_encode($wrong)];
        }
    }

    /** @param array<string, mixed> $family */
    private function runFamily(array $family): void
    {
        $this->family = $family;
        [$this->tally, $this->broken, $this->nuisance, $this->allowed, $this->again] = [[], [], [], [], []];
        $this->world();
        $from = hrtime(true);
        self::$db->pdo()->undone(0, fn () => $this->explore($this->start(), 1));
        $sec = (hrtime(true) - $from) / 1e9;
        // the same sequences in ordinary transactions, each in a world of its own: the savepoints change nothing
        $this->ordinary();
        foreach ($this->again as $s) {
            $this->world();
            $w = $this->start();
            foreach ($s['seq'] as $step) {
                $w = $this->step($w, $step);
            }
            self::assertSame($s['trace'], $w['trace'], 'in ordinary transactions: ' . implode(' ', $s['seq']));
        }
        ksort($this->tally);
        $say = sprintf("\n[model] %s, length %d: %.1f s; %d sequences done again in ordinary transactions\n", $family['name'], $family['length'], $sec, count($this->again));
        foreach ($this->tally as $what => $n) {
            $say .= "    {$what}: {$n}\n";
        }
        foreach (['asked, not needed' => $this->nuisance, 'allowed, steps' => $this->allowed] as $what => $kinds) {
            foreach ($kinds as $why => $n) {
                $say .= "    {$what} ({$why}): {$n['n']}, shortest: " . implode(' ', $n['shortest']) . ($n['why'] === '' ? '' : " => {$n['why']}") . "\n";
            }
        }
        $kinds = [];
        usort($this->broken, static fn (array $a, array $b): int => count($a['seq']) <=> count($b['seq']));
        foreach ($this->broken as $b) {
            $kinds["point {$b['point']}: " . preg_replace('/\d+/', '#', $b['message'])][] = $b;
        }
        $wrong = [];
        foreach ($kinds as $kind => $list) {
            $wrong[] = count($list) . " x {$kind}" . (count($list) > 12 ? ' (the 12 shortest)' : '');
            foreach (array_slice($list, 0, 12) as $b) {
                $wrong[] = '      ' . implode(' ', $b['seq']) . '  => ' . $b['message'];
            }
            $wrong[] = '      the first in words: ' . self::words($list[0]['seq']);
        }
        if (getenv('CW_RETURN_MODEL') !== false) {
            fwrite(STDERR, $say . ($wrong === [] ? '' : '    BROKEN ' . implode("\n    ", $wrong) . "\n"));
        }
        self::assertSame([], $wrong, "{$family['name']}: " . implode("\n", $wrong));
    }

    /** @param list<string> $seq */
    private static function words(array $seq): string
    {
        $what = ['c' => 'counted, final at once', 'd' => 'counted (on a sheet begun ten minutes before), final at once', 'o' => 'counted, the sheet stays open',
            'p' => 'counted (on a sheet begun ten minutes before), the sheet stays open', 'f' => 'the open sheet is made final', 'x' => 'the newest count\'s line is rejected',
            'r' => 'the newest count\'s sheet is cancelled', 'M' => 'A is merged into B', 'N' => 'B is merged into A', 's' => 'the merge is undone', 'k' => 'the shop asks',
            'K' => 'the shop asks for unit 2', 'y' => 'a person accepts the question'];
        $n = 0;
        $phase = '';
        $out = [];
        foreach ($seq as $step) {
            $n = $step[0] === $phase ? $n + 1 : 0;
            $phase = $step[0];
            $op = $step[1];
            $out[] = self::hms(self::PHASES[$phase][0] + 60 * $n) . ' ' . (in_array($op, ['C', 'D', 'O', 'P'], true) ? 'B is ' . $what[strtolower($op)] : $what[$op])
                . (isset($step[2]) ? ($step[2] === '0' ? ', the goods are not there yet' : ", the goods are there ({$step[2]})") : '');
        }
        return implode('; ', $out);
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function families(): array
    {
        $of = static fn (string $steps): array => array_map(str_split(...), array_column(array_map(static fn (string $p): array => explode(':', $p), explode(' ', $steps)), 1, 0));
        $family = static fn (string $name, int $length, string $steps, array $more = []): array => [$more + ['name' => $name, 'length' => $length, 'steps' => $of($steps),
            'units' => [1], 'left' => ['A' => 7, 'B' => 2], 'label' => false, 'again' => 100]];
        $label = ['label' => true];
        $two = ['units' => [1, 2]];
        if (getenv('CW_RETURN_MODEL') !== 'full') {
            return [
                'counts' => $family('counts', 2, 'b:c m:cdo n:cdofxrky l:cdxrky'),
                'label' => $family('label', 2, 'm:cd n:cdok l:cxk', $label),
                'merges' => $family('merges', 3, 'm:c n:CMksy l:cCMsk'),
                'two units' => $family('two units', 2, 'm:c n:ck q:dkK l:cK', $two),
            ];
        }
        return [
            'counts' => $family('counts', 4, 'b:o m:cdo n:cdfrky l:cfxky'),
            'label' => $family('label', 4, 'b:o m:cdo n:cdfrk l:cfxk', $label),
            'merges' => $family('merges', 3, 'b:cOMN m:cCofMNs n:cDofMNsky l:cdCfxMNsky'),
            'merged, undone' => $family('merged, undone', 4, 'm:cMs n:cCMsky l:cdMsky'),
            'merged, undone, longer' => $family('merged, undone, longer', 5, 'n:cMsky l:cMsky'),
            'nothing moved, A into B' => $family('nothing moved, A into B', 3, 'm:cM n:cdCMsky l:cdMsky', ['left' => ['A' => 0, 'B' => 2]]),
            'nothing moved, B into A' => $family('nothing moved, B into A', 3, 'm:cN n:cdCNsky l:cdNsky', ['left' => ['A' => 7, 'B' => 0]]),
            'two units' => $family('two units', 3, 'm:cd n:ck q:cdkK l:ckK z:cK', $two),
        ];
    }

    /** @param array<string, mixed> $family */
    #[\PHPUnit\Framework\Attributes\DataProvider('families')]
    public function testEverySequence(array $family): void
    {
        $this->runFamily($family);
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function acceptedThenChanged(): array
    {
        return [
            'its sheet cancelled' => ['nc nk ny nr nk', 'returned', 'returned'], // the figure is that of before the count: added
            'its line rejected' => ['nc nk ny nx nk', 'returned', 'returned'],
            'an older look made final last' => ['mo0 nd nk ny nf nk', 'needs_count', 'shipped'],
        ];
    }

    /** "The figure already has them" was true when it was said; then the count that had them left the figure. The unit is not back on that word. */
    #[\PHPUnit\Framework\Attributes\DataProvider('acceptedThenChanged')]
    public function testAnAcceptedQuestionIsAboutTheFigureOfThatMoment(string $seq, string $answer, string $state): void
    {
        $this->family = ['name' => 'one sequence', 'units' => [1], 'left' => ['A' => 7, 'B' => 2], 'label' => false];
        $this->ordinary();
        $this->world();
        $w = $this->start();
        foreach (explode(' ', $seq) as $step) {
            try {
                $w = $this->step($w, $step) ?? self::fail("{$step} is impossible");
            } catch (\DomainException $e) {
                self::fail($e->getMessage() . ' (' . self::words([...$w['seq'], $step]) . ')');
            }
        }
        self::assertSame([$answer, $state], [end($w['trace']), $this->held()['units'][1]]); // the figure itself is checked after every step
    }
}
