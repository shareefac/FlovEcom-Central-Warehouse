<?php

declare(strict_types=1);

namespace CW\Tests\Integration;

use CW\Db;
use CW\Schema\SqlSplitter;
use CW\Tests\Support\IntegrationTestCase;
use CW\Tests\Support\MigrationFixture;

/**
 * 0097 (docs/decisions.md OV18: the Dashboard's "Sent in part" in two columns, the owner 8 Dec 2026), applied to a scratch schema at 0096 (the
 * live release 38a1bdc0's last) that holds a day of the Dashboard's facts: 0097 adds ONE column, owner_day_fact.part_refunded (INT, NOT NULL,
 * 0), at the end, and changes nothing else (no other column, key, rule, row or setting); the row it finds keeps every figure and reads 0; the
 * release before's write (its own column list, OwnerDayFacts::FIELDS of 38a1bdc0) still works on it. Run twice = once; stopped after each
 * statement in turn and run again from the start: the same end state.
 */
final class Migration0097Test extends IntegrationTestCase
{
    private const FILE = '0097_part_refunded.sql';

    /** 38a1bdc0's OwnerDayFacts::FIELDS: the columns the release before writes. */
    private const OLD_FIELDS = ['paid', 'counted', 'nothing_left', 'refunded', 'goods_refund_inc', 'delivery_refund_inc', 'discount_inc', 'goods_inc', 'resends',
        'resent_orders', 'resend_cost', 'at_loss', 'with_discount', 'part_orders', 'multi_orders', 'follow_parcels'];

    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            MigrationFixture::drop('m97', $this->dir);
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
            'facts' => $db->all('SELECT * FROM owner_day_fact ORDER BY day, channel_id'),
        ];
    }

    public function testOneColumnAtTheEndTheReleaseBeforeStillWritesAndItRunsAgainCleanlyFromAnyStop(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . self::FILE);
        self::assertDoesNotMatchRegularExpression('/\bDELETE\s+FROM\b|\bUPDATE\s+\w+\s+SET\b|\bINSERT\s+INTO\b|\bDROP\s+(TABLE|COLUMN|INDEX)\b|\bCREATE\s+TABLE\b/i', $sql,
            'nothing is written, changed or dropped, no table made');
        self::assertStringContainsString('ALGORITHM = INSTANT', $sql);
        self::assertStringContainsString('HOW IT IS APPLIED', $sql);
        self::assertStringContainsString('WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND', $sql);
        $files = array_map('basename', glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: []);
        sort($files, SORT_STRING);
        $at = array_search(self::FILE, $files, true);
        self::assertIsInt($at);
        // (RCF's 0098 follows it: the newest-migration check is Migration0098Test's)
        self::assertSame('0098_receipt_cost_fix.sql', $files[$at + 1] ?? null, 'followed by RCF\'s 0098');
        self::assertSame('0096_paypal_choice.sql', $files[$at - 1], 'on top of the live release\'s 0096 (38a1bdc0)');

        /** @var Db $db */
        [$db, $this->dir] = MigrationFixture::upTo('m97', $files[$at - 1]);
        $db->exec("INSERT INTO channel (code, name, mode) VALUES ('vapeandgo', 'Vape and Go', 'live')");
        $ch = (int) $db->value('SELECT id FROM channel');
        $marks = implode(', ', array_fill(0, count(self::OLD_FIELDS), '?'));
        $db->exec('INSERT INTO owner_day_fact (channel_id, day, ' . implode(', ', self::OLD_FIELDS) . ") VALUES (?, '2026-12-07', {$marks})",
            [$ch, ...range(1, count(self::OLD_FIELDS))]);
        $before = self::state($db);
        self::assertSame([self::FILE], MigrationFixture::migrateRest($db, $this->dir, self::FILE));
        $after = self::state($db);
        self::assertSame(['owner_day_fact.part_refunded:int:NO:0:'], array_values(array_diff($after['cols'], $before['cols'])), 'one new column');
        self::assertSame([], array_values(array_diff($before['cols'], $after['cols'])), 'no column changed or gone');
        self::assertSame([$before['tables'], $before['keys'], $before['checks'], $before['settings']], [$after['tables'], $after['keys'], $after['checks'], $after['settings']],
            'no table, key, rule or setting changed');
        self::assertSame('part_refunded', $db->value("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'owner_day_fact' "
            . 'ORDER BY ordinal_position DESC LIMIT 1'), 'at the end');
        $strip = static fn (array $rows): array => array_map(static fn (array $r): array => array_diff_key($r, ['part_refunded' => 0]), $rows);
        self::assertSame($before['facts'], $strip($after['facts']), 'the row keeps every figure');
        self::assertSame('0', (string) $after['facts'][0]['part_refunded']);
        // the release before's write (its own column list, its ON DUPLICATE KEY sums: OwnerDayFacts::change of 38a1bdc0) works and leaves the new
        // column alone (another day: the row above stays as it is)
        $old = 'INSERT INTO owner_day_fact (channel_id, day, ' . implode(', ', self::OLD_FIELDS) . ") VALUES (?, '2026-12-08', {$marks}) AS n "
            . 'ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(static fn (string $c): string => "{$c} = owner_day_fact.{$c} + n.{$c}", self::OLD_FIELDS));
        $db->exec($old, [$ch, ...array_fill(0, count(self::OLD_FIELDS), 1)]);
        $db->exec($old, [$ch, ...array_fill(0, count(self::OLD_FIELDS), 2)]);
        self::assertSame(['3', '3', '0'], array_values(array_map('strval', $db->one("SELECT paid, follow_parcels, part_refunded FROM owner_day_fact WHERE day = '2026-12-08'") ?? [])));
        $db->exec("DELETE FROM owner_day_fact WHERE day = '2026-12-08'");
        self::assertSame($after, self::state($db));

        // Run twice = once; stopped after each statement in turn, then run again from the start: the same end state.
        $statements = SqlSplitter::split($sql);
        self::assertCount(4, $statements);
        foreach ($statements as $st) {
            $db->pdo()->exec($st);
        }
        self::assertSame($after, self::state($db), 'every statement again changes nothing');
        for ($stop = 0; $stop < count($statements); $stop++) {
            $db->pdo()->exec('ALTER TABLE owner_day_fact DROP COLUMN part_refunded');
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
