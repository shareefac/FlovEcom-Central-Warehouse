<?php

declare(strict_types=1);

namespace CW\Tests\Integration;

use CW\Admin\ConfigInvariants;
use CW\Db;
use CW\Schema\Grants;
use CW\Schema\SqlSplitter;
use CW\Settings;
use CW\Tests\Support\IntegrationTestCase;
use CW\Tests\Support\MigrationFixture;

/**
 * 0087 (CW-1197, the delivery estimate; docs/decisions.md DE1-DE12), applied to a scratch schema at 0086: ONE new empty table (the nightly note,
 * append only), ten settings with their baselines (the mode seeded OFF), NO ALTER of any table, no profit_day column; every statement again
 * changes nothing.
 */
final class Migration0087Test extends IntegrationTestCase
{
    private const FILE = '0087_delivery_estimates.sql';
    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            MigrationFixture::drop('m87', $this->dir);
        }
    }

    public function testItAddsTheNoteTheCacheAndTheSettingsOffAndRunsAgainCleanly(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . self::FILE);
        self::assertDoesNotMatchRegularExpression('/\bDELETE\s+FROM\b|\bUPDATE\s+\w+\s+SET\b|\bDROP\s+(TABLE|COLUMN|INDEX)\b|\bALTER\s+TABLE\b/i', $sql,
            'nothing is deleted, changed, dropped or altered');
        $files = array_map('basename', glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: []);
        sort($files, SORT_STRING);
        $at = array_search(self::FILE, $files, true);
        self::assertIsInt($at);
        self::assertSame('0088_owner_view.sql', $files[$at + 1] ?? null, 'followed by CW-1198\'s 0088 only');
        /** @var Db $db */
        [$db, $this->dir] = MigrationFixture::upTo('m87', $files[$at - 1]);
        $tables = $db->column("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY 1");
        $cols = $db->column("SELECT CONCAT(table_name, '.', column_name, ':', column_type) FROM information_schema.columns WHERE table_schema = DATABASE() ORDER BY 1");
        self::assertSame([self::FILE], MigrationFixture::migrateRest($db, $this->dir, self::FILE));
        self::assertSame(['delivery_est_cache', 'delivery_est_revision', 'delivery_est_snapshot'], array_values(array_diff($db->column("SELECT TABLE_NAME FROM information_schema.TABLES "
            . 'WHERE TABLE_SCHEMA = DATABASE() ORDER BY 1'), $tables)), 'three new tables: the nightly note, the cache (DE16) and the must-match revision (DE18)');
        $after = $db->column("SELECT CONCAT(table_name, '.', column_name, ':', column_type) FROM information_schema.columns WHERE table_schema = DATABASE() ORDER BY 1");
        self::assertSame([], array_values(array_filter(array_diff($after, $cols), static fn (string $c): bool => !str_starts_with($c, 'delivery_est_snapshot.')
            && !str_starts_with($c, 'delivery_est_cache.') && !str_starts_with($c, 'delivery_est_revision.'))),
            'no column added to any other table (no profit_day column)');
        self::assertSame(0, (int) $db->value('SELECT COUNT(*) FROM delivery_est_snapshot'));
        self::assertSame(['Select', 'Insert'], Grants::desired('delivery_est_snapshot'), 'the note is written once a night, never changed or deleted');
        self::assertSame(0, (int) $db->value('SELECT COUNT(*) FROM delivery_est_cache'));
        self::assertSame(['Select', 'Insert', 'Update'], Grants::desired('delivery_est_cache'), 'the cache is overwritten, never deleted');
        // DE18: the must-match revision, its one row seeded; only its counter, time and writer change (no INSERT, no DELETE)
        self::assertSame([['id' => 1, 'rev' => 0, 'why' => 'seeded']], array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'rev' => (int) $r['rev'],
            'why' => (string) $r['why']], $db->all('SELECT id, rev, why FROM delivery_est_revision')));
        self::assertSame(['Select'], Grants::desired('delivery_est_revision'));
        self::assertSame(['rev' => ['Update'], 'bumped_at' => ['Update'], 'why' => ['Update']], Grants::desiredColumns('delivery_est_revision'));
        $db->exec("UPDATE delivery_est_revision SET rev = rev + 1, why = 'test' WHERE id = 1");
        $s = new Settings($db);
        self::assertSame(['off', 7, 14, 45, 10, 10, 35, '', 120, 25], array_map(static fn (string $k): mixed => $s->get($k), ['delivery.est_mode', 'delivery.est_close_days_dpd',
            'delivery.est_close_days_royal_mail', 'delivery.est_max_days', 'delivery.est_bill_gap_days', 'delivery.est_rate_min_parcels', 'delivery.est_rate_lookback_days',
            'delivery.est_unread', 'delivery.est_unread_max_days', 'delivery.est_alert_listed']), 'seeded: off');
        self::assertSame([], ConfigInvariants::check($db), 'the new settings have their history');
        $rows = $db->all("SELECT * FROM app_setting WHERE setting_key LIKE 'delivery.est\\_%' ORDER BY setting_key");
        foreach (SqlSplitter::split($sql) as $st) {
            $db->pdo()->exec($st);
        }
        self::assertSame($after, $db->column("SELECT CONCAT(table_name, '.', column_name, ':', column_type) FROM information_schema.columns WHERE table_schema = DATABASE() ORDER BY 1"));
        self::assertSame($rows, $db->all("SELECT * FROM app_setting WHERE setting_key LIKE 'delivery.est\\_%' ORDER BY setting_key"), 'every statement again changes nothing');
        self::assertSame([1, 'test'], [(int) $db->value('SELECT rev FROM delivery_est_revision WHERE id = 1'), (string) $db->value('SELECT why FROM delivery_est_revision WHERE id = 1')],
            'run again, the revision is never set back');
        self::assertSame(10, (int) $db->value("SELECT COUNT(*) FROM config_change WHERE subject_type = 'setting' AND subject_key LIKE 'delivery.est\\_%'"));
    }
}
