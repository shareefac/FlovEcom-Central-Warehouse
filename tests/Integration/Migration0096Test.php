<?php

declare(strict_types=1);

namespace CW\Tests\Integration;

use CW\Db;
use CW\Schema\SqlSplitter;
use CW\Tests\Support\IntegrationTestCase;
use CW\Tests\Support\MigrationFixture;

/**
 * 0096 (the PayPal choice, CW-1177; docs/decisions.md PPF82; first numbered 0094, renumbered when CW-1230 took 0094 and 0095), applied to a scratch
 * schema at 0095 (the live release dce2530e's last) that holds a
 * PayPal row that needs a look: 0096 adds ONE new, empty table, paypal_txn_choice (a person's close of such a row, kept with who and when, made
 * void later, never deleted), and changes nothing else (no column, key, row or setting of any other table). Run twice = once; stopped after each
 * statement in turn and run again from the start: the same end state. Its rules: at most one live choice per row (a generated column, UNIQUE),
 * the two choices only, the two look reasons a person may close only, a void choice says why and when, a live one says neither.
 */
final class Migration0096Test extends IntegrationTestCase
{
    private const FILE = '0096_paypal_choice.sql';

    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            MigrationFixture::drop('m96', $this->dir);
        }
    }

    /** @return array<string, mixed> */
    private static function state(Db $db): array
    {
        return [
            'cols' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', column_name, ':', column_type, ':', is_nullable, ':', COALESCE(column_default, 'NULL'), ':', "
                . "extra) FROM information_schema.columns WHERE table_schema = DATABASE() ORDER BY 1")),
            'tables' => array_map('strval', $db->column('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY 1')),
            'keys' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', index_name, ':', column_name, ':', seq_in_index, ':', non_unique) FROM information_schema.statistics "
                . 'WHERE table_schema = DATABASE() ORDER BY 1')),
            'checks' => array_map('strval', $db->column("SELECT CONCAT(constraint_name, ':', check_clause) FROM information_schema.check_constraints "
                . 'WHERE constraint_schema = DATABASE() ORDER BY 1')),
            'settings' => (int) $db->value('SELECT COUNT(*) FROM app_setting'),
            'txn' => $db->all('SELECT * FROM paypal_txn ORDER BY id'),
            'runs' => $db->all('SELECT * FROM paypal_run ORDER BY id'),
        ];
    }

    public function testOneNewEmptyTableAndItRunsAgainCleanlyFromAnyStop(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . self::FILE);
        self::assertDoesNotMatchRegularExpression('/\bDELETE\s+FROM\b|\bUPDATE\s+\w+\s+SET\b|\bINSERT\s+INTO\b|\bDROP\s+(TABLE|COLUMN|INDEX)\b|\bALTER\s+TABLE\b/i', $sql,
            'nothing is written, changed, altered or dropped: one new table');
        self::assertStringContainsString('HOW IT IS APPLIED', $sql);
        self::assertStringContainsString('WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND', $sql);
        $files = array_map('basename', glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: []);
        sort($files, SORT_STRING);
        $at = array_search(self::FILE, $files, true);
        self::assertIsInt($at);
        // (OV18's 0097 follows it: the newest-migration check is Migration0097Test's)
        self::assertSame('0097_part_refunded.sql', $files[$at + 1] ?? null, 'followed by OV18\'s 0097');
        self::assertSame('0095_order_allocation_by_reference.sql', $files[$at - 1], 'on top of the live release\'s 0095 (dce2530e: CW-1230\'s 0094 and 0095)');

        /** @var Db $db */
        [$db, $this->dir] = MigrationFixture::upTo('m96', $files[$at - 1]);
        $db->exec("INSERT INTO channel (code, name, mode) VALUES ('vapeandgo', 'Vape and Go', 'live')");
        $ch = (int) $db->value('SELECT id FROM channel');
        $run = $db->insert("INSERT INTO paypal_run (account, channel_id, kind, from_day, to_day, state, actor, started_at, finished_at) VALUES ('vapeandgo', ?, 'nightly', "
            . "'2026-12-03', '2026-12-03', 'ok', 'system:paypal_fees', NOW(6), NOW(6))", [$ch]);
        $db->exec("INSERT INTO paypal_txn (account, channel_id, txn_id, event_code, status, initiated_at, day, currency, amount_pence, fee_pence, invoice_state, custom_state, "
            . "kind, count_state, look_reason, due, first_run, last_run, read_at, changed_at) VALUES ('vapeandgo', ?, '9TESTMADEUP0001', 'T0006', 'S', '2026-12-03 22:09:11', "
            . "'2026-12-03', 'GBP', -35395, 0, 'none', 'none', 'sale', 'look', 'sign', 0, ?, ?, NOW(6), NOW(6))", [$ch, $run, $run]);
        $before = self::state($db);
        self::assertSame([self::FILE], MigrationFixture::migrateRest($db, $this->dir, self::FILE));
        $after = self::state($db);
        self::assertSame(['paypal_txn_choice'], array_values(array_diff($after['tables'], $before['tables'])), 'one new table');
        self::assertSame([], array_values(array_filter(array_diff($after['cols'], $before['cols']), static fn (string $c): bool => !str_starts_with($c, 'paypal_txn_choice.'))),
            'no column of another table');
        self::assertSame([], array_values(array_filter(array_diff($after['keys'], $before['keys']), static fn (string $c): bool => !str_starts_with($c, 'paypal_txn_choice.'))),
            'no key of another table');
        self::assertSame([], array_values(array_diff($before['checks'], $after['checks'])), 'every rule before stays');
        self::assertSame([$before['settings'], $before['txn'], $before['runs']], [$after['settings'], $after['txn'], $after['runs']], 'no row changed, no setting added');
        self::assertSame(0, (int) $db->value('SELECT COUNT(*) FROM paypal_txn_choice'), 'empty');
        $cols = array_map('strval', $db->column("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'paypal_txn_choice' "
            . 'ORDER BY ordinal_position'));
        self::assertSame(['id', 'txn_row', 'account', 'choice', 'note', 'look_reason_at', 'money_sig', 'state', 'void_reason', 'made_by', 'made_actor', 'made_at', 'void_by',
            'void_actor', 'void_at', 'live_row'], $cols);
        // round 1 (R9): the live choices by the unique key (PP7's walk), the list by state then the newest close (no scan of the void history)
        $keys = array_map('strval', $db->column("SELECT CONCAT(index_name, ':', GROUP_CONCAT(column_name ORDER BY seq_in_index)) AS k FROM information_schema.statistics "
            . "WHERE table_schema = DATABASE() AND table_name = 'paypal_txn_choice' GROUP BY index_name ORDER BY index_name"));
        self::assertContains('uq_paypal_txn_choice_live:live_row', $keys);
        self::assertContains('ix_paypal_txn_choice_state:state,made_at,id', $keys);
        foreach (['name', 'email', 'payer', 'address', 'phone', 'invoice_id', 'custom_field'] as $personal) {
            self::assertNotContains($personal, $cols, 'nothing personal');
        }

        // its rules
        $txn = (int) $db->value('SELECT id FROM paypal_txn');
        $staff = $db->insert("INSERT INTO staff_user (username, email, display_name, password_hash) VALUES ('m96', 'm96@example.com', 'M96', 'x')");
        $sig = str_repeat('ab', 32);
        $ins = static fn (array $over = []): int => $db->insert('INSERT INTO paypal_txn_choice (txn_row, account, choice, note, look_reason_at, money_sig, state, void_reason, '
            . 'made_by, made_actor, made_at, void_by, void_actor, void_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(6), ?, ?, ?)', array_values(array_replace(['txn_row' => $txn,
                'account' => 'vapeandgo', 'choice' => 'not_business', 'note' => null, 'look_reason_at' => 'sign', 'money_sig' => $sig, 'state' => 'live', 'void_reason' => null,
                'made_by' => $staff, 'made_actor' => 'staff:' . $staff, 'void_by' => null, 'void_actor' => null, 'void_at' => null], $over)));
        $first = $ins();
        self::assertSame($txn, (int) $db->value('SELECT live_row FROM paypal_txn_choice WHERE id = ?', [$first]), 'live: its row in the unique column');
        self::assertSame(1062, self::mysqlError(static fn () => $ins()), 'a second live choice of one row is refused');
        $db->exec("UPDATE paypal_txn_choice SET state = 'void', void_reason = 'reopened', void_by = ?, void_actor = ?, void_at = NOW(6) WHERE id = ?",
            [$staff, 'staff:' . $staff, $first]);
        self::assertNull($db->value('SELECT live_row FROM paypal_txn_choice WHERE id = ?', [$first]), 'void: out of the unique column');
        $second = $ins(['choice' => 'business_cost', 'note' => 'a made-up note']);
        self::assertGreaterThan($first, $second, 'a new live choice once the first is void');
        // CW's own voids carry the actor only (R7)
        $db->exec("UPDATE paypal_txn_choice SET state = 'void', void_reason = 'changed', void_actor = 'system:paypal_fees', void_at = NOW(6) WHERE id = ?", [$second]);
        self::assertSame('changed', $db->value('SELECT void_reason FROM paypal_txn_choice WHERE id = ?', [$second]));
        $third = $ins(['choice' => 'business_cost']);
        $db->exec("UPDATE paypal_txn_choice SET state = 'void', void_reason = 'not_needed', void_actor = 'system:paypal_fees', void_at = NOW(6) WHERE id = ?", [$third]);
        self::assertSame(0, (int) $db->value("SELECT COUNT(*) FROM paypal_txn_choice WHERE state = 'live'"), 'none live: each broken row below meets its rule, never the unique key');
        foreach ([
            'another choice' => ['choice' => 'count_it'],
            'another reason' => ['look_reason_at' => 'currency', 'state' => 'void', 'void_reason' => 'changed', 'void_actor' => 'system:paypal_fees', 'void_at' => '2026-12-04 10:00:00'],
            'a sig that is not one' => ['money_sig' => 'not-a-hash', 'state' => 'void', 'void_reason' => 'changed', 'void_actor' => 'system:paypal_fees', 'void_at' => '2026-12-04 10:00:00'],
            'void without why' => ['state' => 'void', 'void_actor' => 'system:paypal_fees', 'void_at' => '2026-12-04 10:00:00'],
            'void without when' => ['state' => 'void', 'void_reason' => 'changed', 'void_actor' => 'system:paypal_fees'],
            'void without who' => ['state' => 'void', 'void_reason' => 'changed', 'void_at' => '2026-12-04 10:00:00'],
            'live with a why' => ['void_reason' => 'changed'],
            // round 1 (R7): NULL-safe; live = every void column empty; void = why and when (and the actor); a person only on 'reopened'
            'live with a person who opened it' => ['void_by' => $staff],
            'live with an actor' => ['void_actor' => 'system:paypal_fees'],
            'live with a time' => ['void_at' => '2026-12-04 10:00:00'],
            'reopened without the person' => ['state' => 'void', 'void_reason' => 'reopened', 'void_actor' => 'staff:' . $staff, 'void_at' => '2026-12-04 10:00:00'],
            'changed with a person' => ['state' => 'void', 'void_reason' => 'changed', 'void_by' => $staff, 'void_actor' => 'staff:' . $staff, 'void_at' => '2026-12-04 10:00:00'],
            'not_needed with a person' => ['state' => 'void', 'void_reason' => 'not_needed', 'void_by' => $staff, 'void_actor' => 'staff:' . $staff,
                'void_at' => '2026-12-04 10:00:00'],
            'void with a person but no why' => ['state' => 'void', 'void_by' => $staff, 'void_actor' => 'staff:' . $staff, 'void_at' => '2026-12-04 10:00:00'],
            'a note of 201 characters' => ['note' => str_repeat('n', 201)],
        ] as $what => $over) {
            $code = self::mysqlError(static fn () => $ins($over));
            self::assertContains($code, [1265, 1406, 3819], "{$what}: refused ({$code})");
        }
        $db->exec('DELETE FROM paypal_txn_choice');

        // Run twice = once; stopped after each statement in turn, then run again from the start: the same end state.
        $statements = SqlSplitter::split($sql);
        self::assertNotEmpty($statements);
        foreach ($statements as $st) {
            $db->pdo()->exec($st);
        }
        self::assertSame($after, self::state($db), 'every statement again changes nothing');
        for ($stop = 0; $stop < count($statements); $stop++) {
            $db->pdo()->exec('DROP TABLE IF EXISTS paypal_txn_choice');
            for ($i = 0; $i <= $stop; $i++) {
                $db->pdo()->exec($statements[$i]);
            }
            foreach ($statements as $st) {
                $db->pdo()->exec($st);
            }
            self::assertSame($after, self::state($db), "stopped after statement {$stop}: the same end");
        }
    }
}
