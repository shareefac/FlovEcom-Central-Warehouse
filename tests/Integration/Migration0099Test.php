<?php

declare(strict_types=1);

namespace CW\Tests\Integration;

use CW\Db;
use CW\Receiving\GoodsReceipts;
use CW\Schema\SqlSplitter;
use CW\Settings;
use CW\Tests\Support\IntegrationTestCase;
use CW\Tests\Support\MigrationFixture;

/**
 * 0099 (CW-1237, docs/decisions.md GIP4; builder G2, 8 Dec 2026): the setting receiving.price_gap_pct (10, the owner's "more than 10% away from the
 * order's price") with its baseline in the history, on top of builder G1's 0098 (RCF) on the 8 Dec release r4's 0097; nothing else changes (no
 * table, column or key, no other row); a second run adds nothing, and so does a run stopped after its first statement and started again.
 */
final class Migration0099Test extends IntegrationTestCase
{
    private const FILE = '0099_receiving_price_gap.sql';

    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            MigrationFixture::drop('m99', $this->dir);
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
            'other_settings' => $db->all("SELECT setting_key, CAST(value_json AS CHAR) AS v FROM app_setting WHERE setting_key <> 'receiving.price_gap_pct' ORDER BY setting_key"),
            'setting' => $db->all("SELECT setting_key, value_type, CAST(value_json AS CHAR) AS v, provisional, decision FROM app_setting WHERE setting_key = 'receiving.price_gap_pct'"),
            'history' => $db->all("SELECT subject_key, version, action, actor FROM config_change WHERE subject_type = 'setting' AND subject_key = 'receiving.price_gap_pct' "
                . 'ORDER BY version'),
            'other_history' => (int) $db->value("SELECT COUNT(*) FROM config_change WHERE NOT (subject_type = 'setting' AND subject_key = 'receiving.price_gap_pct')"),
        ];
    }

    public function testOneSettingWithItsBaselineAndItRunsAgainCleanly(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . self::FILE);
        self::assertDoesNotMatchRegularExpression('/\bDELETE\s+FROM\b|\bUPDATE\s+\w+\s+SET\b|\bDROP\s+(TABLE|COLUMN|INDEX)\b|\bALTER\s+TABLE\b|\bCREATE\s+TABLE\b/i', $sql,
            'nothing is changed, altered, dropped or made: two rows');
        self::assertStringContainsString('HOW IT IS APPLIED', $sql);
        self::assertStringContainsString('WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND', $sql);
        $files = array_map('basename', glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: []);
        sort($files, SORT_STRING);
        $at = array_search(self::FILE, $files, true);
        self::assertIsInt($at);
        self::assertSame('0100_carrier_label_placed.sql', $files[$at + 1] ?? null, 'followed by CW-1247\'s 0100');
        self::assertSame('0098_receipt_cost_fix.sql', $files[$at - 1], 'on top of RCF\'s 0098 (6739287c), on the 8 Dec release r4\'s 0097');
        self::assertSame(GoodsReceipts::PRICE_GAP_SETTING, 'receiving.price_gap_pct');
        self::assertSame(['min' => 0, 'max' => 100, 'required' => true], Settings::RULES[GoodsReceipts::PRICE_GAP_SETTING], 'a whole percent, 0 to 100, always set');

        /** @var Db $db */
        [$db, $this->dir] = MigrationFixture::upTo('m99', $files[$at - 1]);
        $before = self::state($db);
        self::assertSame([], $before['setting'], 'not there before');
        self::assertSame([self::FILE], MigrationFixture::migrateRest($db, $this->dir, self::FILE));
        $after = self::state($db);
        self::assertSame([['setting_key' => 'receiving.price_gap_pct', 'value_type' => 'int', 'v' => '10', 'provisional' => 1, 'decision' => 'GIP2']], $after['setting']);
        self::assertSame([['subject_key' => 'receiving.price_gap_pct', 'version' => 1, 'action' => 'baseline', 'actor' => 'system:migrate']], $after['history'],
            'its history starts with its baseline');
        foreach (['cols', 'tables', 'keys', 'other_settings', 'other_history'] as $k) {
            self::assertSame($before[$k], $after[$k], "{$k}: nothing else changes");
        }
        // Again, and from a stop after the first statement: the same end state (the same key, the baseline once).
        $statements = SqlSplitter::split($sql);
        self::assertCount(2, $statements);
        foreach ($statements as $st) {
            $db->pdo()->exec($st);
        }
        self::assertSame($after, self::state($db), 'a second run adds nothing');
        $db->pdo()->exec("DELETE FROM config_change WHERE subject_type = 'setting' AND subject_key = 'receiving.price_gap_pct'");
        $db->pdo()->exec("DELETE FROM app_setting WHERE setting_key = 'receiving.price_gap_pct'");
        $db->pdo()->exec($statements[0]);
        foreach ($statements as $st) {
            $db->pdo()->exec($st);
        }
        self::assertSame($after, self::state($db), 'stopped after the first statement, run again: the same');
    }
}
