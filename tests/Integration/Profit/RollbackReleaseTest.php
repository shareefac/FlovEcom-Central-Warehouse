<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Schema\Migrator;
use CW\Tests\Support\IntegrationTestCase;
use CW\Tests\Support\MigrationFixture;

/**
 * The undo of profit step 1 (the final review of 6d59eda, a-HIGH1 / b-HIGH1; docs/decisions.md PR94). Once 0074 and 0075 are recorded in
 * schema_migrations, the code of the release before (c40c050) refuses the schema: its CLI guard (Cli::requireCurrentSchema, every cron job,
 * the reservation expiry too) and its installer (bin/migrate.php --status) stop at "migrations this code does not have", so an undo to it as
 * it is would stop the expiry of unpaid holds. The undo is the ROLLBACK RELEASE: c40c050's code with exactly these migration files of this
 * release added (no code). This test holds the recipe to the branch: every migration this branch adds after c40c050's last (0073) is in
 * ROLLBACK_FILES, and with them a schema migrated by this release passes the guard of a release that has no code of its own for them, while
 * without them it is refused as above.
 */
final class RollbackReleaseTest extends IntegrationTestCase
{
    /**
     * The last migration of the release before. CW-1155 (docs/decisions.md RR20): the release before was b35949d (profit step 1, live), whose
     * last is 0075; the rollback release of CW-1155 was b35949d's code with 0076 added, byte for byte (profit step 1's was c40c050 with 0074 and
     * 0075, the same recipe). The delivery bills (docs/decisions.md DL22): the release before is b54163a (CW-1155, live), whose last is 0076;
     * the rollback release is b54163a's code with 0077 added, byte for byte. Royal Mail's bills (docs/decisions.md DL69): the release before is
     * 14c6e31 (DPD bills live), whose last is 0077; the rollback release is 14c6e31's code with 0078 added, byte for byte. The expenses (CW-1150,
     * docs/decisions.md EX) go live on top of Royal Mail's bills: the release before is ae5f36e (Royal Mail's bills), whose last is 0078; the
     * plain rollback source is ae5f36e's code with 0079 added, byte for byte. CW-1180 went live on 04dbab6 (last 0079); Claude reads the upload
     * (CW-1182, docs/decisions.md AI14) went live on top of 86c21af (CW-1180), whose last is 0081. PayPal's fees (CW-1172) go live on top of
     * 19980e0 (CW-1182, live 25 Nov 22:13), whose migrations stop at 0079 and add 0081 and 0082 (BEFORE_ALSO): its own 0080 sorts before them.
     */
    // CW-1230 (docs/decisions.md MC19): the release before was the swap release, live as 059e5310, its files up to 0093
    // the PayPal choice (CW-1177, docs/decisions.md PPF82): the release before was dce2530e (CW-1230, live 6 Dec 2026), its files up to 0095
    // "Sent in part" in two columns (docs/decisions.md OV18): the release before was 38a1bdc0 (the PayPal choice + DL92, live), its files up to 0096
    // the Goods in price check (CW-1237, docs/decisions.md GIP1-GIP5): the release before was 8327fd3d (the receipt cost fix, RCF, live 8 Dec 2026
    // with 0098 on "Sent in part"'s 0097), its files up to 0098
    // the labels placed by hand (CW-1247, docs/decisions.md MC39): the release before was e0dbffe8 (CW-1246, live), its files up to 0099
    // take stock back from a shop (CW-1259, docs/decisions.md PH22-PH30): the release before was cd6429b4 (CW-1247, live 11 Dec 2026), its files up to 0100
    // Reorder from CW's own sales of all five stores (CW-1211, docs/decisions.md PG29, PG37): the release before was 0104a5a3 (CW-1259, live 14 Dec
    // 2026), its files up to 0101
    // a Goods In price correction over its invoice's (CW-1267, docs/decisions.md RCF8): the release before was 84f2dc2d (CW-1211, live 14 Dec 2026),
    // its files up to 0102
    // Profit > Replacements (CW-1147 part 1, docs/decisions.md RPL9): the release before is main 9390c583 (CW-1267 and CW-1269), its files up to 0103
    // the staff chat (CW-1271, docs/decisions.md CH36): the release before was main c3976e2e, its files up to 0104
    // the reason 'returned_undelivered' (CW-1278, docs/decisions.md RPL16): the release before is main 5031924e (CW-1277, live 17 Dec 2026), its files up to 0105
    // the bonded warehouse (CW-1279, docs/decisions.md BW1): the release before was main 2bce97d2 (CW-1278, live 18 Dec 2026), its files up to 0106
    // the bond's place names A1 / A1-1 (CW-1283, docs/decisions.md BW68): the release before is main 5d78d9d2 (CW-1282, live 20 Dec 2026), its files up to 0107
    // the item page's shops by number (CW-1313, docs/decisions.md OI6): the release before is main 52b3c625 (CW-1312, live 24 Dec 2026), its files up to 0110
    public const BEFORE_LAST = '0110_reorder_five.sql';
    /**
     * The migration files the rollback release takes from this release (README of build/A, "Undo"; CW-1155: RR20; the delivery bills: DL22).
     * CW-1180 (don't restock = written off at once, docs/decisions.md NR1-NR9): the release before was 04dbab6 (CW-1176), whose last is 0079;
     * its plain rollback (kit norestock_cw1180, branch nrkit-rollback) was 04dbab6's code with 0081 added, byte for byte. CW-1182 (Claude reads
     * the upload, AI14) was built ON the live 86c21af (CW-1180, live 25 Nov 20:34), whose last is 0081; its plain rollback (the kit's
     * aikit-rollback) was 86c21af's code with 0082 added, byte for byte. PayPal's fees (CW-1172, docs/decisions.md PPF20): the release before is
     * 19980e0 (CW-1182, live 25 Nov 22:13 with 0082; 86c21af, 04dbab6, 27dea71, f044e2f and 0e3db2a before it), whose migrations stop at 0079
     * and add 0081 and 0082 (BEFORE_ALSO); the plain rollback source is 19980e0's code with 0080 added, byte for byte (no undo release is built:
     * CW is fixed forward). 0080 sorts before 0081 and 0082: the migrator applies what is pending whatever its order (Migrator::pending).
     */
    /** CW-1153 (a shop's own items, docs/decisions.md VB): the release before was 40648f7 (0080, 0081 and 0082 all live); its plain rollback source
     * (kit vbmark_cw1153, branch vbkit-rollback) was 40648f7's code with 0083 added, byte for byte. CW-1174 (Global Payments' card fees,
     * docs/decisions.md GPF13): the release before is CW-1153's (0083 live); the plain rollback source is its code with 0084 added, byte for byte.
     * CW-1152 (goods in without the supplier invoice, per supplier, docs/decisions.md NI): the release before was 15e32fa (CW-1174, 0084 live);
     * its plain rollback source (kit noinv_cw1152) was 15e32fa's code with 0086 added, byte for byte. CW-1160 (Parcel2Go, docs/decisions.md
     * PGL12) goes live on top of 43b0183 (CW-1152, live 26 Nov 22:53), whose migrations stop at 0084 and add 0086 (BEFORE_ALSO); its plain
     * rollback source (kit p2g_cw1160, branch p2gkit-rollback) is 43b0183's code with 0085 added, byte for byte. 0085 sorts before 0086: the
     * migrator applies what is pending whatever its order (Migrator::pending). CW-1197 (the delivery estimate, docs/decisions.md DE1-) goes live on top
     * of 9af3cb3 (CW-1160, live), whose migrations stop at 0086; its plain rollback source is 9af3cb3's code with 0087 added, byte for byte.
     * CW-1198 (the business owner's view-only job, docs/decisions.md OV1-; PLAN 7.4) goes live on top of CW-1197's live commit, whose migrations
     * stop at 0087; its rollback source is that commit's code with 0088 added, byte for byte. CW-1145 (Hayati Vapes' orders hold and take stock,
     * docs/decisions.md HY22) goes live on top of CW-1198's live commit (GitHub main 04953cc7: CW-1198 and its Dashboard look fix), whose
     * migrations stop at 0088; its rollback source is that commit's code with 0089 added, byte for byte. CW-1204 (points and coupon codes per
     * order, docs/decisions.md PC1-PC10) and CW-1193 (the conditional release, RV6) go live as ONE release (combined-0421, the owner 2 Dec 2026:
     * "One update") on top of CW-1145's live commit (GitHub main 85b90ab3), whose migrations stop at 0089; its rollback source is that commit's
     * code with 0090 and 0091 added, byte for byte. The swap release (CW-1215, docs/decisions.md SW25) goes live on top of combined-0421's live
     * commit 1ebf6492, whose migrations stop at 0091; its rollback source is that commit's code with 0092 and 0093 added, byte for byte. CW-1230
     * (the two WooCommerce shops' money, docs/decisions.md MC19) goes live on top of the swap release's live commit 059e5310, whose migrations stop
     * at 0093; its rollback source was that commit's code with 0094 and 0095 added, byte for byte. The PayPal choice (CW-1177, docs/decisions.md
     * PPF82; the final review's row 4 for the kit) goes live on top of CW-1230's live commit dce2530e, whose migrations stop at 0095; its rollback
     * source is that commit's code with 0096 added, byte for byte (and 0096's grants class: the kit's rollback build). "Sent in part" in two
     * columns (docs/decisions.md OV18) goes live on top of the PayPal choice's live commit 38a1bdc0, whose migrations stop at 0096; its rollback
     * source (branch cw-partial-split-rollback) is that commit's code with 0097 added, byte for byte (one column: no grant changes). The Goods in
     * price check (CW-1237, docs/decisions.md GIP3) goes live on top of the receipt cost fix's live commit 8327fd3d, whose migrations stop at 0098;
     * its way back (branch cw-grn-pack-price-rollback-8dec) is that commit's code with 0099 added, byte for byte (a setting row: no grant changes).
     * The labels placed by hand (CW-1247, docs/decisions.md MC39) went live on top of e0dbffe8 (CW-1246, live), whose migrations stop at 0099; its
     * rollback source (branch cw1247-hand-labels-rollback, the lead's R6) was that commit's code with 0100 added, byte for byte, AND the one Grants
     * entry of the new table (ROLLBACK_GRANTS): the release before's Grants class would give the app login full rights on it (DELETE, UPDATE of
     * every column) at the rollback's --migrate. Take-backs (CW-1259, docs/decisions.md PH22) go live on top of cd6429b4 (CW-1247, live), whose
     * migrations stop at 0100; its rollback source is that commit's code with 0101 added, byte for byte (a kind of record, two entry kinds, a
     * permission row: no table, no grant changes). Reorder from CW's own sales (CW-1211, docs/decisions.md PG29, PG37) goes live on top of
     * 0104a5a3 (CW-1259, live 14 Dec 2026), whose migrations stop at 0101; its rollback source (branch cw1211-rollback) is that commit's code with
     * 0102 added, byte for byte, AND the Grants entries of 0102's two new tables (ROLLBACK_NO_DELETE: the release before's Grants class would give
     * the app login DELETE on them at the rollback's --migrate), AND the read-only fold change of PG36 (G9). A Goods In price correction over its
     * invoice's (CW-1267, docs/decisions.md RCF8) goes live on top of 84f2dc2d (CW-1211, live 14 Dec 2026), whose migrations stop at 0102; its
     * rollback source (branch cw1267-rollback) is that commit's code with 0103 added, byte for byte (a kind, two columns and a CHECK of an
     * append-only table: no table, no grant change; the release before ignores a fix_invoice row). Profit > Replacements (CW-1147 part 1,
     * docs/decisions.md RPL9) goes live on top of main 9390c583 (CW-1267 and CW-1269), whose migrations stop at 0103; its rollback source (branch
     * cw1147-rollback) is that commit's code with 0104 added, byte for byte (three nullable columns and an index of sale_order: no table, no grant
     * change; the release before never reads them). The staff chat (CW-1271, docs/decisions.md CH36) goes live on top of main c3976e2e (CW-1272,
     * live 16 Dec 2026, no migration of its own, on CW-1147 part 1's 0c3b36dd), whose migrations stop at 0104; its rollback source (branch staff-chat-rollback) is that commit's code with 0105
     * added, byte for byte (seven new tables the release before never reads, the team row, six settings: their grants are the default full rights,
     * which the release before's Grants class gives them too; no entry to carry). The reason 'returned_undelivered' (CW-1278, docs/decisions.md
     * RPL16) goes live on top of main 5031924e (CW-1277, live 17 Dec 2026, no migration of its own), whose migrations stop at 0105; its rollback
     * source (branch cw1278-rollback) is that commit's code with 0106 added, byte for byte (one word added at the end of sale_order.repl_reason's
     * list: no table, no grant change), AND this release's SnapshotBody::REPLACEMENT_REASONS line and its Words label (RPL16: a shop's resend
     * keeps the word, never turns it into `other`). The bond's place names (CW-1283, docs/decisions.md BW68) go live on top of main 5d78d9d2
     * (CW-1282, live 20 Dec 2026), whose migrations stop at 0107; its rollback source is that commit's code with 0108 added, byte for byte (two
     * rules and a generated column of bond_place, one setting for another: no table, no grant change; the release before reads bond.rows_max with
     * its default when the row is gone, and its place set-up is refused by 0108's rule, so a rollback is only while the bond has no place). The supplier's
     * price in force (CW-1301, docs/decisions.md SP6) goes live on top of main 9cbce16a (CW-1288, live 22 Dec 2026), whose migrations stop at 0108; its
     * rollback source is that commit's code with 0109 added, byte for byte (one setting switched: no table, no grant change), and the undo sets
     * reorder.draft_skip_no_price back to true through the settings code: the release before reads it too. The five Reorder changes (CW-1303,
     * docs/decisions.md RF9) are built on CW-1301's 76e17ecf, not live yet when this was written: until it is, the release before is 9cbce16a and its rollback
     * source takes 0109 and 0110; once CW-1301 is live, BEFORE_LAST becomes 0109 and 0110 alone is taken. 0110: two columns the release before never
     * names, one table (its NO_DELETE entry goes along), one setting it never reads. What a shop's own link asks for (CW-1313, docs/decisions.md OI6) goes
     * live on top of main 52b3c625 (CW-1312, live 24 Dec 2026), whose migrations stop at 0110; its rollback source is that commit's code with 0111 added,
     * byte for byte: one table the release before never names, its NO_DELETE entry goes along. */
    public const ROLLBACK_FILES = ['0111_orders_only_items.sql'];
    /** CW-1247 (R6): the grant entries the rollback source carries with its migration files (Grants::UPDATE_COLUMNS), table => columns. CW-1259,
     * CW-1211: none (the rollback source, 0104a5a3, already holds CW-1247's carrier_label_placed entry, which testTheRollbackReleaseKeepsThePlacementsGrants
     * still checks). */
    public const ROLLBACK_GRANTS = [];
    /** CW-1211 (PG29): the tables of this release's migration files that the rollback source names in Grants::NO_DELETE (select, insert, update).
     * CW-1267: none (0103 makes no table; the rollback source, 84f2dc2d, already holds CW-1211's two). CW-1147: none (0104 makes no table). CW-1271: none
     * (0105's seven tables keep full rights). CW-1278: none (0106 makes no table). CW-1303: reorder_later (0110). CW-1313: orders_only_item (0111). */
    public const ROLLBACK_NO_DELETE = ['orders_only_item'];
    /** The release before's migrations after BEFORE_LAST (live releases that went first with later numbers): none for OV18, CW-1237, CW-1247, CW-1259,
     * CW-1211, CW-1267, CW-1147, CW-1271, CW-1278, CW-1283, CW-1301. */
    public const BEFORE_ALSO = [];

