<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Caller;
use CW\CwException;
use CW\Db;
use CW\Invariants;
use CW\Profit\DeliveryBills;
use CW\Profit\GuardHold;
use CW\Profit\OrderSnapshots;
use CW\Profit\ProfitDays;
use CW\Profit\RoyalMailBills;
use CW\Tests\Support\HookedStatement;
use CW\Tests\Support\RmBill;
use CW\Tests\Support\RmFixtures;
use CW\Tests\Support\StockTestCase;
use CW\Tests\Support\TestDb;

/**
 * DL92 (7 Dec 2026): a Royal Mail bill too big for the standard hold of its orders' guards (2.5 s, DL41: production bill 9077462268, ~10,000
 * orders, was "busy" on every Store) is stored from the server with a LONGER, bounded hold (bin/rm_bill.php --hold-sec; GuardHold::long()).
 * From SYNTHETIC bills and labels, with the guarded write slowed by a test seam (a statement inside it sleeps), not a 10,000-order fixture:
 * a write longer than the standard hold is busy with it and stored with a long one (and a long one is still a bound); only a server tool can
 * make or use a long hold, never a person, a shop or the screen; the tool's option is read strictly; a snapshot of a guarded order that
 * comes during the long hold is answered at once, left queued by the money job (busy) and worked out by its next run (never lost); undo
 * takes the same hold.
 */
final class RoyalMailLongHoldTest extends StockTestCase
{
    private const START = '2026-10-28 10:28:00.000000';
    private const DAY = '2026-11-12';
    /** The statement of a Royal Mail store or undo inside its guards (the first of its write): the test seam sleeps before it. */
    private const STORE_WRITE = "UPDATE carrier_invoice SET status = 'live'";
    private const UNDO_WRITE = "UPDATE carrier_invoice SET status = 'undone', ended_by = ?";

    private int $vpg;
    private int $ef;
    /** @var array{account: int, vpg_party: int, ef_party: ?int, hayati: int} */
    private array $acct;

    protected function setUp(): void
    {
        parent::setUp();
        $this->vpg = (int) $this->site('vapeandgo', 'live')->channelId;
        $this->ef = (int) $this->site('electrofag', 'live')->channelId;
        foreach ([$this->vpg, $this->ef] as $ch) {
            self::$db->exec("INSERT INTO reservation (channel_id, order_ref, status, committed_at, created_at) VALUES (?, '9000000', 'committed', ?, ?)",
                [$ch, self::START, self::START]);
        }
        $this->acct = RmFixtures::account(self::$db, $this->vpg, $this->ef);
    }

    protected function tearDown(): void
    {
        HookedStatement::$before = [];
        parent::tearDown();
    }

    private static function system(string $job = 'rm_test'): Caller
    {
        return Caller::system($job);
    }

    /** The only caller that may make and use a long hold: the Royal Mail tool's own job (GuardHold::JOB, asserted below; the final Astra review, Low). */
    private static function rmLong(): Caller
    {
        return Caller::system('rm_bill_long');
    }

    /** @return array<string, mixed> an order's snapshot with one goods line and its Royal Mail parcels (tracking => label time) */
    private static function body(string $no, string $paid, array $parcels, int $version, int $ref): array
    {
        $p = [];
        $i = 0;
        foreach ($parcels as $tracking => $label) {
            $p[] = ['parcel_ref' => 'odl:' . ($ref * 10 + $i++), 'tracking_no' => $tracking, 'carrier' => 'royal_mail', 'service_code' => '', 'service' => '',
                'status' => 'generated', 'label_at' => $label, 'shipped_at' => $label, 'manual' => false, 'partial' => false];
        }
        return ['v' => 1, 'version' => $version, 'order_no' => $no, 'status' => 'completed', 'placed_at' => '2026-11-01T09:00:00Z', 'paid_at' => $paid,
            'gateway' => 'globalpay', 'currency' => 'GBP', 'parent_ref' => null,
            'lines' => [['line_id' => (string) (8000000 + $ref), 'variant_id' => '40123', 'qty' => 1, 'price_inc' => 1200, 'discount_inc' => 0, 'cancelled' => false,
                'refund_inc' => 0, 'free' => false]],
            'delivery' => ['method_id' => '5', 'method' => 'Royal Mail', 'charged_inc' => 399, 'refund_inc' => 0], 'order_refund_inc' => 0, 'grand_inc' => 1599,
            'parcels' => $p];
    }

