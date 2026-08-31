<?php

declare(strict_types=1);

use Vpn\Cabinet\Tests\Framework\TestContext;
use Vpn\Cabinet\Tests\Framework\TestSuite;
use Vpn\Cabinet\Database\SchemaComparator;
use Vpn\Cabinet\Tests\Support\LegacyReleaseFixture;
use Vpn\Cabinet\Tests\Support\SchemaContract;
use Vpn\Cabinet\Tests\Support\SyntheticSchemaRows;
use Vpn\Cabinet\Tests\Support\TestDatabase;

return static function (TestSuite $suite): void {
    $canonicalContract = static function (): array {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA foreign_keys=ON');
        $pdo->exec((string) file_get_contents(BASE_PATH . '/database/schema.sqlite.sql'));
        return SchemaComparator::capture($pdo);
    };
    $rowCounts = static function (PDO $pdo): array {
        $counts = [];
        $tables = $pdo->query(
            "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', (string) $table) !== 1) {
                throw new RuntimeException('Unsafe SQLite test table name.');
            }
            $counts[(string) $table] = (int) $pdo->query('SELECT COUNT(*) FROM "' . $table . '"')->fetchColumn();
        }
        return $counts;
    };
    $assertReg02Contract = static function (TestContext $test, PDO $pdo, array $expected): void {
        $test->assertSame($expected, SchemaComparator::capture($pdo), 'REG-02 normalized fresh/upgrade schema drift');
        $test->assertSame([], $pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC), 'REG-02 foreign_key_check is not clean');
        $test->assertSame('1', (string) $pdo->query('PRAGMA foreign_keys')->fetchColumn(), 'REG-02 did not leave FK enforcement enabled');
        $test->assertSame(
            1,
            (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='index' AND name='idx_operational_heartbeats_updated'")->fetchColumn(),
            'REG-02 heartbeat index is missing',
        );
        $foreignKeys = [
            'device_upgrade_orders' => ['economic_action_id', 'economic_actions', 'action_id'],
            'traffic_addon_orders' => ['economic_action_id', 'economic_actions', 'action_id'],
            'subscription_renewal_orders' => ['economic_action_id', 'economic_actions', 'action_id'],
            'promo_redemptions' => ['economic_action_id', 'economic_actions', 'action_id'],
            'email_verification_codes' => ['user_id', 'users', 'id'],
            'tickets' => ['assignee_admin_id', 'admins', 'id'],
        ];
        foreach ($foreignKeys as $table => [$from, $target, $to]) {
            $matches = array_filter(
                $pdo->query('PRAGMA foreign_key_list("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC),
                static fn (array $foreignKey): bool =>
                    $foreignKey['from'] === $from && $foreignKey['table'] === $target && $foreignKey['to'] === $to,
            );
            $test->assertSame(1, count($matches), 'REG-02 FK is missing for ' . $table . '.' . $from);
        }
    };

    $suite->test('LEGACY-PROVENANCE-0.3.42 immutable fixtures match pinned release entry hashes', static function (TestContext $test): void {
        $verified = LegacyReleaseFixture::verifyFixtures();
        $test->assertSame(
            ['schema.sql', 'schema.sqlite.sql', 'seed.sql', 'seed.sqlite.sql'],
            array_keys($verified),
        );
        $sourceArchive = trim((string) getenv('TEST_LEGACY_RELEASE_ARCHIVE'));
        if ($sourceArchive !== '') {
            $test->assertSame($verified, LegacyReleaseFixture::verifyArchive($sourceArchive));
        }
    });

    $suite->test('REG-02-A fresh latest schema is canonical and repair is a row-preserving no-op', static function (TestContext $test) use ($canonicalContract, $rowCounts, $assertReg02Contract): void {
        $pdo = TestDatabase::sqlite($test);
        $before = $rowCounts($pdo);
        TestDatabase::applyMigrations($pdo, '0.3.61_schema_parity_repair.sql');
        $test->assertSame($before, $rowCounts($pdo), 'REG-02 fresh repair changed row counts');
        $assertReg02Contract($test, $pdo, $canonicalContract());
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
        $test->assertTrue(count($tables) >= 50, 'SQLite fresh schema is unexpectedly incomplete');
    });

    $suite->test('UPGRADE-REAL-0.3.42-SQLITE-DIRECT exact release schema repairs without SQLite schema lock', static function (TestContext $test) use ($canonicalContract, $rowCounts, $assertReg02Contract): void {
        $pdo = TestDatabase::sqliteFromSchema(
            $test,
            BASE_PATH . '/tests/Fixtures/releases/0.3.42/schema.sqlite.sql',
            BASE_PATH . '/tests/Fixtures/releases/0.3.42/seed.sqlite.sql',
        );
        TestDatabase::applyMigrations(
            $pdo,
            '0.3.43_rbac_deny_default.sql',
            '0.3.60_recurring_billing_pilot.sql',
        );
        $beforeDifferences = SchemaComparator::differences(SchemaComparator::capture($pdo), $canonicalContract());
        $test->assertTrue(count($beforeDifferences) >= 40, 'REG-02 fixture no longer reproduces the schema drift');
        $before = $rowCounts($pdo);
        TestDatabase::applyMigrations($pdo, '0.3.61_schema_parity_repair.sql');
        $test->assertSame($before, $rowCounts($pdo), 'REG-02 upgrade changed table row counts');
        $assertReg02Contract($test, $pdo, $canonicalContract());
    });

    $suite->test('REG-02-C complete migration chain is repeat-safe after repair', static function (TestContext $test) use ($canonicalContract, $rowCounts, $assertReg02Contract): void {
        $pdo = TestDatabase::sqliteFromSchema(
            $test,
            BASE_PATH . '/tests/Fixtures/releases/0.3.42/schema.sqlite.sql',
            BASE_PATH . '/tests/Fixtures/releases/0.3.42/seed.sqlite.sql',
        );
        TestDatabase::applyMigrations($pdo, '0.3.43_rbac_deny_default.sql');
        $afterFirst = $rowCounts($pdo);
        TestDatabase::applyMigrations($pdo, '0.3.43_rbac_deny_default.sql');
        $test->assertSame($afterFirst, $rowCounts($pdo), 'REG-02 repeated migrations changed row counts');
        $assertReg02Contract($test, $pdo, $canonicalContract());
    });

    $suite->test('REG-02 partial 0.3.43-0.3.48 state is forward-repairable and repeat-safe', static function (TestContext $test) use ($canonicalContract, $rowCounts, $assertReg02Contract): void {
        $pdo = TestDatabase::sqliteFromSchema(
            $test,
            BASE_PATH . '/tests/Fixtures/releases/0.3.42/schema.sqlite.sql',
            BASE_PATH . '/tests/Fixtures/releases/0.3.42/seed.sqlite.sql',
        );
        TestDatabase::applyMigrations(
            $pdo,
            '0.3.43_rbac_deny_default.sql',
            '0.3.48_economic_actions.sql',
        );
        $before = $rowCounts($pdo);
        TestDatabase::applyMigrations($pdo, '0.3.61_schema_parity_repair.sql');
        $afterFirst = $rowCounts($pdo);
        foreach ($before as $table => $count) {
            $test->assertSame($count, $afterFirst[$table] ?? null, 'REG-02 partial repair changed existing rows in ' . $table);
        }
        TestDatabase::applyMigrations($pdo, '0.3.61_schema_parity_repair.sql');
        $test->assertSame($afterFirst, $rowCounts($pdo), 'REG-02 repeated partial repair changed row counts');
        $assertReg02Contract($test, $pdo, $canonicalContract());
    });

    $suite->test('REG-02-D synthetic rows survive every canonical table rebuild and repaired FKs reject orphans', static function (TestContext $test) use ($canonicalContract, $rowCounts, $assertReg02Contract): void {
        $pdo = TestDatabase::sqliteFromSchema(
            $test,
            BASE_PATH . '/tests/Fixtures/releases/0.3.42/schema.sqlite.sql',
            BASE_PATH . '/tests/Fixtures/releases/0.3.42/seed.sqlite.sql',
        );
        TestDatabase::applyMigrations(
            $pdo,
            '0.3.43_rbac_deny_default.sql',
            '0.3.60_recurring_billing_pilot.sql',
        );
        $differentTables = array_keys(
            SchemaComparator::differences(SchemaComparator::capture($pdo), $canonicalContract())
        );
        $test->assertTrue(count($differentTables) >= 40, 'REG-02 synthetic scenario does not cover all drifted tables');
        SyntheticSchemaRows::seed($pdo, $differentTables);
        $before = $rowCounts($pdo);
        foreach ($differentTables as $table) {
            $test->assertTrue(($before[$table] ?? 0) > 0, 'REG-02 synthetic row is missing for rebuilt table ' . $table);
        }
        TestDatabase::applyMigrations($pdo, '0.3.61_schema_parity_repair.sql');
        $test->assertSame($before, $rowCounts($pdo), 'REG-02 synthetic upgrade lost or duplicated rows');
        $assertReg02Contract($test, $pdo, $canonicalContract());

        foreach (['device_upgrade_orders', 'traffic_addon_orders', 'subscription_renewal_orders', 'promo_redemptions'] as $table) {
            $test->expectException(
                PDOException::class,
                static fn () => $pdo->exec('UPDATE "' . $table . '" SET economic_action_id=\'reg02-missing-action\''),
            );
        }
        $test->expectException(PDOException::class, static fn () => $pdo->exec('UPDATE email_verification_codes SET user_id=-61002'));
        $test->expectException(PDOException::class, static fn () => $pdo->exec('UPDATE tickets SET assignee_admin_id=-61002'));
        $test->assertSame([], $pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC));
    });

    $suite->test('REG-02 incompatible legacy FK data aborts atomically without row loss', static function (TestContext $test) use ($rowCounts): void {
        $pdo = TestDatabase::sqliteFromSchema(
            $test,
            BASE_PATH . '/tests/Fixtures/releases/0.3.42/schema.sqlite.sql',
            BASE_PATH . '/tests/Fixtures/releases/0.3.42/seed.sqlite.sql',
        );
        TestDatabase::applyMigrations(
            $pdo,
            '0.3.43_rbac_deny_default.sql',
            '0.3.60_recurring_billing_pilot.sql',
        );
        SyntheticSchemaRows::seed($pdo, ['admins', 'device_upgrade_orders', 'economic_actions']);
        $pdo->exec("UPDATE device_upgrade_orders SET economic_action_id='reg02-orphan'");
        $before = $rowCounts($pdo);
        $test->expectException(
            RuntimeException::class,
            static fn () => TestDatabase::applyMigrations($pdo, '0.3.61_schema_parity_repair.sql'),
            'incompatible with canonical foreign keys',
        );
        $test->assertSame($before, $rowCounts($pdo), 'REG-02 failed repair changed row counts');
        $test->assertSame('reg02-orphan', (string) $pdo->query('SELECT economic_action_id FROM device_upgrade_orders LIMIT 1')->fetchColumn());
        $economicForeignKeys = array_filter(
            $pdo->query('PRAGMA foreign_key_list("device_upgrade_orders")')->fetchAll(PDO::FETCH_ASSOC),
            static fn (array $foreignKey): bool => $foreignKey['from'] === 'economic_action_id',
        );
        $test->assertSame([], array_values($economicForeignKeys), 'REG-02 failed repair was not rolled back atomically');
        $test->assertSame('1', (string) $pdo->query('PRAGMA foreign_keys')->fetchColumn(), 'REG-02 failed repair did not restore FK enforcement');
    });

    $suite->test('REG-02 rebuild restores non-canonical indexes and triggers without hiding canonical drift', static function (TestContext $test) use ($rowCounts): void {
        $pdo = TestDatabase::sqliteFromSchema($test, BASE_PATH . '/tests/Fixtures/releases/0.3.42/schema.sqlite.sql');
        TestDatabase::applyMigrations(
            $pdo,
            '0.3.43_rbac_deny_default.sql',
            '0.3.60_recurring_billing_pilot.sql',
        );
        $pdo->exec('CREATE INDEX reg02_custom_ticket_subject ON tickets(subject)');
        $pdo->exec('CREATE TRIGGER reg02_ticket_probe AFTER UPDATE OF subject ON tickets BEGIN SELECT 1; END');
        $before = $rowCounts($pdo);
        TestDatabase::applyMigrations($pdo, '0.3.61_schema_parity_repair.sql');
        $test->assertSame($before, $rowCounts($pdo), 'REG-02 custom-object repair changed row counts');
        foreach (['reg02_custom_ticket_subject' => 'index', 'reg02_ticket_probe' => 'trigger'] as $name => $type) {
            $statement = $pdo->prepare('SELECT COUNT(*) FROM sqlite_master WHERE type=? AND name=?');
            $statement->execute([$type, $name]);
            $test->assertSame(1, (int) $statement->fetchColumn(), 'REG-02 did not restore custom ' . $type);
        }
        $test->assertSame([], $pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC));
    });

    $suite->test('DB-SQLITE current migrations are repeat-safe through updater preparation', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        TestDatabase::applyCurrentMigrations($pdo);
        TestDatabase::applyCurrentMigrations($pdo);
        $test->assertSame([], $pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC), 'SQLite migrations broke foreign keys');
        $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='auth_rate_limits'")->fetchColumn());
        $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='operational_heartbeats'")->fetchColumn());
        $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='economic_actions'")->fetchColumn());
        $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='economic_action_outbox'")->fetchColumn());
        $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='webhook_rate_limits'")->fetchColumn());
        $columns = array_column($pdo->query('PRAGMA table_info(webhook_events)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach (['state', 'lease_token', 'lease_until', 'attempts', 'last_error', 'provider_state', 'provider_revision', 'provider_payload', 'received_at', 'finalized_at'] as $column) {
            $test->assertTrue(in_array($column, $columns, true), 'T09 webhook column missing: ' . $column);
        }
        $accessColumns = array_column($pdo->query('PRAGMA table_info(vpn_accesses)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach (['lease_token', 'lease_until', 'attempt', 'desired_version', 'applied_version', 'desired_state', 'reconciliation_state', 'desired_payload', 'desired_fingerprint', 'remote_idempotency_key', 'next_attempt_at'] as $column) {
            $test->assertTrue(in_array($column, $accessColumns, true), 'T10 vpn_access column missing: ' . $column);
        }
        $updateColumns = array_column($pdo->query('PRAGMA table_info(app_updates)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach (['release_key_id', 'payload_sha256', 'phase', 'recovery_state', 'recovery_artifact'] as $column) {
            $test->assertTrue(in_array($column, $updateColumns, true), 'T11 app_updates column missing: ' . $column);
        }
        $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='update_install_claims'")->fetchColumn());
        foreach (['telegram_inbox', 'telegram_callback_actions', 'telegram_rate_limits'] as $table) {
            $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name=" . $pdo->quote($table))->fetchColumn(), 'T12 table missing: ' . $table);
        }
        $inboxColumns = array_column($pdo->query('PRAGMA table_info(telegram_inbox)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach (['update_id', 'received_at', 'processing_state', 'attempts', 'lease_token', 'lease_until', 'action_key', 'quota_checked_at', 'last_error_code', 'processed_at'] as $column) {
            $test->assertTrue(in_array($column, $inboxColumns, true), 'T12 inbox column missing: ' . $column);
        }
        $legacyColumns = array_column($pdo->query('PRAGMA table_info(legacy_imports)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach (['import_mode', 'phase', 'checkpoint_json', 'parameters_json', 'lease_token', 'lease_until', 'attempts', 'started_at', 'updated_at', 'cleanup_status', 'cleanup_attempts', 'cleanup_error'] as $column) {
            $test->assertTrue(in_array($column, $legacyColumns, true), 'T13 legacy import column missing: ' . $column);
        }
        foreach (['news_media_quota_locks', 'news_media'] as $table) {
            $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name=" . $pdo->quote($table))->fetchColumn(), 'T13 table missing: ' . $table);
        }
        $backupColumns = array_column($pdo->query('PRAGMA table_info(backup_records)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach (['cleanup_attempts', 'cleanup_error'] as $column) {
            $test->assertTrue(in_array($column, $backupColumns, true), 'T13 backup cleanup column missing: ' . $column);
        }
        foreach (['support_rate_limits', 'ticket_notification_outbox'] as $table) {
            $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name=" . $pdo->quote($table))->fetchColumn(), 'T15 table missing: ' . $table);
        }
        $ticketColumns = array_column($pdo->query('PRAGMA table_info(tickets)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach (['assignee_admin_id', 'version', 'sla_due_at', 'first_response_at'] as $column) {
            $test->assertTrue(in_array($column, $ticketColumns, true), 'T15 ticket column missing: ' . $column);
        }
        foreach (['orders', 'device_upgrade_orders', 'traffic_addon_orders', 'subscription_renewal_orders', 'catalog_orders', 'jobs', 'webhook_events', 'economic_actions', 'economic_action_outbox', 'ticket_notification_outbox'] as $table) {
            $columns = array_column($pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_ASSOC), 'name');
            $test->assertTrue(in_array('correlation_id', $columns, true), 'T16 correlation column missing: ' . $table);
        }
        foreach (['product_events', 'activation_followups', 'activation_followup_suppressions'] as $table) {
            $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name=" . $pdo->quote($table))->fetchColumn(), 'T17 table missing: ' . $table);
        }
        foreach (['subscription_template_sets', 'subscription_template_versions', 'subscription_response_rules'] as $table) {
            $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name=" . $pdo->quote($table))->fetchColumn(), 'T18 table missing: ' . $table);
        }
        foreach (['admin_sessions', 'admin_mfa_methods', 'admin_recovery_codes', 'management_api_keys', 'management_api_idempotency', 'management_api_rate_limits'] as $table) {
            $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name=" . $pdo->quote($table))->fetchColumn(), 'T19 table missing: ' . $table);
        }
        $auditColumns = array_column($pdo->query('PRAGMA table_info(audit_log)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach (['result', 'correlation_id'] as $column) {
            $test->assertTrue(in_array($column, $auditColumns, true), 'T19 audit column missing: ' . $column);
        }
        foreach (['recurring_mandates', 'subscription_renewal_policies', 'renewal_attempts', 'renewal_notification_outbox', 'recurring_financial_events'] as $table) {
            $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name=" . $pdo->quote($table))->fetchColumn(), 'T20 table missing: ' . $table);
        }
        $attemptColumns = array_column($pdo->query('PRAGMA table_info(renewal_attempts)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach (['renewal_cycle_key', 'provider_payment_id', 'state', 'attempt_number', 'idempotency_key', 'lease_token', 'lease_until', 'failure_classification', 'financial_state'] as $column) {
            $test->assertTrue(in_array($column, $attemptColumns, true), 'T20 attempt column missing: ' . $column);
        }
        $test->assertSame(3, (int) $pdo->query('SELECT COUNT(*) FROM subscription_template_sets')->fetchColumn());
        $test->assertSame(3, (int) $pdo->query('SELECT COUNT(*) FROM subscription_response_rules')->fetchColumn());
    });

    $suite->test('T16-SQLITE additive migration preserves existing rows and leaves historical correlation unknown', static function (TestContext $test): void {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach (['orders', 'device_upgrade_orders', 'traffic_addon_orders', 'subscription_renewal_orders', 'catalog_orders', 'jobs', 'webhook_events', 'economic_actions', 'economic_action_outbox', 'ticket_notification_outbox'] as $table) {
            $pdo->exec('CREATE TABLE ' . $table . ' (id INTEGER PRIMARY KEY)');
            $pdo->exec('INSERT INTO ' . $table . ' (id) VALUES (1)');
        }
        $pdo->exec((string) file_get_contents(BASE_PATH . '/database/migrations/0.3.56_observability_foundation.sql'));
        foreach (['orders', 'device_upgrade_orders', 'traffic_addon_orders', 'subscription_renewal_orders', 'catalog_orders', 'jobs', 'webhook_events', 'economic_actions', 'economic_action_outbox', 'ticket_notification_outbox'] as $table) {
            $columns = array_column($pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_ASSOC), 'name');
            $test->assertTrue(in_array('correlation_id', $columns, true));
            $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn());
            $test->assertSame(null, $pdo->query('SELECT correlation_id FROM ' . $table . ' WHERE id=1')->fetchColumn());
        }
    });

    $suite->test('T17-SQLITE additive migration preserves existing business rows and enables forward recovery', static function (TestContext $test): void {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA foreign_keys=ON');
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
        $pdo->exec('CREATE TABLE admins (id INTEGER PRIMARY KEY)');
        $pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY)');
        $pdo->exec('CREATE TABLE subscriptions (id INTEGER PRIMARY KEY)');
        $pdo->exec('INSERT INTO users (id) VALUES (1)');
        $pdo->exec('INSERT INTO admins (id) VALUES (1)');
        $pdo->exec('INSERT INTO orders (id) VALUES (1)');
        $pdo->exec('INSERT INTO subscriptions (id) VALUES (1)');
        $migration = (string) file_get_contents(BASE_PATH . '/database/migrations/0.3.57_product_activation_funnel.sql');
        $test->assertContains('Forward recovery', $migration);
        $test->assertFalse(str_contains(strtoupper($migration), 'DROP TABLE'));
        $pdo->exec($migration);
        foreach (['product_events', 'activation_followups', 'activation_followup_suppressions'] as $table) {
            $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name=" . $pdo->quote($table))->fetchColumn());
        }
        foreach (['users', 'admins', 'orders', 'subscriptions'] as $table) {
            $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn(), 'T17 migration changed legacy rows in ' . $table);
        }
        $test->assertSame([], $pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC));
    });

    $suite->test('T18-SQLITE additive migration preserves admins and seeds repeat-safe declarative defaults', static function (TestContext $test): void {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA foreign_keys=ON');
        $pdo->exec('CREATE TABLE admins (id INTEGER PRIMARY KEY)');
        $pdo->exec('INSERT INTO admins (id) VALUES (1)');
        $migration = (string) file_get_contents(BASE_PATH . '/database/migrations/0.3.58_subscription_formats.sql');
        $test->assertContains('Forward recovery', $migration);
        $test->assertFalse(str_contains(strtoupper($migration), 'DROP TABLE'));
        $pdo->exec($migration);
        $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM admins')->fetchColumn());
        $test->assertSame(3, (int) $pdo->query('SELECT COUNT(*) FROM subscription_template_sets')->fetchColumn());
        $test->assertSame(3, (int) $pdo->query('SELECT COUNT(*) FROM subscription_template_versions')->fetchColumn());
        $test->assertSame(3, (int) $pdo->query('SELECT COUNT(*) FROM subscription_response_rules')->fetchColumn());
        $test->assertSame([], $pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC));
    });

    $suite->test('T19-SQLITE additive migration preserves legacy audit rows and defaults their result safely', static function (TestContext $test): void {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA foreign_keys=ON');
        $pdo->exec('CREATE TABLE admins (id INTEGER PRIMARY KEY)');
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
        $pdo->exec('CREATE TABLE audit_log (id INTEGER PRIMARY KEY,admin_id INTEGER NULL,user_id INTEGER NULL,action TEXT NOT NULL,entity_type TEXT NULL,entity_id TEXT NULL,context TEXT NULL,ip_address TEXT NULL,created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $pdo->exec("INSERT INTO admins (id) VALUES (1)");
        $pdo->exec("INSERT INTO audit_log (id,admin_id,action) VALUES (1,1,'legacy.action')");
        $migration = (string) file_get_contents(BASE_PATH . '/database/migrations/0.3.59_admin_security_platform.sql');
        $pdo->exec($migration);
        $event = $pdo->query('SELECT action,result,correlation_id FROM audit_log WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame('legacy.action', $event['action']);
        $test->assertSame('success', $event['result']);
        $test->assertSame(null, $event['correlation_id']);
        $test->assertSame(6, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name IN ('admin_sessions','admin_mfa_methods','admin_recovery_codes','management_api_keys','management_api_idempotency','management_api_rate_limits')")->fetchColumn());
        $test->assertSame([], $pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC));
        $test->assertContains('Forward recovery', $migration);
        $test->assertFalse(str_contains(strtoupper($migration), 'DROP TABLE'));
    });

    $suite->test('BCAST-01-SQLITE legacy delivery states migrate without reselecting terminal rows', static function (TestContext $test): void {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec(
            'CREATE TABLE broadcast_deliveries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                broadcast_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                status TEXT NOT NULL DEFAULT "pending",
                attempts INTEGER NOT NULL DEFAULT 0,
                telegram_message_id INTEGER NULL,
                error_message TEXT NULL,
                sent_at TEXT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )'
        );
        $pdo->exec(
            "INSERT INTO broadcast_deliveries (broadcast_id,user_id,status,attempts,error_message,sent_at) VALUES
             (1,1,'pending',0,NULL,NULL),
             (1,2,'sent',1,NULL,'2026-08-28 10:00:00'),
             (1,3,'failed',3,'legacy failure',NULL)"
        );
        $migration = (string) file_get_contents(BASE_PATH . '/database/migrations/0.3.62_broadcast_delivery_leases.sql');
        $pdo->exec($migration);
        $columns = array_column($pdo->query('PRAGMA table_info(broadcast_deliveries)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach (['delivery_state', 'lease_token', 'lease_until', 'attempt_count', 'processing_started_at', 'sent_at', 'last_error'] as $column) {
            $test->assertTrue(in_array($column, $columns, true), 'BCAST-01 SQLite column missing: ' . $column);
        }
        $states = $pdo->query('SELECT delivery_state FROM broadcast_deliveries ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        $test->assertSame(['PENDING', 'SENT', 'FINAL_FAILED'], $states);
        $test->assertSame(3, (int) $pdo->query('SELECT attempt_count FROM broadcast_deliveries WHERE id=3')->fetchColumn());
        $test->assertSame('legacy failure', (string) $pdo->query('SELECT last_error FROM broadcast_deliveries WHERE id=3')->fetchColumn());
        $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='index' AND name='idx_broadcast_delivery_claim'")->fetchColumn());
        $test->assertContains('at-least-once', $migration);
        $test->assertFalse(str_contains(strtoupper($migration), 'DROP TABLE'));
    });

    $suite->test('T11-SQLITE legacy updater schema migrates additively and remains forward-recoverable', static function (TestContext $test): void {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE app_updates (id INTEGER PRIMARY KEY,version TEXT NOT NULL,status TEXT NOT NULL)');
        $pdo->exec("INSERT INTO app_updates (id,version,status) VALUES (1,'0.3.42','installed')");
        $pdo->exec((string) file_get_contents(BASE_PATH . '/database/migrations/0.3.51_signed_recoverable_updater.sql'));
        $columns = array_column($pdo->query('PRAGMA table_info(app_updates)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach (['release_key_id', 'payload_sha256', 'phase', 'recovery_state', 'recovery_artifact'] as $column) {
            $test->assertTrue(in_array($column, $columns, true));
        }
        $test->assertSame('none', (string) $pdo->query('SELECT recovery_state FROM app_updates WHERE id=1')->fetchColumn());
        $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='update_install_claims'")->fetchColumn());
    });

    $suite->test('T13-SQLITE existing backup and import rows survive the additive forward-recovery migration', static function (TestContext $test): void {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA foreign_keys=ON');
        $pdo->exec('CREATE TABLE admins (id INTEGER PRIMARY KEY)');
        $pdo->exec('CREATE TABLE broadcasts (id INTEGER PRIMARY KEY)');
        $pdo->exec('CREATE TABLE backup_records (id TEXT PRIMARY KEY,status TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE legacy_imports (id TEXT PRIMARY KEY,status TEXT NOT NULL)');
        $pdo->exec("INSERT INTO backup_records (id,status) VALUES ('backup-existing','completed')");
        $pdo->exec("INSERT INTO legacy_imports (id,status) VALUES ('import-existing','analyzed')");
        $migration = (string) file_get_contents(BASE_PATH . '/database/migrations/0.3.53_safe_backup_import_media.sql');
        $pdo->exec($migration);
        $test->assertSame('completed', (string) $pdo->query("SELECT status FROM backup_records WHERE id='backup-existing'")->fetchColumn());
        $test->assertSame(0, (int) $pdo->query("SELECT cleanup_attempts FROM backup_records WHERE id='backup-existing'")->fetchColumn());
        $test->assertSame('analyzed', (string) $pdo->query("SELECT status FROM legacy_imports WHERE id='import-existing'")->fetchColumn());
        $test->assertSame('pending', (string) $pdo->query("SELECT cleanup_status FROM legacy_imports WHERE id='import-existing'")->fetchColumn());
        $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='news_media'")->fetchColumn());
        $test->assertContains('Forward recovery', $migration);
        $test->assertFalse(str_contains(strtoupper($migration), 'DROP TABLE'));
    });

    $suite->test('DB-MIGRATION-PARITY SQLite and MySQL fresh schemas expose the same table-column contract', static function (TestContext $test): void {
        $sqlite = SchemaContract::tables((string) file_get_contents(BASE_PATH . '/database/schema.sqlite.sql'));
        $mysql = SchemaContract::tables((string) file_get_contents(BASE_PATH . '/database/schema.sql'));
        $test->assertSame(array_keys($mysql), array_keys($sqlite), 'Fresh schema table list drift');
        foreach ($mysql as $table => $columns) {
            $test->assertSame($columns, $sqlite[$table] ?? [], 'Fresh schema columns drift for ' . $table);
        }
    });

    $suite->test('DB-SQLITE critical idempotency constraints reject duplicate webhook and access keys', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO webhook_events (provider,event_key,payload) VALUES ('fixture','event-1','{}')");
        $exception = $test->expectException(PDOException::class, static fn () => $pdo->exec("INSERT INTO webhook_events (provider,event_key,payload) VALUES ('fixture','event-1','{}')"));
        $test->assertSame('23000', (string) $exception->getCode());
        $pdo->exec("INSERT INTO telegram_callback_actions (action_key,first_update_id,updated_at) VALUES ('callback:fixture',1,CURRENT_TIMESTAMP)");
        $callbackDuplicate = $test->expectException(PDOException::class, static fn () => $pdo->exec("INSERT INTO telegram_callback_actions (action_key,first_update_id,updated_at) VALUES ('callback:fixture',2,CURRENT_TIMESTAMP)"));
        $test->assertSame('23000', (string) $callbackDuplicate->getCode());
    });

    $suite->test('T10-SQLITE remote idempotency identity is unique per node', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (910010,'t10_schema','T10')");
        $pdo->exec("INSERT INTO plans (code,name,duration_days,device_limit,traffic_gb,is_active) VALUES ('t10-schema','T10 schema',30,2,50,1)");
        $pdo->exec("INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,paid_at) VALUES ('t10-order-a',1,1,'yookassa',100,'RUB','paid','00000000-0000-4000-8000-000000001001',CURRENT_TIMESTAMP),('t10-order-b',1,1,'yookassa',100,'RUB','paid','00000000-0000-4000-8000-000000001002',CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO subscriptions (user_id,plan_id,source_order_id,status,subscription_token,device_limit,traffic_gb,starts_at,expires_at) VALUES (1,1,1,'active','t10-token-a',2,50,CURRENT_TIMESTAMP,'2030-01-01 00:00:00'),(1,1,2,'active','t10-token-b',2,50,CURRENT_TIMESTAMP,'2030-01-01 00:00:00')");
        $pdo->exec("INSERT INTO vpn_nodes (name,base_url,api_mode,verify_tls,is_active) VALUES ('T10 node','https://panel.example.test','auto',1,1)");
        $insert = $pdo->prepare('INSERT INTO vpn_accesses (subscription_id,node_id,client_email,client_uuid,sub_id,inbound_ids,status,remote_idempotency_key) VALUES (?,?,?,?,?,\'[7]\',\'active\',?)');
        $insert->execute([1, 1, 'first', '00000000-0000-4000-8000-000000001010', 'sub-a', 'stable-node-identity']);
        $duplicate = $test->expectException(PDOException::class, static fn () => $insert->execute([2, 1, 'second', '00000000-0000-4000-8000-000000001011', 'sub-b', 'stable-node-identity']));
        $test->assertSame('23000', (string) $duplicate->getCode());
    });

    $suite->test('T08-SQLITE economic action identity and outbox version constraints fail closed', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (910201,'schema_fixture','Schema')");
        $pdo->exec("INSERT INTO plans (code,name,duration_days,device_limit,traffic_gb,is_active) VALUES ('t08-schema','T08 schema',30,2,50,1)");
        $pdo->exec("INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,paid_at) VALUES ('t08-schema-order',1,1,'yookassa',100,'RUB','paid','00000000-0000-4000-8000-000000000201','2026-08-27 10:00:00')");
        $pdo->exec("INSERT INTO subscriptions (user_id,plan_id,source_order_id,status,subscription_token,device_limit,traffic_gb,starts_at,expires_at) VALUES (1,1,1,'active','t08-schema-token',2,50,'2026-08-27 10:00:00','2030-08-27 10:00:00')");
        $pdo->exec("INSERT INTO economic_actions (action_id,source_type,source_order_id,subscription_id,delta_type,delta_value,status,entitlement_version,applied_at) VALUES ('device_upgrade:schema-a','device_upgrade','schema-a',1,'device_limit',1,'applied',1,CURRENT_TIMESTAMP)");
        $duplicateSource = $test->expectException(PDOException::class, static fn () => $pdo->exec("INSERT INTO economic_actions (action_id,source_type,source_order_id,subscription_id,delta_type,delta_value) VALUES ('device_upgrade:schema-b','device_upgrade','schema-a',1,'device_limit',1)"));
        $test->assertSame('23000', (string) $duplicateSource->getCode());
        $pdo->exec("INSERT INTO economic_action_outbox (action_id,subscription_id,entitlement_version,effect_type) VALUES ('device_upgrade:schema-a',1,1,'sync_entitlement')");
        $invalidDelta = $test->expectException(PDOException::class, static fn () => $pdo->exec("INSERT INTO economic_actions (action_id,source_type,source_order_id,subscription_id,delta_type,delta_value) VALUES ('device_upgrade:schema-zero','device_upgrade','schema-zero',1,'device_limit',0)"));
        $test->assertSame('23000', (string) $invalidDelta->getCode());
    });

    $suite->test('T09-SQLITE legacy webhook rows migrate to recoverable terminal and retryable states', static function (TestContext $test): void {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE webhook_events (id INTEGER PRIMARY KEY AUTOINCREMENT,provider TEXT NOT NULL,event_key TEXT NOT NULL,payload TEXT NULL,processed_at TEXT NULL,created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,UNIQUE(provider,event_key))');
        $pdo->exec('CREATE TABLE tickets (id INTEGER PRIMARY KEY AUTOINCREMENT)');
        $pdo->exec('CREATE TABLE catalog_orders (public_id TEXT NOT NULL,ticket_id INTEGER NULL)');
        $pdo->exec("INSERT INTO webhook_events (provider,event_key,payload,processed_at,created_at) VALUES ('fixture','done','{}','2026-08-26 10:01:00','2026-08-26 10:00:00'),('fixture','stale','{}',NULL,'2026-08-26 10:02:00')");
        $pdo->exec("INSERT INTO tickets DEFAULT VALUES");
        $pdo->exec("INSERT INTO catalog_orders (public_id,ticket_id) VALUES ('legacy-linked-order',1)");
        $pdo->exec((string) file_get_contents(BASE_PATH . '/database/migrations/0.3.49_recoverable_webhooks.sql'));
        $rows = $pdo->query('SELECT event_key,state,received_at,finalized_at FROM webhook_events ORDER BY event_key')->fetchAll(PDO::FETCH_ASSOC);
        $test->assertSame('FINALIZED', (string) $rows[0]['state']);
        $test->assertSame('2026-08-26 10:00:00', (string) $rows[0]['received_at']);
        $test->assertSame('2026-08-26 10:01:00', (string) $rows[0]['finalized_at']);
        $test->assertSame('RETRYABLE', (string) $rows[1]['state']);
        $test->assertSame(null, $rows[1]['finalized_at']);
        $test->assertSame('legacy-linked-order', (string) $pdo->query('SELECT source_catalog_order_id FROM tickets WHERE id=1')->fetchColumn());
    });

    $suite->test('T09-SQLITE catalog fulfilment business key is unique', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (910801,'catalog_schema','Catalog')");
        $pdo->exec("INSERT INTO tickets (public_id,user_id,subject,status,last_message_at,source_catalog_order_id) VALUES ('T09SCHEMA001',1,'Schema','waiting_support',CURRENT_TIMESTAMP,'catalog-business-key')");
        $duplicate = $test->expectException(PDOException::class, static fn () => $pdo->exec("INSERT INTO tickets (public_id,user_id,subject,status,last_message_at,source_catalog_order_id) VALUES ('T09SCHEMA002',1,'Schema','waiting_support',CURRENT_TIMESTAMP,'catalog-business-key')"));
        $test->assertSame('23000', (string) $duplicate->getCode());
    });

    $suite->test('T10-SQLITE legacy expired access migrates to durable revocation_pending work', static function (TestContext $test): void {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE subscriptions (id INTEGER PRIMARY KEY,status TEXT NOT NULL,expires_at TEXT NOT NULL,provisioned_at TEXT NULL,created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $pdo->exec('CREATE TABLE vpn_accesses (id INTEGER PRIMARY KEY,subscription_id INTEGER NOT NULL,node_id INTEGER NOT NULL,client_email TEXT NOT NULL,client_uuid TEXT NOT NULL,sub_id TEXT NOT NULL,inbound_ids TEXT NOT NULL,status TEXT NOT NULL,last_error TEXT NULL,created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,UNIQUE(subscription_id,node_id))');
        $pdo->exec("INSERT INTO subscriptions (id,status,expires_at) VALUES (1,'expired','2026-08-26 10:00:00')");
        $pdo->exec("INSERT INTO vpn_accesses (id,subscription_id,node_id,client_email,client_uuid,sub_id,inbound_ids,status) VALUES (1,1,7,'legacy','00000000-0000-4000-8000-000000001050','legacy','[7]','active')");
        $pdo->exec((string) file_get_contents(BASE_PATH . '/database/migrations/0.3.50_provisioning_reconciliation.sql'));
        $access = $pdo->query('SELECT * FROM vpn_accesses WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame('00000000-0000-4000-8000-000000001050', (string) $access['remote_idempotency_key']);
        $test->assertSame('revoked', (string) $access['desired_state']);
        $test->assertSame('revocation_pending', (string) $access['reconciliation_state']);
        $test->assertTrue((int) $access['desired_version'] > (int) $access['applied_version']);
        $test->assertTrue((string) $pdo->query('SELECT revocation_pending_at FROM subscriptions WHERE id=1')->fetchColumn() !== '');
    });
};
