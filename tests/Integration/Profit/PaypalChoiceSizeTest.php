<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Profit\PaypalFees;
use CW\Profit\PaypalInvariants;
use CW\Profit\PaypalLooks;
use CW\Tests\Support\IntegrationTestCase;

/**
 * Round 1, R9 (Codex 9, tester F11): the void history of the PayPal choices is never scanned. At 2,000 live and 20,000 void choices (made-up rows),
 * the page's "Closed by a person" list reads the live ones by the index (state, made_at, id), newest first, with no sort of its own; PP7 walks the
 * live ones and looks for a row with two of them by the unique key of the live ones. The EXPLAIN of each is printed (the report shows it).
 */
final class PaypalChoiceSizeTest extends IntegrationTestCase
{
    /** @return list<array<string, mixed>> */
    private static function explain(string $sql, array $params = []): array
    {
        $rows = self::$db->all('EXPLAIN ' . $sql, $params);
        foreach ($rows as $r) {
            fwrite(STDERR, '[explain] ' . json_encode(array_intersect_key(array_change_key_case($r, CASE_LOWER), array_flip(['table', 'type', 'possible_keys', 'key', 'rows',
                'filtered', 'extra']))) . "\n");
        }
        return array_map(static fn (array $r): array => array_change_key_case($r, CASE_LOWER), $rows);
    }

