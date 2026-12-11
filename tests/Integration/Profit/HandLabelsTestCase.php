<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Caller;
use CW\CwException;
use CW\Profit\DeliveryBills;
use CW\Profit\LabelDestinations;
use CW\Profit\OrderSnapshots;
use CW\Profit\ProfitDays;
use CW\Profit\RoyalMailBills;
use CW\Tests\Support\RmBill;
use CW\Tests\Support\RmFixtures;
use CW\Tests\Support\StockTestCase;
use CW\Tests\Support\TestDb;

/**
 * CW-1247 (docs/decisions.md MC39): the fixture of the hand-placed labels' tests (HandPlacedLabelsTest; the one-off tool's test in
 * cw_work/cw1247_hand_labels/tool/tests): account 0706703000 as production has it (rule 1: a manual label names nobody; Hayati's party served
 * from 2020 and in CW from 1 Nov; Elux Salt's served and in CW only from 5 Dec), five hand labels held shop_unknown with their paid orders, one
 * parked hand label (5534), Vape and Go's labels on their parcels, one bill whose 24 Nov row has a day line split by the holders. Made-up numbers.
 */
abstract class HandLabelsTestCase extends StockTestCase
{
    protected const START = '2026-10-28 10:28:00.000000';
    protected const TICKET = 'CW-1247';