    /**
     * Three Vape and Go orders paid on $day, each with a label on $day: the bill of their one TPL row (3 x 254p), as its page.
     *
     * @return string the page of bill $invoice
     */
    private function bill(string $invoice = '9077462268', int $first = 1191, string $day = self::DAY): string
    {
        $labels = [];
        for ($i = 0; $i < 3; $i++) {
            $ref = $first + $i;
            $t = sprintf('JV%09dGB', $ref);
            (new OrderSnapshots(self::$db))->store($this->vpg, (string) $ref, self::body((string) (1360000 + $ref), $day . 'T09:00:00Z',
                [$t => $day . 'T10:00:00Z'], 1, $ref), 'api');
            $labels[] = RmFixtures::label($t, 'TPL48HV', $day, (string) (1360000 + $ref));
        }
        RmFixtures::labels(new RoyalMailBills(self::$db), self::system(), $this->acct['account'], $labels, 'report');
        return RmBill::page([RmBill::line($day, 'TPL', 3, 3 * 254, '943')], ['invoice' => $invoice]);
    }

    /** @return array<string, int> "day|field" => pence: the delivery figures kept on a shop's days */
    private static function days(int $ch): array
    {
        $out = [];
        foreach (self::$db->all('SELECT day, delivery_cost, delivery_other FROM profit_day WHERE channel_id = ? ORDER BY day', [$ch]) as $r) {
            foreach (['delivery_cost', 'delivery_other'] as $f) {
                if ((int) $r[$f] !== 0) {
                    $out[$r['day'] . '|' . $f] = (int) $r[$f];
                }
            }
        }
        return $out;
    }

    /** Every day of both shops is what a rebuild from scratch works out, and the allocations are a plan from scratch. */
    private function assertRebuilds(): void
    {
        foreach ([$this->vpg, $this->ef] as $ch) {
            for ($d = '2026-11-01'; $d <= '2026-11-30'; $d = (new \DateTimeImmutable($d))->modify('+1 day')->format('Y-m-d')) {
                $diff = array_values(array_filter(ProfitDays::differences(self::$db, $ch, $d), static fn (string $l): bool => !str_contains($l, 'row of zeros')));
                self::assertSame([], $diff, "shop {$ch} day {$d}: the kept figures are what a rebuild works out");
            }
        }
        self::assertSame([], RoyalMailBills::drift(self::$db, $this->acct['account']), 'the allocations are a plan from scratch');
    }

