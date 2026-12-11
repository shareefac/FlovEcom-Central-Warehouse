<?php

declare(strict_types=1);

namespace CW\Tests\Integration;

use CW\Db;
use CW\Schema\SqlSplitter;
use CW\Tests\Support\IntegrationTestCase;
use CW\Tests\Support\MigrationFixture;

/**
 * 0101 (CW-1259, docs/decisions.md PH22-PH30): take-backs. The kind of record TRB with its number series and its rule's baseline (every rule
 * off), the two new entry kinds of what a customer owes with the two CHECKs that name the kinds made again (the rows already there kept), and
 * who keeps take-backs (doc.TRB.post: the jobs of doc.TRD.post's stored row, with its baseline); nothing else changes (no table, no other
 * column or key, no setting); a second run adds nothing, and so does a run stopped after any statement and started again.
 */
final class Migration0101Test extends IntegrationTestCase
{
    private const FILE = '0101_handover_takeback.sql';

    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            MigrationFixture::drop('m101', $this->dir);
        }
    }

    /** @return array<string, mixed> */
    private static function state(Db $db): array
    {
        return [
            'cols' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', column_name, ':', column_type, ':', is_nullable) FROM information_schema.columns "
                . 'WHERE table_schema = DATABASE() ORDER BY 1')),
            'tables' => array_map('strval', $db->column('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY 1')),
            'keys' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', index_name, ':', column_name, ':', seq_in_index) FROM information_schema.statistics "
                . 'WHERE table_schema = DATABASE() ORDER BY 1')),
            'checks' => array_map('strval', $db->column("SELECT CONCAT(constraint_name, ':', check_clause) FROM information_schema.check_constraints "
                . 'WHERE constraint_schema = DATABASE() ORDER BY 1')),
            'types' => $db->all('SELECT code, prefix, name, phase, CAST(review_rule AS CHAR) AS rr, CAST(approval_rule AS CHAR) AS ar, size_approval, size_units, size_value, '
                . 'CAST(reject_action AS CHAR) AS ra FROM document_type ORDER BY code'),
            'series' => array_map('strval', $db->column('SELECT prefix FROM number_series ORDER BY prefix')),
            'perms' => $db->all('SELECT permission, roles FROM role_permission ORDER BY permission'),
            'history' => $db->all('SELECT subject_type, subject_key, version, action, CAST(state AS CHAR) AS st FROM config_change ORDER BY subject_type, subject_key, version'),
            'settings' => (int) $db->value('SELECT COUNT(*) FROM app_setting'),
            'entries' => $db->all('SELECT id, counterparty_id, CAST(kind AS CHAR) AS kind, amount, reference FROM counterparty_entry ORDER BY id'),
        ];
    }

    public function testTheKindItsEntriesAndWhoKeepsItAndItRunsAgainCleanly(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . self::FILE);
        self::assertDoesNotMatchRegularExpression('/\bDELETE\s+FROM\b|\bUPDATE\s+\w+\s+SET\b|\bDROP\s+(TABLE|COLUMN|INDEX)\b|\bCREATE\s+TABLE\b/i', $sql,
            'nothing is deleted, updated, dropped or made: one ALTER of the entry kinds and the new rows');
        self::assertStringContainsString('HOW IT IS APPLIED', $sql);
        self::assertStringContainsString('WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND', $sql);
        $files = array_map('basename', glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: []);
        sort($files, SORT_STRING);
        $at = array_search(self::FILE, $files, true);
        self::assertIsInt($at);
        // Not asserted the newest: CW-1211's 0102 (reorder_own_sales) may follow it; whatever follows is not run here (migrateRest stops at 0101).
        self::assertSame('0100_carrier_label_placed.sql', $files[$at - 1], 'on top of CW-1247\'s 0100 (the live cd6429b4)');

        /** @var Db $db */
        [$db, $this->dir] = MigrationFixture::upTo('m101', $files[$at - 1]);
        // A customer with a payment received already (the rows a live table might hold): kept as they are.
        $cp = $db->insert("INSERT INTO counterparty (kind, name, created_actor) VALUES ('unit', 'Unit 6', 'test')");
        $db->exec("INSERT INTO counterparty_entry (counterparty_id, kind, amount, paid_on, reference, created_actor) VALUES (?, 'payment', -5.00, '2026-12-01', 'BACS 1', 'test')", [$cp]);
        $before = self::state($db);
        self::assertSame([self::FILE], MigrationFixture::migrateRest($db, $this->dir, self::FILE));
        $after = self::state($db);
        foreach (['tables', 'keys'] as $k) {
            self::assertSame($before[$k], $after[$k], "{$k}: nothing else changes");
        }
        self::assertSame(['counterparty_entry.kind:enum(\'handover\',\'handover_reversal\',\'payment\',\'payment_reversal\',\'takeback\',\'takeback_reversal\'):NO'],
            array_values(array_diff($after['cols'], $before['cols'])), 'one column: the entry kinds');
        self::assertSame($before['entries'], $after['entries'], 'the rows there are kept');
        self::assertSame($before['settings'], $after['settings'], 'no setting');
        $changed = array_values(array_diff($after['checks'], $before['checks']));
        self::assertCount(2, $changed, 'the two CHECKs that name the kinds');
        self::assertStringStartsWith('ck_counterparty_entry_links:', $changed[0]);
        self::assertStringStartsWith('ck_counterparty_entry_sign:', $changed[1]);
        foreach ($changed as $c) {
            // information_schema writes the clause's quotes escaped (_utf8mb4\'takeback\').
            self::assertMatchesRegularExpression("/\\\\?'takeback\\\\?'/", $c);
            self::assertMatchesRegularExpression("/\\\\?'takeback_reversal\\\\?'/", $c);
        }
        self::assertSame([['code' => 'TRB', 'prefix' => 'TRB', 'name' => 'Take-back from a shop', 'phase' => 'H', 'rr' => 'none', 'ar' => 'none', 'size_approval' => 0,
            'size_units' => 500, 'size_value' => 2000, 'ra' => 'reverse']], array_values(array_filter($after['types'], static fn (array $t): bool => $t['code'] === 'TRB')));
        self::assertSame(array_values(array_filter($before['types'], static fn (array $t): bool => $t['code'] !== 'TRB')),
            array_values(array_filter($after['types'], static fn (array $t): bool => $t['code'] !== 'TRB')), 'no other kind changes');
        self::assertSame(['TRB'], array_values(array_diff($after['series'], $before['series'])));
        self::assertSame([['permission' => 'doc.TRB.post', 'roles' => 'purchasing_manager,purchasing_desk']], array_values(array_diff_key(
            array_column($after['perms'], null, 'permission'), array_column($before['perms'], null, 'permission'))));
        $new = array_values(array_filter($after['history'], static fn (array $h): bool => !in_array($h, $before['history'], true)));
        self::assertSame([['document_rule', 'TRB', 1, 'baseline'], ['permission', 'doc.TRB.post', 1, 'baseline']],
            array_map(static fn (array $h): array => [(string) $h['subject_type'], (string) $h['subject_key'], (int) $h['version'], (string) $h['action']], $new));

        // Again, and from a stop after each statement: the same end state (the ALTER once, each row and baseline once).
        $statements = SqlSplitter::split($sql);
        foreach ($statements as $st) {
            $db->pdo()->exec($st);
        }
        self::assertSame($after, self::state($db), 'a second run adds nothing');
        foreach (array_keys($statements) as $stop) {
            $db->pdo()->exec("DELETE FROM config_change WHERE (subject_type = 'document_rule' AND subject_key = 'TRB') OR (subject_type = 'permission' AND subject_key = 'doc.TRB.post')");
            $db->pdo()->exec("DELETE FROM role_permission WHERE permission = 'doc.TRB.post'");
            $db->pdo()->exec("DELETE FROM number_series WHERE prefix = 'TRB'");
            $db->pdo()->exec("DELETE FROM document_type WHERE code = 'TRB'");
            foreach (array_slice($statements, 0, $stop + 1) as $st) {
                $db->pdo()->exec($st);
            }
            foreach ($statements as $st) {
                $db->pdo()->exec($st);
            }
            $again = self::state($db);
            // config_change keeps its own order by version; ids of the rows made again are not compared.
            self::assertSame($after, $again, "stopped after statement {$stop}, run again: the same");
        }

        // The doc.TRD.post row the owner changed on the screen: doc.TRB.post takes those jobs (the same jobs as hand-overs).
        $db->pdo()->exec("DELETE FROM config_change WHERE subject_type = 'permission' AND subject_key = 'doc.TRB.post'");
        $db->pdo()->exec("DELETE FROM role_permission WHERE permission = 'doc.TRB.post'");
        $db->pdo()->exec("UPDATE role_permission SET roles = 'purchasing_manager' WHERE permission = 'doc.TRD.post'");
        foreach ($statements as $st) {
            $db->pdo()->exec($st);
        }
        self::assertSame('purchasing_manager', (string) $db->value("SELECT roles FROM role_permission WHERE permission = 'doc.TRB.post'"));
    }
}