    protected int $vpg;
    protected int $ef;
    protected int $hy;
    protected int $ex;
    /** @var array{account: int, vpg_party: int, ef_party: ?int, hayati: int} */
    protected array $acct;
    protected int $elux;
    protected int $bill;
    /** @var array<string, ?string> */
    protected array $restore = [];
    /** tracking number => [shop, order number] of the hand labels the owner placed */
    protected array $hand = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->vpg = (int) $this->site('vapeandgo', 'live')->channelId;
        $this->ef = (int) $this->site('electrofag', 'live')->channelId;
        $this->hy = (int) $this->site('hayativapes', 'shadow')->channelId;
        $this->ex = (int) $this->site('eluxsalt', 'shadow')->channelId;
        self::$db->exec("UPDATE channel SET kind = 'orders_only', name = 'Hayati Vapes' WHERE id = ?", [$this->hy]);
        self::$db->exec("UPDATE channel SET kind = 'orders_only', name = 'Elux Salt' WHERE id = ?", [$this->ex]);
        foreach ([$this->vpg, $this->ef] as $ch) {
            self::$db->exec("INSERT INTO reservation (channel_id, order_ref, status, committed_at, created_at) VALUES (?, '9000000', 'committed', ?, ?)",
                [$ch, self::START, self::START]);
        }
        $this->setting('profit.money_from_hayativapes', '2026-11-01');
        $this->setting('profit.money_from_eluxsalt', '2026-11-01');
        $this->acct = RmFixtures::account(self::$db, $this->vpg, $this->ef);
        // as production: Hayati's party linked from 1 Nov; Elux's party served and linked only from 5 Dec, its 8-digit form its rule
        self::$db->exec("UPDATE delivery_party SET channel_id = ?, channel_from = '2026-11-01' WHERE id = ?", [$this->hy, $this->acct['hayati']]);
        $this->elux = (int) self::$db->insert("INSERT INTO delivery_party (code, name, channel_id, channel_from) VALUES ('eluxsalt', 'Elux Salt', ?, '2026-12-05')", [$this->ex]);
        self::$db->exec("INSERT INTO carrier_account_party (account_id, party_id, from_day) VALUES (?, ?, '2026-12-05')", [$this->acct['account'], $this->elux]);
        self::$db->exec("INSERT INTO carrier_party_rule (account_id, priority, channel_code, ref_form, party_id) VALUES (?, 6, NULL, 'digits_8', ?)",
            [$this->acct['account'], $this->elux]);
        // as production (R10 d): a WooCommerce order's CW ref is its order number
        $this->order($this->hy, '2975', '2975', '2026-11-07T10:00:00Z');
        $this->order($this->hy, '3056', '3056', '2026-11-18T10:00:00Z');
        $this->order($this->ex, '446', '446', '2026-11-21T10:00:00Z');
        $this->order($this->ex, '447', '447', '2026-11-21T11:00:00Z');
        $this->order($this->ex, '464', '464', '2026-12-02T09:00:00Z');
        self::vpgOrder($this->vpg, '1001', '1360001', '2026-11-11T09:00:00Z', ['JV000001001GB' => '2026-11-12T10:00:00Z']);
        self::vpgOrder($this->vpg, '1002', '1360002', '2026-11-23T09:00:00Z', ['JV000001002GB' => '2026-11-24T10:00:00Z']);
        $manual = ['channel_code' => 'manual'];
        $tpm = 'TPM24HV';
        RmFixtures::labels(self::rm(), self::system(), $this->acct['account'], [
            RmFixtures::label('JV000001001GB', $tpm, '2026-11-12', '1360001'),
            RmFixtures::label('JV000002975GB', $tpm, '2026-11-12', '2975', $manual),
            RmFixtures::label('JV000003056GB', $tpm, '2026-11-20', '3056', $manual),
            RmFixtures::label('JV000005534GB', $tpm, '2026-11-20', '5534', $manual), // stays parked: not in the list
            RmFixtures::label('JV000000446GB', $tpm, '2026-11-24', '446', $manual),
            RmFixtures::label('JV000000447GB', $tpm, '2026-11-24', '447', $manual),
            RmFixtures::label('JV000001002GB', $tpm, '2026-11-24', '1360002'),
            RmFixtures::label('JV000000464GB', 'TPL48HV', '2026-12-02', '464', $manual),
        ], 'report');
        // 24 Nov: 2 units billed for 3 labels: each priced 338, the day line -338 split by the holders (held 2 of 3: -225), as production's rows
        $this->bill = (int) self::rm()->upload(self::system(), $this->acct['account'], RmBill::page([RmBill::line('2026-11-12', 'TPM', 2, 676, '943'),
            RmBill::line('2026-11-20', 'TPM', 2, 676, '943'), RmBill::line('2026-11-24', 'TPM', 2, 676, '943'), RmBill::line('2026-12-02', 'TPL', 1, 254, '943')]))['invoice_id'];
        $this->hand = ['JV000002975GB' => [$this->hy, '2975'], 'JV000003056GB' => [$this->hy, '3056'], 'JV000000446GB' => [$this->ex, '446'],
            'JV000000447GB' => [$this->ex, '447'], 'JV000000464GB' => [$this->ex, '464']];
    }

    protected function tearDown(): void
    {
        if (property_exists(RoyalMailBills::class, 'placeFault')) {
            RoyalMailBills::$placeFault = null; // D7's test fault never outlives its test
        }
        self::$db->exec('UPDATE app_setting SET value_json = JSON_QUOTE(?) WHERE setting_key = ?', ['', RoyalMailBills::HOLD_SETTING]);
        foreach ($this->restore as $key => $json) {
            self::$db->exec('UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = ?', [$json ?? '""', $key]);
        }
        $this->restore = [];
        parent::tearDown();
    }

    protected function setting(string $key, string $value): void
    {
        if (!array_key_exists($key, $this->restore)) {
            $old = self::$db->value('SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = ?', [$key]);
            $this->restore[$key] = $old === null ? null : (string) $old;
        }
        self::$db->exec('UPDATE app_setting SET value_json = JSON_QUOTE(?) WHERE setting_key = ?', [$value, $key]);
    }

    protected static function system(): Caller
    {
        return Caller::system('cw1247_place_labels');
    }

    protected static function rm(?\CW\Db $db = null): RoyalMailBills
    {
        return new RoyalMailBills($db ?? self::$db);
    }

    /** A money channel's order (one unit of a CW code), paid at $paid (null: not paid), no parcel (as the November history of both shops). */
    /** @var array<string, string> "channel|ref" => the CW code of its one line (a later snapshot of the order names the same) */
    protected array $codes = [];

    protected function order(int $ch, string $ref, string $no, ?string $paid, int $version = 1, ?string $placed = null, array $parcels = []): void
    {
        (new OrderSnapshots(self::$db))->store($ch, $ref, $this->body($ch, $ref, $no, $paid, $version, $placed, $parcels), 'api');
    }

    /**
     * A money channel's order body (one unit of a CW code; its Woo parcels: tracking => [label time, service code]).
     *
     * @param array<string, array{0: string, 1: string}> $parcels
     * @return array<string, mixed>
     */
    protected function body(int $ch, string $ref, string $no, ?string $paid, int $version = 1, ?string $placed = null, array $parcels = []): array
    {
        $code = $this->codes[$ch . '|' . $ref] ??= (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$this->item('legacy')]);
        $p = [];
        $i = 0;
        foreach ($parcels as $tracking => [$label, $service]) {
            $p[] = ['parcel_ref' => 'wpa:' . ((int) $ref * 10 + $i++), 'tracking_no' => $tracking, 'carrier' => 'royal_mail', 'service_code' => $service, 'service' => '',
                'status' => 'generated', 'label_at' => $label, 'shipped_at' => $label, 'manual' => false, 'partial' => false];
        }
        return ['v' => 1, 'version' => $version, 'order_no' => $no, 'status' => $paid === null ? 'pending' : 'completed',
            'placed_at' => $placed ?? $paid ?? '2026-11-20T09:00:00Z', 'paid_at' => $paid, 'gateway' => 'paypal', 'currency' => 'GBP', 'parent_ref' => null,
            'lines' => [['line_id' => (string) ((int) $ref * 1000 + 1), 'variant_id' => $code, 'qty' => 1,
                'price_inc' => 1200, 'discount_inc' => 0, 'cancelled' => false, 'refund_inc' => 0, 'free' => false]],
            'delivery' => ['method_id' => null, 'method' => null, 'charged_inc' => 399, 'refund_inc' => 0], 'order_refund_inc' => 0, 'grand_inc' => 1599, 'parcels' => $p,
            'payment_fee_pence' => 50];
    }

    protected static function vpgOrder(int $ch, string $ref, string $no, string $paid, array $parcels): void
    {
        $p = [];
        $i = 0;
        foreach ($parcels as $tracking => $label) {
            $p[] = ['parcel_ref' => 'odl:' . ((int) $ref * 10 + $i++), 'tracking_no' => $tracking, 'carrier' => 'royal_mail', 'service_code' => '', 'service' => '',
                'status' => 'generated', 'label_at' => $label, 'shipped_at' => $label, 'manual' => false, 'partial' => false];
        }
        (new OrderSnapshots(self::$db))->store($ch, $ref, ['v' => 1, 'version' => 1, 'order_no' => $no, 'status' => 'completed', 'placed_at' => $paid,
            'paid_at' => $paid, 'gateway' => 'globalpay', 'currency' => 'GBP', 'parent_ref' => null,
            'lines' => [['line_id' => (string) (8000000 + (int) $ref), 'variant_id' => '40123', 'qty' => 1, 'price_inc' => 1200, 'discount_inc' => 0, 'cancelled' => false,
                'refund_inc' => 0, 'free' => false]],
            'delivery' => ['method_id' => '5', 'method' => 'Royal Mail', 'charged_inc' => 399, 'refund_inc' => 0], 'order_refund_inc' => 0, 'grand_inc' => 1599,
            'parcels' => $p], 'api');
    }

    /**
     * The placement list of the hand labels as the tool reads it from its file: each label's live held price as it is now, and the shop and
     * order number it goes to.
     *
     * @param list<string>|null $only tracking numbers (default: every hand label)
     * @return list<array<string, mixed>>
     */
    protected function list(?array $only = null): array
    {
        $out = [];
        foreach ($only ?? array_keys($this->hand) as $t) {
            $a = self::$db->one("SELECT a.id, a.invoice_id, a.label_id, a.day, a.pence FROM carrier_allocation a JOIN carrier_label l ON l.id = a.label_id "
                . "WHERE l.tracking_no = ? AND a.kind = 'label' AND a.ended_at IS NULL", [$t]);
            self::assertNotNull($a, "{$t} has a live price");
            $out[] = ['alloc_id' => (int) $a['id'], 'invoice_id' => (int) $a['invoice_id'], 'label_id' => (int) $a['label_id'], 'day' => (string) $a['day'],
                'pence' => (int) $a['pence'], 'channel_id' => $this->hand[$t][0], 'order_no' => $this->hand[$t][1]];
        }
        return $out;
    }

    /** @return array<string, string> label tracking => "dest|shop|order|parcel|reason" of its live label price */
    protected static function labels(): array
    {
        $out = [];
        foreach (self::$db->all("SELECT l.tracking_no, a.dest, a.channel_id, a.order_ref, a.parcel_ref, a.held_reason FROM carrier_allocation a JOIN carrier_label l "
            . "ON l.id = a.label_id WHERE a.ended_at IS NULL AND a.kind = 'label' ORDER BY l.tracking_no") as $r) {
            $out[(string) $r['tracking_no']] = implode('|', [$r['dest'], $r['channel_id'] ?? '', $r['order_ref'] ?? '', $r['parcel_ref'] ?? '', $r['held_reason'] ?? '']);
        }
        return $out;
    }

    /** @return list<string> every live allocation's identity (what stays the same allocation from one plan to the next), sorted */
    protected static function identities(): array
    {
        $out = array_map(static fn (array $a): string => \CW\Profit\PooledPlanner::identity($a), self::$db->all('SELECT * FROM carrier_allocation WHERE ended_at IS NULL'));
        sort($out, SORT_STRING);
        return $out;
    }

    /** @return array<string, int> "day|channel|field" => pence of every profit day's delivery figures */
    protected static function figures(): array
    {
        $out = [];
        foreach (self::$db->all('SELECT day, channel_id, delivery_cost, delivery_other FROM profit_day ORDER BY day, channel_id') as $r) {
            foreach (['delivery_cost', 'delivery_other'] as $f) {
                $out[$r['day'] . '|' . $r['channel_id'] . '|' . $f] = (int) $r[$f];
            }
        }
        return $out;
    }

    /** @return array<string, int> what moved between two figures() (no zero) */
    protected static function moved(array $before, array $after): array
    {
        $out = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $k) {
            $d = ($after[$k] ?? 0) - ($before[$k] ?? 0);
            if ($d !== 0) {
                $out[$k] = $d;
            }
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    /** @return array<string, mixed> everything a refused run must leave as it was */
    protected function state(): array
    {
        return ['alloc' => self::$db->all('SELECT * FROM carrier_allocation ORDER BY id'), 'placed' => self::$db->all('SELECT * FROM carrier_label_placed ORDER BY id'),
            'figures' => self::figures(), 'due' => self::$db->all('SELECT account_id, day FROM carrier_replan_due ORDER BY account_id, day'),
            'audit' => (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'delivery_label.%'"),
            'labels' => self::$db->all('SELECT id, cw_channel_id, cw_order_ref, cw_parcel_ref, reference, channel_code FROM carrier_label ORDER BY id')];
    }

    protected static function refused(callable $fn): CwException
    {
        try {
            $fn();
        } catch (CwException $e) {
            return $e;
        }
        self::fail('expected a refusal');
    }

    /** The moves the write must make: the hand labels' prices on their orders' paid days, and Elux's share of 24 Nov's day line (-225). */
    protected function expectedMoves(): array
    {
        $m = ["2026-11-07|{$this->hy}|delivery_cost" => 338, "2026-11-18|{$this->hy}|delivery_cost" => 338, "2026-11-21|{$this->ex}|delivery_cost" => 676,
            "2026-11-24|{$this->ex}|delivery_other" => -225, "2026-12-02|{$this->ex}|delivery_cost" => 254];
        ksort($m, SORT_STRING);
        return $m;
    }

    protected function assertRebuilds(): void
    {
        foreach ([$this->vpg, $this->hy, $this->ex] as $ch) {
            foreach (['2026-11-07', '2026-11-12', '2026-11-18', '2026-11-20', '2026-11-21', '2026-11-24', '2026-12-02'] as $d) {
                $diff = array_values(array_filter(ProfitDays::differences(self::$db, $ch, $d), static fn (string $l): bool => !str_contains($l, 'row of zeros')));
                self::assertSame([], $diff, "shop {$ch} day {$d}: the kept figures are what a rebuild works out");
            }
        }
        self::assertSame([], RoyalMailBills::drift(self::$db, $this->acct['account']), 'the allocations are a plan from scratch (the placements followed)');
    }

    /**
     * R10 (a): another session that holds an order's guard (as a snapshot working it out would), makes ONE change while this one waits for it, then
     * lets it go: a php process of its own (the test box's own login and schema), started here and waited for by childEnd().
     *
     * @param list<mixed> $params
     * @return array{0: resource, 1: string, 2: string} the process, its ready file and its script
     */
    protected static function childHold(string $guard, float $holdSec, string $sql, array $params, ?string $code = null): array
    {
        $dir = sys_get_temp_dir();
        $tag = 'cw1247_child_' . bin2hex(random_bytes(4));
        $script = "{$dir}/{$tag}.php";
        $ready = "{$dir}/{$tag}.ready";
        file_put_contents($script, '<?php require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ";\n"
            . '$db = \\CW\\Tests\\Support\\TestDb::connect();' . "\n"
            . 'if ((int) $db->value("SELECT GET_LOCK(?, 0)", [' . var_export($guard, true) . ']) !== 1) { exit(3); }' . "\n"
            . 'file_put_contents(' . var_export($ready, true) . ', "held");' . "\n"
            . 'usleep(' . (int) ($holdSec * 1000000) . ');' . "\n"
            . ($code ?? ('$db->exec(' . var_export($sql, true) . ', ' . var_export($params, true) . ');')) . "\n"
            . 'usleep(150000);' . "\n"
            . '$db->value("SELECT RELEASE_LOCK(?)", [' . var_export($guard, true) . ']);' . "\n");
        $proc = proc_open([PHP_BINARY, '-d', 'memory_limit=256M', $script], [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$dir}/{$tag}.out", 'w'],
            2 => ['file', "{$dir}/{$tag}.out", 'a']], $pipes, dirname(__DIR__, 3));
        self::assertIsResource($proc);
        for ($i = 0; $i < 200 && !is_file($ready); $i++) {
            usleep(50000);
        }
        self::assertFileExists($ready, 'the other session holds the guard');
        return [$proc, $ready, $script];
    }

    /** Waits for childHold()'s process and removes its files (by name). @param array{0: resource, 1: string, 2: string} $child */
    protected static function childEnd(array $child): int
    {
        [$proc, $ready, $script] = $child;
        $code = proc_close($proc);
        $out = substr($script, 0, -4) . '.out';
        $text = is_file($out) ? (string) file_get_contents($out) : '';
        foreach ([$ready, $script, $out] as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        self::assertSame(0, $code, 'the other session ended cleanly: ' . $text);
        return $code;
    }
}
