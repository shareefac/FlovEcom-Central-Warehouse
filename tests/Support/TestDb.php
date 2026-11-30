<?php

declare(strict_types=1);

namespace CW\Tests\Support;

use CW\Config;
use CW\Db;
use CW\Schema\Migrator;

/**
 * The per-slot test schema (cw_test_<slot>): dropped, re-created and migrated once per
 * PHPUnit run by tests/bootstrap.php. Tests connect with the admin login from db.env.
 * Only schemas named cw_test_* are ever dropped.
 */
final class TestDb
{
    public const NAME_PATTERN = '/^cw_test_[a-z0-9_]{1,40}$/';
    /** Rows that 0001_core.sql seeds; clean() keeps them. */
    public const SEED_WAREHOUSES = ['MAIN', 'VERIFY', 'UNSTAMPED'];
    /**
     * Reference lists the migrations seed (0008: reason codes, document types; 0009: settings, VAT codes; 0034: who holds each
     * permission): clean() keeps
     * them, so a test that changes one (a review rule, a limit, a setting) restores it itself.
     */
    public const SEED_TABLES = ['reason_code', 'document_type', 'app_setting', 'vat_code', 'role_permission',
        // 0078: the carriers, their bill products and weight bands (reference lists: carrier_invoice links to carrier).
        'carrier', 'carrier_product', 'carrier_band',
        // 0079: the expense types (seeded by the migration).
        'expense_type',
        // 0087 (CW-1197, DE18): the delivery estimate's must-match revision, one row the migration seeds; its counter only ever moves on
        'delivery_est_revision'];

    private static ?Db $db = null;

    public static function name(): string
    {
        $name = getenv('CW_DB_NAME');
        if (!is_string($name) || $name === '') {
            $slot = getenv('CW_SLOT');
            if (!is_string($slot) || $slot === '') {
                throw new \RuntimeException('set CW_SLOT (test schema cw_test_<slot>) or CW_DB_NAME=cw_test_...');
            }
            $name = 'cw_test_' . strtolower($slot);
        }
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new \RuntimeException("refusing to use {$name} as a test schema: it must match cw_test_[a-z0-9_]+");
        }
        return $name;
    }

    public static function config(): Config
    {
        return Config::load();
    }

    /** Admin connection to the server with no default schema. */
    public static function server(): Db
    {
        return Db::connect(self::config()->dbAdmin()->withDatabase(null));
    }

    /** Drops, re-creates and migrates the test schema. */
    public static function reset(): void
    {
        $name = self::name();
        $server = self::server();
        $server->pdo()->exec('DROP DATABASE IF EXISTS ' . Db::ident($name));
        $server->pdo()->exec('CREATE DATABASE ' . Db::ident($name) . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci');
        self::$db = null;
        (new Migrator(self::db(), Migrator::defaultDir()))->migrate();
    }

    /** Shared admin connection to the test schema. */
    public static function db(): Db
    {
        return self::$db ??= self::connect();
    }

    /** A fresh, separate admin connection to the test schema (for concurrency tests). */
    public static function connect(): Db
    {
        return Db::connect(self::config()->dbAdmin()->withDatabase(self::name()));
    }

    /**
     * Empties every table except schema_migrations, the seeded warehouses and the seeded reference lists
     * (SEED_TABLES); the number series (one seeded row per prefix) are set back to 0 (pad 6) instead of deleted; config_change
     * keeps the versions the migrations wrote (0019's baselines and the reasons' version 2: the history of the seeded rows); api_credential
     * keeps its rows (0063: one per API), emptied.
     */
    public static function clean(Db $db): void
    {
        $tables = $db->column(
            "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'",
        );
        $db->pdo()->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($tables as $t) {
                $t = (string) $t;
                if ($t === 'reason_code') {
                    // A reason a test added (the screens add them since 0019) goes even when the test died before its own clean-up:
                    // the seeded ones are exactly those with a 0019 baseline.
                    $db->exec("DELETE FROM reason_code WHERE code NOT IN (SELECT subject_key FROM config_change WHERE subject_type = 'reason' "
                        . "AND action = 'baseline' AND actor = 'system:migrate')");
                    continue;
                }
                if ($t === 'expense_type') {
                    // 0079's start lists stay (a test that changes one puts it back); a type a test added goes.
                    $db->exec("DELETE FROM expense_type WHERE created_actor <> 'system:migrate'");
                    continue;
                }
                if ($t === 'expense_history') {
                    // The start lists' history of 0079 stays, as config_change keeps the migrations' versions.
                    $db->exec("DELETE FROM expense_history WHERE actor <> 'system:migrate'");
                    continue;
                }
                if ($t === 'schema_migrations' || in_array($t, self::SEED_TABLES, true)) {
                    continue;
                }
                if ($t === 'number_series') {
                    $db->exec('UPDATE number_series SET last_no = 0, pad = 6');
                    continue;
                }
                if ($t === 'api_credential') {
                    // 0063's rows (one per API, the app login never adds one) stay, emptied as the migration made them: a key a test saved
                    // goes with the test (docs/decisions.md AK3).
                    $db->exec("UPDATE api_credential SET url = NULL, key_enc = NULL, key_last4 = NULL, secret_enc = NULL, version = 0, updated_by = NULL, "
                        . "updated_actor = 'system:migrate', updated_at = created_at");
                    continue;
                }
                if ($t === 'warehouse') {
                    $in = implode(',', array_fill(0, count(self::SEED_WAREHOUSES), '?'));
                    $db->exec("DELETE FROM warehouse WHERE code NOT IN ({$in})", self::SEED_WAREHOUSES);
                    continue;
                }
                if ($t === 'config_change') {
                    // The versions the migrations wrote stay (0019's baselines of the seeded rows, and the versions a migration added
                    // when it changed a row: docs/dev.md rule 5); a test's changes go with the test (it puts the rows back itself, like
                    // every other change of a seed table).
                    $db->exec("DELETE FROM config_change WHERE actor <> 'system:migrate'");
                    continue;
                }
                $db->pdo()->exec('DELETE FROM ' . Db::ident($t));
            }
        } finally {
            $db->pdo()->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }
}
