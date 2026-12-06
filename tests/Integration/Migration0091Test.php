<?php

declare(strict_types=1);

namespace CW\Tests\Integration;

use CW\Db;
use CW\Schema\SqlSplitter;
use CW\Tests\Support\IntegrationTestCase;
use CW\Tests\Support\MigrationFixture;

/**
 * 0091 (CW-1193, the conditional release; docs/decisions.md RV1-RV6), applied to a scratch schema at 0090 (combined-0421: after CW-1204's 0090,
 * as production applies them) that holds a channel and two
 * reservations: reservation.revision is added, every existing reservation reads 1 (its default), nothing else changes (no row written or
 * changed, no other column, table or key); run twice = once; stopped after its statements in turn then run again, the same end state.
 */
final class Migration0091Test extends IntegrationTestCase
{
    private const FILE = '0091_reservation_revision.sql';
    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            MigrationFixture::drop('m91', $this->dir);
        }
    }

    /** @return array{cols: list<string>, tables: list<string>, keys: list<string>, reservations: list<array<string, mixed>>} */
    private static function state(Db $db): array
    {
        return [
            'cols' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', column_name, ':', column_type, ':', is_nullable, ':', COALESCE(column_default, 'NULL')) "
                . 'FROM information_schema.columns WHERE table_schema = DATABASE() ORDER BY 1')),
            'tables' => array_map('strval', $db->column('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY 1')),
            'keys' => array_map('strval', $db->column("SELECT CONCAT(table_name, '.', constraint_name, ':', constraint_type) FROM information_schema.table_constraints "
                . 'WHERE constraint_schema = DATABASE() ORDER BY 1')),
            'reservations' => $db->all('SELECT * FROM reservation ORDER BY id'),
        ];
    }

    public function testTheRevisionColumnAndItRunsAgainCleanlyFromAnyStop(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/migrations/' . self::FILE);
        self::assertDoesNotMatchRegularExpression('/\bDELETE\s+FROM\b|\bUPDATE\s+\w+\s+SET\b|\bINSERT\s+INTO\b|\bDROP\s+(TABLE|COLUMN|INDEX)\b/i', $sql,
            'nothing is written, changed or dropped: structure only');
        $files = array_map('basename', glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: []);
        sort($files, SORT_STRING);
        $at = array_search(self::FILE, $files, true);
        self::assertIsInt($at);
        // (CW-1230's 0094 and 0095 come after the swap release's: the next release, docs/decisions.md MC19)
        self::assertSame(['0092_swap_links.sql', '0093_cancel_reason.sql'], array_slice($files, $at + 1, 2), 'the newest of combined-0421: the swap release\'s files follow it');
        self::assertSame('0090_discount_split.sql', $files[$at - 1], 'on top of CW-1204\'s 0090 (one release, combined-0421: 0089, then 0090, then 0091)');
        /** @var Db $db */
        [$db, $this->dir] = MigrationFixture::upTo('m91', $files[$at - 1]);
        $db->exec("INSERT INTO channel (code, name, mode) VALUES ('vapeandgo', 'Vape and Go', 'live')");
        $ch = (int) $db->value('SELECT id FROM channel');
        $db->exec("INSERT INTO reservation (channel_id, order_ref, status, attempt, expires_at) VALUES ({$ch}, 'A1', 'held', 1, NOW(6)), ({$ch}, 'A2', 'released', 3, NULL)");
        $before = self::state($db);

        self::assertSame([self::FILE], MigrationFixture::migrateRest($db, $this->dir, self::FILE));
        $after = self::state($db);
        self::assertSame(['reservation.revision:bigint unsigned:NO:1'], array_values(array_diff($after['cols'], $before['cols'])));
        self::assertSame($before['tables'], $after['tables']);
        self::assertSame($before['keys'], $after['keys']);
        self::assertSame([1, 1], array_map('intval', array_column($after['reservations'], 'revision')), 'every existing reservation reads 1');
        self::assertSame(array_map(static fn (array $r): array => array_diff_key($r, ['revision' => 0]), $after['reservations']), $before['reservations'],
            'nothing else of a reservation changed');

        // Run twice = once.
        $statements = SqlSplitter::split($sql);
        foreach ($statements as $st) {
            $db->pdo()->exec($st);
        }
        self::assertSame($after, self::state($db), 'every statement again changes nothing');

        // Stopped after each statement in turn, then run again from the start: the same end state.
        for ($stop = 0; $stop < count($statements); $stop++) {
            // COPY: dropping and adding INSTANT columns again and again would reach InnoDB's row-version limit on the scratch table
            $db->pdo()->exec('ALTER TABLE reservation DROP COLUMN revision, ALGORITHM = COPY');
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