    private ?string $dir = null;
    private ?string $rollback = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            MigrationFixture::drop('rb', $this->dir);
        }
        if ($this->rollback !== null) {
            exec('rm -rf ' . escapeshellarg($this->rollback));
        }
    }

    /**
     * CW-1247 (R6): the rollback source's grant entry is this release's (the same line in Grants::UPDATE_COLUMNS), and with it a schema migrated by
     * this release gives the app login only SELECT and INSERT on the placements and UPDATE of their two end columns: no DELETE, no other column.
     */
    public function testTheRollbackReleaseKeepsThePlacementsGrants(): void
    {
        foreach (self::ROLLBACK_GRANTS as $table => $columns) {
            self::assertSame($columns, \CW\Schema\Grants::UPDATE_COLUMNS[$table] ?? null, "{$table}: the entry the rollback source carries");
        }
        foreach (self::ROLLBACK_NO_DELETE as $table) {
            self::assertContains($table, \CW\Schema\Grants::NO_DELETE, "{$table}: the entry the rollback source carries (CW-1211)");
        }
        $files = array_map('basename', glob(dirname(__DIR__, 3) . '/migrations/*.sql') ?: []);
        sort($files, SORT_STRING);
        [$db, $this->dir] = MigrationFixture::upTo('rb', (string) end($files));
        $schema = MigrationFixture::schema('rb');
        $user = substr('cw_rb_' . preg_replace('/[^a-z0-9_]/', '', substr(\CW\Tests\Support\TestDb::name(), strlen('cw_test_'))), 0, 32);
        $password = bin2hex(random_bytes(16)) . 'Aa1-';
        $server = \CW\Tests\Support\TestDb::server();
        $account = \CW\Schema\Grants::account($user);
        $server->pdo()->exec("DROP USER IF EXISTS {$account}");
        $server->pdo()->exec("CREATE USER {$account} IDENTIFIED BY " . $server->pdo()->quote($password) . ' REQUIRE SSL');
        try {
            \CW\Schema\Grants::apply($db, $schema, $user);
            self::assertSame('Select,Insert', (string) $server->value("SELECT Table_priv FROM mysql.tables_priv WHERE User = ? AND Db = ? AND Table_name = 'carrier_label_placed'",
                [$user, $schema]));
            self::assertSame(['ended_actor:Update', 'ended_at:Update'], array_map('strval', $server->column("SELECT CONCAT(Column_name, ':', Column_priv) FROM mysql.columns_priv "
                . "WHERE User = ? AND Db = ? AND Table_name = 'carrier_label_placed' ORDER BY Column_name", [$user, $schema])));
            $app = \CW\Db::connect(\CW\Tests\Support\TestDb::config()->dbAdmin()->withCredentials($user, $password)->withDatabase($schema));
            $code = static function (callable $fn): ?int {
                try {
                    $fn();
                } catch (\PDOException $e) {
                    return \CW\Db::driverCode($e);
                }
                return null;
            };
            self::assertSame(1142, $code(static fn () => $app->exec('DELETE FROM carrier_label_placed WHERE id = 0')), 'never removed');
            self::assertSame(1143, $code(static fn () => $app->exec("UPDATE carrier_label_placed SET order_ref = 'x' WHERE id = 0")), 'its order is frozen');
            self::assertNull($code(static fn () => $app->exec("UPDATE carrier_label_placed SET ended_at = NOW(6), ended_actor = 'x' WHERE id = 0")), 'only its end');
            foreach (self::ROLLBACK_NO_DELETE as $table) {
                self::assertSame('Select,Insert,Update', (string) $server->value('SELECT Table_priv FROM mysql.tables_priv WHERE User = ? AND Db = ? AND Table_name = ?',
                    [$user, $schema, $table]), "{$table}: never deleted (CW-1211)");
                self::assertSame(1142, $code(static fn () => $app->exec("DELETE FROM {$table} WHERE 1 = 0")), "{$table}: never deleted (CW-1211)");
            }
        } finally {
            $server->pdo()->exec("DROP USER IF EXISTS {$account}");
        }
    }

    public function testTheRollbackReleaseNamesEveryMigrationOfThisRelease(): void
    {
        $files = array_map('basename', glob(dirname(__DIR__, 3) . '/migrations/*.sql') ?: []);
        sort($files, SORT_STRING);
        $after = array_values(array_filter($files, static fn (string $f): bool => strcmp($f, self::BEFORE_LAST) > 0 && !in_array($f, self::BEFORE_ALSO, true)));
        self::assertSame(self::ROLLBACK_FILES, $after, 'a migration added to this release is added to the rollback release (README "Undo") too');
    }

    public function testTheReleaseBeforeRunsOnTheSchemaOnlyWithTheseFiles(): void
    {
        $files = array_map('basename', glob(dirname(__DIR__, 3) . '/migrations/*.sql') ?: []);
        sort($files, SORT_STRING);
        [$db, $this->dir] = MigrationFixture::upTo('rb', (string) end($files));
        self::assertSame([], (new Migrator($db, $this->dir))->pending(), 'migrated by this release');
        $applied = array_map('strval', $db->column('SELECT version FROM schema_migrations'));

        // The release before as it is: its migrations stop at BEFORE_LAST.
        $this->rollback = sys_get_temp_dir() . '/cw_rollback_' . bin2hex(random_bytes(4));
        mkdir($this->rollback, 0700);
        foreach ($files as $f) {
            if (strcmp($f, self::BEFORE_LAST) <= 0 || in_array($f, self::BEFORE_ALSO, true)) {
                copy("{$this->dir}/{$f}", "{$this->rollback}/{$f}");
            }
        }
        $before = new Migrator($db, $this->rollback);
        self::assertSame(self::ROLLBACK_FILES, array_values(array_diff($applied, array_keys($before->files()))),
            'the CLI guard of the release before (Cli::requireCurrentSchema) finds these unknown and refuses every job, the expiry too');
        try {
            $before->pending();
            self::fail('the installer\'s status of the release before refuses the schema');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString(self::ROLLBACK_FILES[0], $e->getMessage());
        }

        // The rollback release: the same code with these files (byte for byte) added.
        foreach (self::ROLLBACK_FILES as $f) {
            copy(dirname(__DIR__, 3) . "/migrations/{$f}", "{$this->rollback}/{$f}");
        }
        $rollback = new Migrator($db, $this->rollback);
        self::assertSame([], $rollback->pending(), 'nothing pending, every checksum the one recorded: the installer switches without --migrate');
        self::assertSame([], array_values(array_diff($applied, array_keys($rollback->files()))), 'no migration unknown: every job runs');
        self::assertSame([], array_values(array_diff(array_keys($rollback->files()), $applied)), 'none pending: every job runs');
    }
}