    /**
     * A connection on which every statement starting with $prefix first sleeps $ms (each time it runs: every try of the write): the test seam
     * that makes a guarded write take longer than its hold.
     */
    private static function slowed(string $prefix, int $ms): Db
    {
        $conn = TestDb::connect();
        $conn->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [HookedStatement::class, []]);
        $arm = null;
        $arm = static function () use (&$arm, $prefix, $ms): void {
            HookedStatement::$before[$prefix] = $arm;
            usleep($ms * 1000);
        };
        HookedStatement::$before = [$prefix => $arm];
        return $conn;
    }

    /** @return array<string, mixed> the detail of the newest audit row of $action */
    private static function audit(string $action): array
    {
        return (array) json_decode((string) self::$db->value('SELECT detail FROM audit_log WHERE action = ? ORDER BY id DESC LIMIT 1', [$action]), true);
    }

    /** @return array{code: int, out: string} */
    private static function script(string $name, string ...$args): array
    {
        $p = proc_open([PHP_BINARY, '-d', 'memory_limit=256M', dirname(__DIR__, 3) . "/bin/{$name}.php", '--db=' . TestDb::name(), '--admin', ...$args],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        self::assertIsResource($p);
        $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return ['code' => proc_close($p), 'out' => $out];
    }

    // ---- (1) a write longer than the standard hold ----------------------------------------------------------------------------------------

    /**
     * The guarded write itself (DeliveryBills): 1.7 s of work while the guards are held is past the standard hold (no statement starts with less
     * than 1 s of its 2.5 s left): every try is let go, then busy within the budget. The same write with a long hold of 5 s is done, and says how
     * long it held them. A long hold is ONE deadline (the final Astra review, Medium): 4.3 s of work does not fit 5 s and is busy at once, never
     * tried again in a new window; a plan found old (its verify) and made again keeps the first try's deadline: busy, never a second 5 s.
     */
    public function testAWriteLongerThanTheHoldIsBusyAndALongHoldFitsItAndStillBoundsIt(): void
    {
        $tries = 0;
        $plan = static function (int $ms) use (&$tries): \Closure {
            return static function (Db $db) use ($ms, &$tries): array {
                return ['before' => [], 'after' => [], 'write' => static function (Db $db) use ($ms, &$tries): string {
                    $tries++;
                    usleep($ms * 1000);
                    return (string) $db->value("SELECT 'done'"); // a statement after the work: it needs at least 1 s of the hold left
                }];
            };
        };
        $bills = new DeliveryBills(TestDb::connect());
        $t = microtime(true);
        try {
            $bills->guardedWrite($plan(1700));
            self::fail('the standard hold is busy');
        } catch (CwException $e) {
            self::assertSame(['busy', 503], [$e->errorCode, $e->httpStatus]);
        }
        $took = microtime(true) - $t;
        self::assertGreaterThanOrEqual(2, $tries, 'let go and tried again');
        self::assertGreaterThanOrEqual(DeliveryBills::GUARD_BUDGET_SEC, $took);
        self::assertLessThan(DeliveryBills::GUARD_BUDGET_SEC + 3, $took, 'busy within the standard budget');
        self::assertNull($bills->lastHeldSec(), 'nothing committed');

        $tries = 0;
        self::assertSame('done', $bills->guardedWrite($plan(1700), GuardHold::long(self::rmLong(), 5)));
        self::assertSame(1, $tries, 'done on its first try');
        self::assertGreaterThanOrEqual(1.7, $bills->lastHeldSec());
        self::assertLessThan(5.0, $bills->lastHeldSec());

        // ONE deadline: past it, busy at once (no try in a new window)
        $tries = 0;
        $t = microtime(true);
        try {
            $bills->guardedWrite($plan(4300), GuardHold::long(self::rmLong(), 5));
            self::fail('past the long hold: busy');
        } catch (CwException $e) {
            self::assertSame(['busy', 503], [$e->errorCode, $e->httpStatus]);
        }
        $took = microtime(true) - $t;
        self::assertSame(1, $tries, 'never tried again past its one deadline');
        self::assertLessThan(6.0, $took, 'busy by the deadline (5 s) and the statement then running');

        // a plan found old (its verify) is made again within the SAME deadline: 3.2 s + 3.2 s of checking never fit 5 s
        $checks = 0;
        $stale = static function (Db $db) use (&$checks): array {
            return ['before' => [], 'after' => [], 'write' => static fn (Db $db): string => 'done', 'verify' => static function (Db $db) use (&$checks): bool {
                $checks++;
                usleep(3_200_000);
                $db->value('SELECT 1'); // a statement after the work
                return $checks > 1; // old the first time: made again
            }];
        };
        $t = microtime(true);
        try {
            $bills->guardedWrite($stale, GuardHold::long(self::rmLong(), 5));
            self::fail('a plan made again past the one deadline: busy');
        } catch (CwException $e) {
            self::assertSame(['busy', 503], [$e->errorCode, $e->httpStatus]);
        }
        self::assertSame(2, $checks, 'made again once, within what was left');
        self::assertLessThan(8.0, microtime(true) - $t);
        // the standard hold and budget are unchanged (DL41); a long hold's budget is its deadline
        self::assertSame([2.5, 5.0, null], [GuardHold::standard()->holdSec, GuardHold::standard()->budgetSec, GuardHold::standard()->actor]);
        self::assertSame([5.0, 5.0, 'system:rm_bill_long'], [GuardHold::long(self::rmLong(), 5)->holdSec, GuardHold::long(self::rmLong(), 5)->budgetSec,
            GuardHold::long(self::rmLong(), 5)->actor]);
    }

    /**
     * A Royal Mail store whose write inside the guards takes 1.7 s: with the standard hold every try is let go and it is busy, the bill left
     * "not stored" and nothing counted; with a server tool's long hold it is stored whole (the audit says the hold), the days are a rebuild's;
     * its undo is the same size: busy with the standard hold (still live), done with the long one.
     */
    public function testARoyalMailStoreTooLongForTheStandardHoldIsStoredWithALongHoldAndUndoneTheSameWay(): void
    {
        $page = $this->bill();
        try {
            (new RoyalMailBills(self::slowed(self::STORE_WRITE, 1700)))->upload(self::system(), $this->acct['account'], $page);
            self::fail('busy with the standard hold');
        } catch (CwException $e) {
            self::assertSame(['busy', 503], [$e->errorCode, $e->httpStatus]);
        }
        self::assertSame([['undone', RoyalMailBills::NOT_STORED]], array_map(static fn (array $r): array => array_values(array_map('strval', $r)),
            self::$db->all('SELECT status, ended_actor FROM carrier_invoice')), 'not stored: it never counted');
        self::assertSame([], self::days($this->vpg));
        self::assertSame(0, DeliveryBills::orderCost(self::$db, $this->vpg, '1191'));

        $rm = new RoyalMailBills(self::slowed(self::STORE_WRITE, 1700));
        $r = $rm->upload(self::rmLong(), $this->acct['account'], $page, GuardHold::long(self::rmLong(), 5));
        self::assertSame('stored', $r['result']);
        self::assertGreaterThanOrEqual(1.7, $rm->lastHeldSec());
        self::assertLessThan(5.0, $rm->lastHeldSec());
        self::assertSame([self::DAY . '|delivery_cost' => 3 * 254], self::days($this->vpg));
        self::assertSame(254, DeliveryBills::orderCost(self::$db, $this->vpg, '1192'));
        self::assertSame(5, self::audit('delivery_bill.upload')['guard_hold_sec'] ?? null, 'the audit says the hold it allowed');
        self::assertSame('system:rm_bill_long', (string) self::$db->value('SELECT uploaded_actor FROM carrier_invoice WHERE id = ?', [$r['invoice_id']]));
        $this->assertRebuilds();

        // undo: every order of the bill guarded again, the same size
        try {
            (new RoyalMailBills(self::slowed(self::UNDO_WRITE, 1700)))->undo(self::system(), $r['invoice_id']);
            self::fail('busy with the standard hold');
        } catch (CwException $e) {
            self::assertSame(['busy', 503], [$e->errorCode, $e->httpStatus]);
        }
        self::assertSame('live', (string) self::$db->value('SELECT status FROM carrier_invoice WHERE id = ?', [$r['invoice_id']]));
        self::assertSame([self::DAY . '|delivery_cost' => 3 * 254], self::days($this->vpg));
        $rm = new RoyalMailBills(self::slowed(self::UNDO_WRITE, 1700));
        $rm->undo(self::rmLong(), $r['invoice_id'], null, GuardHold::long(self::rmLong(), 5));
        self::assertGreaterThanOrEqual(1.7, $rm->lastHeldSec());
        self::assertSame('undone', (string) self::$db->value('SELECT status FROM carrier_invoice WHERE id = ?', [$r['invoice_id']]));
        self::assertSame(5, self::audit('delivery_bill.undo')['guard_hold_sec'] ?? null);
        self::assertSame([], self::days($this->vpg));
        $this->assertRebuilds();
    }

    // ---- (2) never a person, a shop or the screen -----------------------------------------------------------------------------------------

    /**
     * Only a server tool makes a long hold (a person, a shop, a shop's job: 403), 5 to 60 whole seconds; a long hold is used only by the tool it
     * was made for (another tool, or a person with the Delivery bills job: 403 before anything is read or written); in src/, bin/ and public/
     * only bin/rm_bill.php makes one (the screen never does: it keeps the standard hold).
     */
    public function testOnlyTheServerToolItWasMadeForUsesALongHold(): void
    {
        $person = Caller::staff(self::$db->insert('INSERT INTO staff_user (username, email, display_name, password_hash) VALUES (?, ?, ?, \'x\')',
            ['rmlh', 'rmlh@example.com', 'Staff rmlh']));
        self::$db->exec("INSERT INTO staff_role (staff_user_id, role) VALUES (?, 'delivery_bills')", [$person->staffUserId]);
        foreach (['a person' => $person, 'a shop' => Caller::channel($this->vpg, 'vapeandgo'), 'a shop\'s job' => Caller::channelJob($this->vpg, 'vapeandgo', 'rm_test'),
            'the DPD tool' => self::system('delivery_cli'), 'another server job' => self::system('delivery_match'), 'a shop\'s job of that name'
            => Caller::channelJob($this->vpg, 'vapeandgo', 'rm_bill_long')] as $who => $caller) {
            try {
                GuardHold::long($caller, 30);
                self::fail($who);
            } catch (CwException $e) {
                self::assertSame(['long_hold_server_only', 403], [$e->errorCode, $e->httpStatus], $who);
            }
        }
        foreach ([0, 4, 61, 600, -5] as $sec) {
            try {
                GuardHold::long(self::rmLong(), $sec);
                self::fail((string) $sec);
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame([5.0, 60.0], [GuardHold::long(self::rmLong(), 5)->holdSec, GuardHold::long(self::rmLong(), 60)->holdSec]);

        $page = $this->bill();
        $hold = GuardHold::long(self::rmLong(), 30);
        $rm = new RoyalMailBills(self::$db);
        foreach (['a person' => $person, 'another tool' => self::system('other_tool'), 'the DPD tool' => self::system('delivery_cli')] as $who => $caller) {
            try {
                $rm->upload($caller, $this->acct['account'], $page, $hold);
                self::fail($who);
            } catch (CwException $e) {
                self::assertSame(['long_hold_server_only', 403], [$e->errorCode, $e->httpStatus], $who);
            }
        }
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM carrier_invoice'), 'nothing written');
        $id = $rm->upload(self::rmLong(), $this->acct['account'], $page, $hold)['invoice_id'];
        foreach (['a person' => static fn () => $rm->undo($person, $id, null, $hold),
            'a person replacing' => static fn () => $rm->replace($person, $id, RmBill::page([RmBill::line(self::DAY, 'TPL', 3, 3 * 250, '943')],
                ['invoice' => '9077462268']), $hold)] as $who => $fn) {
            try {
                $fn();
                self::fail($who);
            } catch (CwException $e) {
                self::assertSame(['long_hold_server_only', 403], [$e->errorCode, $e->httpStatus], $who);
            }
        }
        self::assertSame([['live', 1]], array_map(static fn (array $r): array => [(string) $r['status'], (int) $r['n']],
            self::$db->all('SELECT status, COUNT(*) AS n FROM carrier_invoice GROUP BY status')), 'still the one live bill');
        $this->assertRebuilds();

        // who makes a long hold: bin/rm_bill.php only (calls in the code, never words in a comment)
        $root = dirname(__DIR__, 3);
        $makers = [];
        foreach (['src', 'bin', 'public'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$root}/{$dir}", \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if (!$f->isFile() || $f->getExtension() !== 'php') {
                    continue;
                }
                $code = '';
                foreach (token_get_all((string) file_get_contents($f->getPathname())) as $t) {
                    if (!is_array($t) || !in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                        $code .= is_array($t) ? $t[1] : $t;
                    }
                }
                if (preg_match('/GuardHold\s*::\s*long\s*\(/', $code) === 1) {
                    $makers[] = substr($f->getPathname(), strlen($root) + 1);
                }
            }
        }
        sort($makers);
        self::assertSame(['bin/rm_bill.php'], $makers, 'only the server tool makes a long hold');
        self::assertSame('rm_bill_long', GuardHold::JOB);
    }

    // ---- (3) the tool's option ----------------------------------------------------------------------------------------------------------

    /**
     * bin/rm_bill.php --hold-sec: a whole number of seconds from 5 to 60 and only with --upload or --replace, else usage (2) with nothing read
     * or written; without it the store is as before (no hold in its audit, no word of one); with it the tool says the hold and how long the
     * guards were held, and the audit row of the store or replacement says the hold allowed.
     */
    public function testTheToolsHoldOptionIsReadStrictlyAndWithoutItTheStoreIsAsBefore(): void
    {
        $dir = sys_get_temp_dir() . '/cw_rm_longhold_' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        try {
            file_put_contents("{$dir}/bill.html", $this->bill());
            $f = "--file={$dir}/bill.html";
            foreach (['--hold-sec=abc', '--hold-sec=0', '--hold-sec=4', '--hold-sec=61', '--hold-sec=5.5', '--hold-sec=05', '--hold-sec=-5', '--hold-sec=1e1',
                '--hold-sec= 30', '--hold-sec', '--hold-sec='] as $bad) {
                $r = self::script('rm_bill', $f, '--account=0706703000', '--upload', $bad);
                self::assertSame(2, $r['code'], $bad . ': ' . $r['out']);
            }
            $r = self::script('rm_bill', $f, '--account=0706703000', '--hold-sec=30');
            self::assertSame(2, $r['code'], 'a check writes nothing: no hold: ' . $r['out']);
            self::assertStringContainsString('--hold-sec goes with --upload', $r['out']);
            self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM carrier_invoice'), 'nothing written');

            // without it: as before
            $up = self::script('rm_bill', $f, '--account=0706703000', '--upload');
            self::assertSame(0, $up['code'], $up['out']);
            self::assertStringNotContainsString('order guards', $up['out']);
            self::assertArrayNotHasKey('guard_hold_sec', self::audit('delivery_bill.upload'));
            $id = (int) self::$db->value("SELECT id FROM carrier_invoice WHERE status = 'live'");

            // a corrected file with a long hold
            file_put_contents("{$dir}/fixed.html", RmBill::page([RmBill::line(self::DAY, 'TPL', 3, 3 * 250, '943')], ['invoice' => '9077462268']));
            $re = self::script('rm_bill', "--file={$dir}/fixed.html", '--account=0706703000', "--replace={$id}", '--hold-sec=30');
            self::assertSame(0, $re['code'], $re['out']);
            self::assertStringContainsString('storing with a longer hold of the order guards: no new statement after 30 s', $re['out']);
            self::assertMatchesRegularExpression('/the order guards were held \d+\.\d s \(deadline 30 s\)/', $re['out']);
            self::assertSame('system:rm_bill_long', (string) self::$db->value("SELECT uploaded_actor FROM carrier_invoice WHERE status = 'live'"));
            self::assertSame(30, self::audit('delivery_bill.replace')['guard_hold_sec'] ?? null);
            self::assertSame([self::DAY . '|delivery_cost' => 3 * 250], self::days($this->vpg));

            // a new bill (of the next day) with a long hold
            file_put_contents("{$dir}/next.html", $this->bill('9077462269', 1201, '2026-11-13'));
            $nx = self::script('rm_bill', "--file={$dir}/next.html", '--account=0706703000', '--upload', '--hold-sec=60');
            self::assertSame(0, $nx['code'], $nx['out']);
            self::assertSame(60, self::audit('delivery_bill.upload')['guard_hold_sec'] ?? null);
            self::assertSame([self::DAY . '|delivery_cost' => 3 * 250, '2026-11-13|delivery_cost' => 3 * 254], self::days($this->vpg));
            $this->assertRebuilds();
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    /**
     * bin/rm_bill.php --undo=<bill id> [--hold-sec=N]: the way back of a bill stored with a long hold (its undo is as big as its store). A bill id
     * only, nothing else on the line (usage 2, nothing changed); a bill that is not Royal Mail's (a DPD bill) or none: refused (1); a live one
     * undone with the hold (the audit says it, the days are a rebuild's); a bill not live any more: refused (1).
     */
    public function testTheToolUndoesALiveBillWithTheSameHold(): void
    {
        $dir = sys_get_temp_dir() . '/cw_rm_longhold_' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        try {
            file_put_contents("{$dir}/bill.html", $this->bill());
            $up = self::script('rm_bill', "--file={$dir}/bill.html", '--account=0706703000', '--upload', '--hold-sec=30');
            self::assertSame(0, $up['code'], $up['out']);
            $id = (int) self::$db->value("SELECT id FROM carrier_invoice WHERE status = 'live'");
            $dpd = (new DeliveryBills(self::$db))->upload(self::system(), 'dpd', \CW\Tests\Support\DpdCsv::file([\CW\Tests\Support\DpdCsv::line('12/11/2026',
                '6599777001/0', 420)], ['invoice' => '62999777']), $this->vpg)['invoice_id'];
            foreach ([['--undo=abc'], ['--undo=0'], ['--undo=-1'], ["--undo={$id}", "--file={$dir}/bill.html"], ["--undo={$id}", '--account=0706703000'],
                ["--undo={$id}", '--upload'], ["--undo={$id}", "--replace={$id}"], ["--undo={$id}", '--hold-sec=4'], ["--undo={$id}", '--hold-sec=61']] as $bad) {
                $r = self::script('rm_bill', ...$bad);
                self::assertSame(2, $r['code'], implode(' ', $bad) . ': ' . $r['out']);
            }
            foreach (['--undo=999999', "--undo={$dpd}"] as $none) {
                $r = self::script('rm_bill', $none);
                self::assertSame(1, $r['code'], $none . ': ' . $r['out']);
                self::assertStringContainsString('there is no Royal Mail bill', $r['out']);
            }
            self::assertSame(['live', 'live'], array_map('strval', self::$db->column('SELECT status FROM carrier_invoice WHERE id IN (?, ?) ORDER BY id', [$id, $dpd])),
                'nothing changed');

            $un = self::script('rm_bill', "--undo={$id}", '--hold-sec=30');
            self::assertSame(0, $un['code'], $un['out']);
            self::assertStringContainsString('undoing with a longer hold of the order guards: no new statement after 30 s', $un['out']);
            self::assertStringContainsString("bill 9077462268 (bill id {$id}) undone", $un['out']);
            self::assertMatchesRegularExpression('/the order guards were held \d+\.\d s \(deadline 30 s\)/', $un['out']);
            self::assertSame('undone', (string) self::$db->value('SELECT status FROM carrier_invoice WHERE id = ?', [$id]));
            self::assertSame('system:rm_bill_long', (string) self::$db->value('SELECT ended_actor FROM carrier_invoice WHERE id = ?', [$id]));
            self::assertSame(30, self::audit('delivery_bill.undo')['guard_hold_sec'] ?? null);
            self::assertSame(0, DeliveryBills::orderCost(self::$db, $this->vpg, '1191'));
            self::assertSame('live', (string) self::$db->value('SELECT status FROM carrier_invoice WHERE id = ?', [$dpd]), 'the DPD bill as it was');
            $again = self::script('rm_bill', "--undo={$id}");
            self::assertSame(1, $again['code'], $again['out']);
            self::assertStringContainsString('no longer in the profit', $again['out']);
            $this->assertRebuilds();
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    /**
     * The final Astra review of DL92 (Medium): a write asked for by hand (--upload, --replace, --undo) that finds another run of the tool holding
     * its lock exits 4 (busy) with nothing read or written, never "skipped" with 0; a check keeps its old answer (skipped, 0).
     */
    public function testAWriteAskedForWhileTheToolRunsElsewhereExitsBusy(): void
    {
        $dir = sys_get_temp_dir() . '/cw_rm_longhold_' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        try {
            file_put_contents("{$dir}/bill.html", $this->bill());
            $id = (new RoyalMailBills(self::$db))->upload(self::system(), $this->acct['account'], (string) file_get_contents("{$dir}/bill.html"))['invoice_id'];
            file_put_contents("{$dir}/next.html", $this->bill('9077462269', 1201, '2026-11-13'));
            $other = TestDb::connect();
            self::assertSame(1, (int) $other->value('SELECT GET_LOCK(?, 0)', ['cw_job:rm_bill:' . TestDb::name()]));
            try {
                foreach ([["--file={$dir}/next.html", '--account=0706703000', '--upload'], ["--file={$dir}/next.html", '--account=0706703000', '--upload', '--hold-sec=30'],
                    ["--file={$dir}/bill.html", '--account=0706703000', "--replace={$id}"], ["--undo={$id}"], ["--undo={$id}", '--hold-sec=30']] as $args) {
                    $r = self::script('rm_bill', ...$args);
                    self::assertSame(4, $r['code'], implode(' ', $args) . ': ' . $r['out']);
                    self::assertStringContainsString('not run: another run of this tool holds its lock', $r['out']);
                }
                $check = self::script('rm_bill', "--file={$dir}/next.html", '--account=0706703000');
                self::assertSame(0, $check['code'], $check['out']);
                self::assertStringContainsString('skipped', $check['out']);
            } finally {
                $other->value('SELECT RELEASE_ALL_LOCKS()');
            }
            self::assertSame([[$id, 'live']], array_map(static fn (array $r): array => [(int) $r['id'], (string) $r['status']],
                self::$db->all('SELECT id, status FROM carrier_invoice ORDER BY id')), 'nothing written');
            $this->assertRebuilds();
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    /**
     * The final Astra review of DL92 (Low): an undo checks its bill under the bills' lock BEFORE it writes anything: a bill no longer live, or not
     * a Royal Mail bill (a DPD one), is refused and the pins another bill's write left due are left for that bill's own catch-up.
     */
    public function testAnUndoOfABillNotLiveOrNotRoyalMailsChangesNothing(): void
    {
        $id = (new RoyalMailBills(self::$db))->upload(self::system(), $this->acct['account'], $this->bill())['invoice_id'];
        $dpd = (new DeliveryBills(self::$db))->upload(self::system(), 'dpd', \CW\Tests\Support\DpdCsv::file([\CW\Tests\Support\DpdCsv::line('12/11/2026',
            '6599777001/0', 420)], ['invoice' => '62999777']), $this->vpg)['invoice_id'];
        $gone = (new RoyalMailBills(self::$db))->upload(self::system(), $this->acct['account'], $this->bill('9077462269', 1201, '2026-11-13'))['invoice_id'];
        (new RoyalMailBills(self::$db))->undo(self::system(), $gone);
        // the first bill's pins left due, as a crash right after its write leaves them
        self::$db->exec('UPDATE carrier_label SET cw_channel_id = NULL, cw_order_ref = NULL, cw_parcel_ref = NULL');
        self::$db->exec('INSERT INTO carrier_pin_due (invoice_id, live_at) VALUES (?, UTC_TIMESTAMP(6))', [$id]);
        $pins = static fn (): array => [(int) self::$db->value('SELECT COUNT(*) FROM carrier_pin_due'),
            (int) self::$db->value('SELECT COUNT(*) FROM carrier_label WHERE cw_order_ref IS NOT NULL')];
        self::assertSame([1, 0], $pins());
        foreach (['not live' => [$gone, 'not_live'], 'a DPD bill' => [$dpd, 'other_carrier'], 'none' => [999999, 'not_found']] as $who => [$bill, $code]) {
            try {
                (new RoyalMailBills(self::$db))->undo(self::system(), $bill);
                self::fail($who);
            } catch (CwException $e) {
                self::assertSame($code, $e->errorCode, $who);
            }
            self::assertSame([1, 0], $pins(), "{$who}: nothing written, not even the other bill's pins");
        }
        self::assertSame('live', (string) self::$db->value('SELECT status FROM carrier_invoice WHERE id = ?', [$dpd]));
        // the pins are that bill's own catch-up's (the nightly)
        (new RoyalMailBills(self::$db))->replan(self::system(), $this->acct['account']);
        self::assertSame([0, 3], $pins());
        $this->assertRebuilds();
    }

    // ---- (4) a snapshot that comes during the long hold ---------------------------------------------------------------------------------

    /**
     * While a long hold keeps an order's guard (here 3+ s, past the standard hold), its shop sends a new snapshot (paid a day earlier): the API's
     * intake answers "stored" at once (it never takes the guards); the money job waits its own 3 s for the guard and leaves the order queued
     * (busy, never refused); the bill is stored; the job's next run works the snapshot out and the order's delivery cost goes with its new day.
     */
    public function testASnapshotOfAGuardedOrderDuringALongHoldIsAnsweredAtOnceAndWorkedOutByTheNextRun(): void
    {
        $page = $this->bill();
        $v2 = self::body('1361191', '2026-11-11T09:00:00Z', ['JV000001191GB' => self::DAY . 'T10:00:00Z'], 2, 1191);
        $seen = null;
        $err = '';
        $conn = TestDb::connect();
        $conn->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [HookedStatement::class, []]);
        // once the store holds its guards: the shop's snapshot and the money job, in another process, to their end
        HookedStatement::$before = [self::STORE_WRITE => function () use ($v2, &$seen, &$err): void {
            $pipes = [];
            $p = proc_open([PHP_BINARY, '-d', 'memory_limit=256M', __DIR__ . '/longhold_snapshot_worker.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes, dirname(__DIR__, 3), ['CW_SLOT' => (string) getenv('CW_SLOT'), 'CW_DB_NAME' => TestDb::name()] + getenv());
            fwrite($pipes[0], json_encode(['channel' => $this->vpg, 'ref' => '1191', 'body' => $v2], JSON_THROW_ON_ERROR) . "\n");
            fclose($pipes[0]);
            $out = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($p);
            $seen = json_decode(trim($out), true);
        }];
        $rm = new RoyalMailBills($conn);
        $r = $rm->upload(self::rmLong(), $this->acct['account'], $page, GuardHold::long(self::rmLong(), 15));
        HookedStatement::$before = [];
        self::assertSame('stored', $r['result']);
        self::assertIsArray($seen, $err);
        self::assertSame('stored', $seen['accept'], 'the API answers at once');
        self::assertLessThan(1000, $seen['accept_ms'], 'the intake never waits for the bill\'s guards');
        self::assertSame(['applied' => 0, 'refused' => 0, 'busy' => 1, 'left' => 1], $seen['apply'], 'the money job left it for the next run');
        self::assertGreaterThanOrEqual(OrderSnapshots::QUEUE_LOCK_WAIT_SEC * 1000 - 100, $seen['apply_ms'], 'it waited its own 3 s');
        self::assertGreaterThan(3.0, $rm->lastHeldSec(), 'past the standard hold');
        self::assertSame(['0', '2'], array_values(array_map('strval', (array) self::$db->one('SELECT failed, version FROM order_snapshot_queue WHERE channel_id = ? '
            . "AND order_ref = '1191'", [$this->vpg]))), 'queued, not refused');
        self::assertSame([self::DAY . '|delivery_cost' => 3 * 254], self::days($this->vpg));

        // the next minute's run
        $next = (new OrderSnapshots(self::$db, null, null, OrderSnapshots::QUEUE_LOCK_WAIT_SEC))->applyQueued();
        self::assertSame(['applied' => 1, 'refused' => 0, 'busy' => 0, 'left' => 0], $next);
        self::assertSame(['2026-11-11', '2'], array_values(array_map('strval', (array) self::$db->one('SELECT day, snapshot_version FROM sale_order WHERE channel_id = ? '
            . "AND order_ref = '1191'", [$this->vpg]))));
        self::assertSame(['2026-11-11|delivery_cost' => 254, self::DAY . '|delivery_cost' => 2 * 254], self::days($this->vpg), 'its delivery cost went with its day');
        self::assertSame([], Invariants::check(self::$db));
        $this->assertRebuilds();
    }
}