    public function testTheListsAndPp7ReadTheLiveChoicesByAnIndex(): void
    {
        $ch = self::makeChannel('vapeandgo', 'live');
        $run = self::$db->insert("INSERT INTO paypal_run (account, channel_id, kind, from_day, to_day, state, actor, started_at, finished_at) VALUES ('vapeandgo', ?, 'nightly', "
            . "'2026-11-01', '2026-11-30', 'ok', 'system:paypal_fees', NOW(6), NOW(6))", [$ch]);
        $staff = self::$db->insert("INSERT INTO staff_user (username, email, display_name, password_hash) VALUES ('size', 'size@example.com', 'Size', 'x')");
        for ($b = 0; $b < 4; $b++) {
            $vals = [];
            for ($i = 1; $i <= 500; $i++) {
                $n = $b * 500 + $i;
                $vals[] = sprintf("('vapeandgo', %d, 'SZ%013d', 'T0006', 'S', '2026-11-20 10:00:00', '2026-11-20', 'GBP', -1000, 0, 'none', 'none', 'sale', 'not_counted', 0, %d, %d, "
                    . 'NOW(6), NOW(6))', $ch, $n, $run, $run);
            }
            self::$db->exec('INSERT INTO paypal_txn (account, channel_id, txn_id, event_code, status, initiated_at, day, currency, amount_pence, fee_pence, invoice_state, custom_state, '
                . 'kind, count_state, due, first_run, last_run, read_at, changed_at) VALUES ' . implode(', ', $vals));
        }
        $ids = array_map('intval', self::$db->column("SELECT id FROM paypal_txn WHERE txn_id LIKE 'SZ%' ORDER BY id"));
        self::assertCount(2000, $ids);
        $sig = PaypalFees::moneySig(self::$db->one('SELECT * FROM paypal_txn WHERE id = ?', [$ids[0]]) ?? []);
        // ten void choices of each row (20,000), then one live (2,000)
        foreach (array_chunk($ids, 200) as $chunk) {
            $vals = [];
            foreach ($chunk as $id) {
                for ($k = 0; $k < 10; $k++) {
                    $vals[] = sprintf("(%d, 'vapeandgo', 'not_business', 'sign', '%s', 'void', 'reopened', %d, 'staff:%d', '2026-11-2%d 10:00:00', %d, 'staff:%d', NOW(6))", $id, $sig,
                        $staff, $staff, $k % 5, $staff, $staff);
                }
                $vals[] = sprintf("(%d, 'vapeandgo', 'business_cost', 'sign', '%s', 'live', NULL, %d, 'staff:%d', '2026-11-28 10:00:00', NULL, NULL, NULL)", $id, $sig, $staff, $staff);
            }
            self::$db->exec('INSERT INTO paypal_txn_choice (txn_row, account, choice, look_reason_at, money_sig, state, void_reason, made_by, made_actor, made_at, void_by, void_actor, '
                . 'void_at) VALUES ' . implode(', ', $vals));
        }
        self::assertSame([2000, 20000], [(int) self::$db->value("SELECT COUNT(*) FROM paypal_txn_choice WHERE state = 'live'"),
            (int) self::$db->value("SELECT COUNT(*) FROM paypal_txn_choice WHERE state = 'void'")]);
        self::$db->exec('ANALYZE TABLE paypal_txn_choice');

        $list = self::explain(PaypalLooks::CLOSED_SQL);
        $c = array_values(array_filter($list, static fn (array $r): bool => $r['table'] === 'c'))[0] ?? [];
        self::assertSame('ix_paypal_txn_choice_state', $c['key'] ?? null, 'the list: by state, the newest close first');
        self::assertStringNotContainsString('filesort', (string) ($c['extra'] ?? ''), 'no sort of its own');
        self::assertLessThan(5000, (int) ($c['rows'] ?? 0), 'the live ones only');
        $walk = self::explain(PaypalInvariants::PP7_LIVE, [0]);
        $c = array_values(array_filter($walk, static fn (array $r): bool => $r['table'] === 'c'))[0] ?? [];
        self::assertSame('uq_paypal_txn_choice_live', $c['key'] ?? null, 'PP7 walks the live ones by their unique key');
        self::assertStringNotContainsString('filesort', (string) ($c['extra'] ?? ''));
        self::assertLessThan(5000, (int) ($c['rows'] ?? 0));
        $twice = self::explain(PaypalInvariants::PP7_TWICE);
        self::assertSame('uq_paypal_txn_choice_live', $twice[0]['key'] ?? null, 'a row with two live choices: the same key');
        self::assertLessThan(5000, (int) ($twice[0]['rows'] ?? 0));
        // and the page's list itself and the check, at this size
        $t = microtime(true);
        $page = PaypalLooks::page(self::$db, '2026-11-30');
        $pageSec = microtime(true) - $t;
        self::assertCount(PaypalLooks::PAGE, $page['closed']);
        self::assertTrue($page['closed_more']);
        $t = microtime(true);
        $pp7 = array_values(array_filter(PaypalInvariants::check(self::$db), static fn (string $l): bool => str_starts_with($l, 'PP7')));
        $checkSec = microtime(true) - $t;
        self::assertSame([], $pp7);
        // the final review, row 2: every run decides every row with a live choice again (once a decideAll: rematch()'s first round), never the
        // loop guard; the first decision of these made-up rows sets what a decision keeps (its forms), the second changes nothing
        $fees = new PaypalFees(self::$db);
        $t = microtime(true);
        $first = $fees->decideAll(\CW\Caller::system('paypal_test'), 'vapeandgo', null);
        $firstSec = microtime(true) - $t;
        $t = microtime(true);
        $again = $fees->decideAll(\CW\Caller::system('paypal_test'), 'vapeandgo', null);
        $againSec = microtime(true) - $t;
        self::assertSame([2000, 0], [$first, $again], 'every live choice decided once a run; the second run moves nothing');
        self::assertSame(2000, (int) self::$db->value("SELECT COUNT(*) FROM paypal_txn WHERE txn_id LIKE 'SZ%' AND count_state = 'not_counted' AND due = 0"));
        self::assertLessThan(60.0, $againSec, 'a run re-checking 2,000 live choices');
        self::assertSame([], array_values(array_filter(PaypalInvariants::check(self::$db), static fn (string $l): bool => str_starts_with($l, 'PP'))));
        fwrite(STDERR, sprintf("[size] 2,000 live + 20,000 void choices: the page %.3f s, PP1-PP7 %.3f s; a run re-checking the 2,000: %.2f s (first %.2f s)\n",
            $pageSec, $checkSec, $againSec, $firstSec));
    }
}
