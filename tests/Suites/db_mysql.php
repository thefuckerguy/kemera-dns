<?php

declare(strict_types=1);

use Vpn\Cabinet\Tests\Framework\TestContext;
use Vpn\Cabinet\Tests\Framework\TestSuite;
use Vpn\Cabinet\Payment\EconomicActionService;
use Vpn\Cabinet\Vpn\Subscription\SubscriptionTemplateService;
use Vpn\Cabinet\Database\SchemaComparator;
use Vpn\Cabinet\Tests\Support\LegacyServerBaseline;
use Vpn\Cabinet\Tests\Support\Process;
use Vpn\Cabinet\Tests\Support\SchemaContract;
use Vpn\Cabinet\Tests\Support\TestDatabase;

return static function (TestSuite $suite): void {
    $expectedFamily = strtolower((string) getenv('TEST_MYSQL_EXPECTED_FAMILY'));
    $upgradeContractName = match ($expectedFamily) {
        'mysql' => 'UPGRADE-REAL-0.3.42-MYSQL',
        'mariadb' => 'UPGRADE-REAL-0.3.42-MARIADB',
        default => 'UPGRADE-REAL-0.3.42-UNKNOWN',
    };

    $suite->test('T18-MYSQL immutable template versions and atomic audit use the production schema', static function (TestContext $test): void {
        $pdo = TestDatabase::mysql($test);
        $suffix = bin2hex(random_bytes(6));
        $pdo->prepare('INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES (?,?,?,?,1)')
            ->execute(['t18_' . $suffix, 'fixture', 'T18 MySQL', 'owner']);
        $adminId = (int) $pdo->lastInsertId();
        $key = 't18-mysql-' . $suffix;
        $service = new SubscriptionTemplateService();
        $first = $service->saveVersion($key, 'T18 MySQL', 'mihomo', SubscriptionTemplateService::defaultJson('mihomo'), true, $adminId, '127.0.0.1');
        $config = json_decode(SubscriptionTemplateService::defaultJson('mihomo'), true, 16, JSON_THROW_ON_ERROR);
        $config['mixed_port'] = 7891;
        $second = $service->saveVersion($key, 'T18 MySQL', 'mihomo', json_encode($config, JSON_THROW_ON_ERROR), true, $adminId, '127.0.0.1');
        $test->assertSame(1, $first['version']);
        $test->assertSame(2, $second['version']);
        $statement = $pdo->prepare('SELECT active_version FROM subscription_template_sets WHERE template_key=?');
        $statement->execute([$key]);
        $test->assertSame(2, (int) $statement->fetchColumn());
        $statement = $pdo->prepare("SELECT COUNT(*) FROM audit_log WHERE entity_type='subscription_template' AND entity_id=?");
        $statement->execute([$key]);
        $test->assertSame(2, (int) $statement->fetchColumn());
    });
    $suite->test('DB-MYSQL fresh schema loads twice on disposable MySQL or MariaDB', static function (TestContext $test): void {
        $pdo = TestDatabase::mysql($test);
        $pdo->exec((string) file_get_contents(BASE_PATH . '/database/schema.sql'));
        $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
        $test->assertTrue($version !== '', 'MySQL/MariaDB version is unavailable');
        $tables = $pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchColumn();
        $test->assertTrue((int) $tables >= 50, 'MySQL/MariaDB fresh schema is unexpectedly incomplete');
    });

    $suite->test($upgradeContractName, static function (TestContext $test) use ($expectedFamily): void {
        $baselineManifest = LegacyServerBaseline::verify();
        $test->assertSame('historical-engine-logical-dump', (string) $baselineManifest['baseline_kind']);

        $upgraded = TestDatabase::mysql($test, LegacyServerBaseline::dumpPath());
        $actualVersion = (string) $upgraded->query('SELECT VERSION()')->fetchColumn();
        $actualFamily = str_contains(strtolower($actualVersion), 'mariadb') ? 'mariadb' : 'mysql';
        $test->assertSame($expectedFamily, $actualFamily, 'Historical upgrade ran on the wrong database family');
        $test->assertSame(62, (int) $upgraded->query(
            "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE'"
        )->fetchColumn(), 'Historical 0.3.42 logical baseline table count drifted');

        $before = $upgraded->query(
            "SELECT u.telegram_id,o.public_id,o.amount,o.currency,s.subscription_token,s.status
             FROM users u JOIN orders o ON o.user_id=u.id JOIN subscriptions s ON s.source_order_id=o.id
             WHERE u.telegram_id=903420002"
        )->fetch(PDO::FETCH_ASSOC);
        $test->assertSame('legacy-server-order', (string) $before['public_id']);
        $test->assertSame('legacy-server-token', (string) $before['subscription_token']);

        TestDatabase::applyMigrations($upgraded, '0.3.43_rbac_deny_default.sql');
        TestDatabase::applyMigrations($upgraded, '0.3.43_rbac_deny_default.sql');

        $test->assertSame(92, (int) $upgraded->query(
            "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE'"
        )->fetchColumn(), 'Historical server database did not reach the exact current table contract');
        $test->assertSame(0, (int) $upgraded->query(
            "SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema=DATABASE() AND table_type='BASE TABLE' AND engine<>'InnoDB'"
        )->fetchColumn(), 'Historical server upgrade left non-InnoDB tables');

        $after = $upgraded->query(
            "SELECT u.telegram_id,o.public_id,o.amount,o.currency,s.subscription_token,s.status
             FROM users u JOIN orders o ON o.user_id=u.id JOIN subscriptions s ON s.source_order_id=o.id
             WHERE u.telegram_id=903420002"
        )->fetch(PDO::FETCH_ASSOC);
        $test->assertSame('legacy-server-order', (string) $after['public_id']);
        $test->assertSame('299.00000000', (string) $after['amount']);
        $test->assertSame('RUB', (string) $after['currency']);
        $test->assertSame('legacy-server-token', (string) $after['subscription_token']);
        $test->assertSame('active', (string) $after['status']);

        $fresh = TestDatabase::mysql($test);
        $test->assertSame(
            [],
            SchemaComparator::differences(SchemaComparator::capture($upgraded), SchemaComparator::capture($fresh)),
            'Historical 0.3.42 server upgrade differs from a fresh current schema',
        );
    });

    $suite->test('REG-02-MYSQL packaged schema and targeted repair expose the canonical integrity contract', static function (TestContext $test): void {
        $baseline = (string) file_get_contents(BASE_PATH . '/tests/Fixtures/releases/0.3.42/schema.sql');
        $latest = (string) file_get_contents(BASE_PATH . '/database/schema.sql');
        $repair = (string) file_get_contents(BASE_PATH . '/src/Database/SchemaParityRepair.php');
        foreach ([
            'fk_device_upgrade_economic_action',
            'fk_traffic_addon_economic_action',
            'fk_subscription_renewal_economic_action',
            'fk_redemption_economic_action',
            'fk_email_codes_user',
            'fk_tickets_assignee',
            'idx_operational_heartbeats_updated',
        ] as $object) {
            $test->assertFalse(str_contains($baseline, $object), 'Original MySQL fixture unexpectedly contains REG-02 object ' . $object);
            $test->assertContains($object, $latest, 'Canonical MySQL schema is missing REG-02 object ' . $object);
            $test->assertContains($object, $repair, 'Targeted MySQL repair is missing REG-02 object ' . $object);
        }
        $test->assertContains('ALTER TABLE', $repair, 'REG-02 MySQL repair must use targeted ALTER TABLE');
        $test->assertContains('applyMysql', $repair, 'REG-02 MySQL must have a separate driver strategy');
    });

    $suite->test('REG-02-MYSQL canonical constraints and index survive repeated targeted repair', static function (TestContext $test): void {
        $pdo = TestDatabase::mysql($test);
        $beforeTables = (int) $pdo->query(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()'
        )->fetchColumn();
        TestDatabase::applyMigrations($pdo, '0.3.61_schema_parity_repair.sql');
        TestDatabase::applyMigrations($pdo, '0.3.61_schema_parity_repair.sql');
        $test->assertSame($beforeTables, (int) $pdo->query(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()'
        )->fetchColumn(), 'REG-02 MySQL repair changed the table count');

        $foreignKeys = [
            ['device_upgrade_orders', 'economic_action_id', 'economic_actions', 'action_id', 'SET NULL'],
            ['traffic_addon_orders', 'economic_action_id', 'economic_actions', 'action_id', 'SET NULL'],
            ['subscription_renewal_orders', 'economic_action_id', 'economic_actions', 'action_id', 'SET NULL'],
            ['promo_redemptions', 'economic_action_id', 'economic_actions', 'action_id', 'SET NULL'],
            ['email_verification_codes', 'user_id', 'users', 'id', 'CASCADE'],
            ['tickets', 'assignee_admin_id', 'admins', 'id', 'SET NULL'],
        ];
        $statement = $pdo->prepare(
            'SELECT COUNT(*)
             FROM information_schema.key_column_usage k
             JOIN information_schema.referential_constraints r
               ON r.constraint_schema=k.constraint_schema AND r.table_name=k.table_name
              AND r.constraint_name=k.constraint_name
             WHERE k.table_schema=DATABASE() AND k.table_name=? AND k.column_name=?
               AND k.referenced_table_name=? AND k.referenced_column_name=? AND r.delete_rule=?'
        );
        foreach ($foreignKeys as $foreignKey) {
            $statement->execute($foreignKey);
            $test->assertSame(1, (int) $statement->fetchColumn(), 'REG-02 MySQL FK is missing for ' . $foreignKey[0]);
        }
        $index = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.statistics
             WHERE table_schema=DATABASE() AND table_name=? AND index_name=?'
        );
        $index->execute(['operational_heartbeats', 'idx_operational_heartbeats_updated']);
        $test->assertTrue((int) $index->fetchColumn() >= 1, 'REG-02 MySQL heartbeat index is missing');
        $test->assertTrue(count(SchemaComparator::capture($pdo)) >= 50, 'REG-02 MySQL semantic comparator is incomplete');
    });

    $suite->test('DB-MYSQL current migrations are repeat-safe through updater preparation', static function (TestContext $test): void {
        $pdo = TestDatabase::mysql($test);
        TestDatabase::applyCurrentMigrations($pdo);
        TestDatabase::applyCurrentMigrations($pdo);
        $stmt = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('auth_rate_limits','operational_heartbeats','economic_actions','economic_action_outbox','webhook_rate_limits','telegram_inbox','telegram_callback_actions','telegram_rate_limits')");
        $test->assertSame(8, (int) $stmt->fetchColumn());
        $columns = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='webhook_events'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['state', 'lease_token', 'lease_until', 'attempts', 'last_error', 'provider_state', 'provider_revision', 'provider_payload', 'received_at', 'finalized_at'] as $column) {
            $test->assertTrue(in_array($column, $columns, true), 'T09 MySQL webhook column missing: ' . $column);
        }
        $accessColumns = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='vpn_accesses'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['lease_token', 'lease_until', 'attempt', 'desired_version', 'applied_version', 'desired_state', 'reconciliation_state', 'desired_payload', 'desired_fingerprint', 'remote_idempotency_key', 'next_attempt_at'] as $column) {
            $test->assertTrue(in_array($column, $accessColumns, true), 'T10 MySQL vpn_access column missing: ' . $column);
        }
        $updateColumns = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='app_updates'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['release_key_id', 'payload_sha256', 'phase', 'recovery_state', 'recovery_artifact'] as $column) {
            $test->assertTrue(in_array($column, $updateColumns, true), 'T11 MySQL app_updates column missing: ' . $column);
        }
        $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='update_install_claims'")->fetchColumn());
        $telegramColumns = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='telegram_inbox'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['update_id', 'received_at', 'processing_state', 'attempts', 'lease_token', 'lease_until', 'action_key', 'quota_checked_at', 'last_error_code', 'processed_at'] as $column) {
            $test->assertTrue(in_array($column, $telegramColumns, true), 'T12 MySQL inbox column missing: ' . $column);
        }
        $legacyColumns = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='legacy_imports'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['import_mode', 'phase', 'checkpoint_json', 'parameters_json', 'lease_token', 'lease_until', 'attempts', 'started_at', 'updated_at', 'cleanup_status', 'cleanup_attempts', 'cleanup_error'] as $column) {
            $test->assertTrue(in_array($column, $legacyColumns, true), 'T13 MySQL legacy import column missing: ' . $column);
        }
        $broadcastColumns = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='broadcast_deliveries'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['delivery_state', 'lease_token', 'lease_until', 'attempt_count', 'processing_started_at', 'sent_at', 'last_error'] as $column) {
            $test->assertTrue(in_array($column, $broadcastColumns, true), 'BCAST-01 MySQL delivery column missing: ' . $column);
        }
        $backupColumns = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='backup_records'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['cleanup_attempts', 'cleanup_error'] as $column) {
            $test->assertTrue(in_array($column, $backupColumns, true), 'T13 MySQL backup cleanup column missing: ' . $column);
        }
        $test->assertSame(2, (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('news_media_quota_locks','news_media')")->fetchColumn());
        $test->assertSame(2, (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('support_rate_limits','ticket_notification_outbox')")->fetchColumn());
        $ticketColumns = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='tickets'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['assignee_admin_id', 'version', 'sla_due_at', 'first_response_at'] as $column) {
            $test->assertTrue(in_array($column, $ticketColumns, true), 'T15 MySQL ticket column missing: ' . $column);
        }
        foreach (['orders', 'device_upgrade_orders', 'traffic_addon_orders', 'subscription_renewal_orders', 'catalog_orders', 'jobs', 'webhook_events', 'economic_actions', 'economic_action_outbox', 'ticket_notification_outbox'] as $table) {
            $columns = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=" . $pdo->quote($table))->fetchAll(PDO::FETCH_COLUMN);
            $test->assertTrue(in_array('correlation_id', $columns, true), 'T16 MySQL correlation column missing: ' . $table);
        }
        $test->assertSame(3, (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('product_events','activation_followups','activation_followup_suppressions')")->fetchColumn());
        $test->assertSame(6, (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('admin_sessions','admin_mfa_methods','admin_recovery_codes','management_api_keys','management_api_idempotency','management_api_rate_limits')")->fetchColumn());
        $auditColumns = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='audit_log'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['result', 'correlation_id'] as $column) {
            $test->assertTrue(in_array($column, $auditColumns, true), 'T19 MySQL audit column missing: ' . $column);
        }
        $test->assertSame(5, (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('recurring_mandates','subscription_renewal_policies','renewal_attempts','renewal_notification_outbox','recurring_financial_events')")->fetchColumn());
        $attemptColumns = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='renewal_attempts'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['renewal_cycle_key', 'provider_payment_id', 'state', 'attempt_number', 'idempotency_key', 'lease_token', 'lease_until', 'failure_classification', 'financial_state'] as $column) {
            $test->assertTrue(in_array($column, $attemptColumns, true), 'T20 MySQL attempt column missing: ' . $column);
        }
    });

    $suite->test('T10-MYSQL remote idempotency identity is unique per node', static function (TestContext $test): void {
        $pdo = TestDatabase::mysql($test);
        $suffix = bin2hex(random_bytes(6));
        $pdo->prepare('INSERT INTO users (telegram_id,username,first_name) VALUES (?,?,?)')
            ->execute([random_int(100000000, 900000000), 't10_' . $suffix, 'T10 MySQL']);
        $userId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO plans (code,name,duration_days,device_limit,traffic_gb,is_active) VALUES (?,?,?,?,?,1)')
            ->execute(['t10-' . $suffix, 'T10 ' . $suffix, 30, 2, 50]);
        $planId = (int) $pdo->lastInsertId();
        $order = $pdo->prepare('INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,paid_at) VALUES (?,?,?,"yookassa",100,"RUB","paid",?,CURRENT_TIMESTAMP)');
        $order->execute(['t10-order-a-' . $suffix, $userId, $planId, 't10-key-a-' . $suffix]);
        $orderA = (int) $pdo->lastInsertId();
        $order->execute(['t10-order-b-' . $suffix, $userId, $planId, 't10-key-b-' . $suffix]);
        $orderB = (int) $pdo->lastInsertId();
        $subscription = $pdo->prepare('INSERT INTO subscriptions (user_id,plan_id,source_order_id,status,subscription_token,device_limit,traffic_gb,starts_at,expires_at) VALUES (?,?,?,"active",?,2,50,CURRENT_TIMESTAMP,"2030-01-01 00:00:00")');
        $subscription->execute([$userId, $planId, $orderA, 't10-token-a-' . $suffix]);
        $subscriptionA = (int) $pdo->lastInsertId();
        $subscription->execute([$userId, $planId, $orderB, 't10-token-b-' . $suffix]);
        $subscriptionB = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO vpn_nodes (name,base_url,api_mode,verify_tls,is_active) VALUES (?,"https://panel.example.test","auto",1,1)')
            ->execute(['T10 node ' . $suffix]);
        $nodeId = (int) $pdo->lastInsertId();
        $remoteKey = 't10-remote-' . $suffix;
        $insert = $pdo->prepare('INSERT INTO vpn_accesses (subscription_id,node_id,client_email,client_uuid,sub_id,inbound_ids,status,remote_idempotency_key) VALUES (?,?,?,?,?,"[7]","active",?)');
        $insert->execute([$subscriptionA, $nodeId, 'first-' . $suffix, 't10-client-a-' . $suffix, 'sub-a-' . $suffix, $remoteKey]);
        $duplicate = $test->expectException(PDOException::class, static fn () => $insert->execute([$subscriptionB, $nodeId, 'second-' . $suffix, 't10-client-b-' . $suffix, 'sub-b-' . $suffix, $remoteKey]));
        $test->assertSame('23000', (string) $duplicate->getCode());
    });

    $suite->test('DB-MYSQL fresh schema contract matches SQLite package schema', static function (TestContext $test): void {
        $sqlite = SchemaContract::tables((string) file_get_contents(BASE_PATH . '/database/schema.sqlite.sql'));
        $mysql = SchemaContract::tables((string) file_get_contents(BASE_PATH . '/database/schema.sql'));
        $test->assertSame($mysql, $sqlite, 'Packaged MySQL/SQLite schema contract drift');
    });

    $suite->test('DB-MYSQL critical webhook idempotency constraint rejects duplicate event key', static function (TestContext $test): void {
        $pdo = TestDatabase::mysql($test);
        $key = 'ci-event-' . bin2hex(random_bytes(6));
        $stmt = $pdo->prepare('INSERT INTO webhook_events (provider,event_key,payload) VALUES (?,?,?)');
        $stmt->execute(['fixture', $key, '{}']);
        $exception = $test->expectException(PDOException::class, static fn () => $stmt->execute(['fixture', $key, '{}']));
        $test->assertSame('23000', (string) $exception->getCode());
        $pdo->exec("INSERT INTO telegram_callback_actions (action_key,first_update_id,updated_at) VALUES ('callback:mysql-fixture',1,CURRENT_TIMESTAMP)");
        $callbackDuplicate = $test->expectException(PDOException::class, static fn () => $pdo->exec("INSERT INTO telegram_callback_actions (action_key,first_update_id,updated_at) VALUES ('callback:mysql-fixture',2,CURRENT_TIMESTAMP)"));
        $test->assertSame('23000', (string) $callbackDuplicate->getCode());
    });

    $suite->test('T09-MYSQL catalog fulfilment business key rejects duplicate tickets', static function (TestContext $test): void {
        $pdo = TestDatabase::mysql($test);
        $suffix = bin2hex(random_bytes(6));
        $pdo->prepare('INSERT INTO users (telegram_id,username,first_name) VALUES (?,?,?)')
            ->execute([random_int(100000000, 900000000), 't09_' . $suffix, 'T09 MySQL']);
        $userId = (int) $pdo->lastInsertId();
        $insert = $pdo->prepare('INSERT INTO tickets (public_id,user_id,subject,status,last_message_at,source_catalog_order_id) VALUES (?, ?, "T09", "waiting_support", CURRENT_TIMESTAMP, ?)');
        $insert->execute([strtoupper(substr($suffix . '000000000000', 0, 12)), $userId, 'catalog-' . $suffix]);
        $duplicatePublicId = strtoupper(substr(strrev($suffix) . '111111111111', 0, 12));
        $duplicate = $test->expectException(PDOException::class, static fn () => $insert->execute([$duplicatePublicId, $userId, 'catalog-' . $suffix]));
        $test->assertSame('23000', (string) $duplicate->getCode());
    });

    $suite->test('T08-MYSQL concurrent device traffic renewal and promo deltas preserve their sums', static function (TestContext $test): void {
        $pdo = TestDatabase::mysql($test);
        $seed = static function (string $label) use ($pdo): int {
            $suffix = bin2hex(random_bytes(6));
            $pdo->prepare('INSERT INTO users (telegram_id,username,first_name) VALUES (?,?,?)')
                ->execute([random_int(100000000, 900000000), 't08_' . $suffix, 'T08 MySQL']);
            $userId = (int) $pdo->lastInsertId();
            $pdo->prepare('INSERT INTO plans (code,name,duration_days,device_limit,traffic_gb,is_active) VALUES (?,?,?,?,?,1)')
                ->execute(['t08-' . $label . '-' . $suffix, 'T08 ' . $label, 30, 2, 100]);
            $planId = (int) $pdo->lastInsertId();
            $pdo->prepare('INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,paid_at) VALUES (?,?,?,?,100,"RUB","paid",?,?)')
                ->execute(['t08-order-' . $suffix, $userId, $planId, 'yookassa', '00000000-0000-4000-8000-' . $suffix, '2026-08-27 10:00:00']);
            $orderId = (int) $pdo->lastInsertId();
            $pdo->prepare('INSERT INTO subscriptions (user_id,plan_id,source_order_id,status,subscription_token,device_limit,traffic_gb,starts_at,expires_at) VALUES (?,?,?,"active",?,?,?,"2026-08-27 10:00:00","2030-01-01 10:00:00")')
                ->execute([$userId, $planId, $orderId, hash('sha256', 't08-' . $suffix), 2, 100]);
            return (int) $pdo->lastInsertId();
        };
        $runPair = static function (string $label, int $subscriptionId, array $first, array $second) use ($test): void {
            $directory = $test->tempDir('vpn-mysql-economic-' . $label);
            $barrier = $directory . '/barrier.log';
            $commands = [];
            foreach ([['worker-a', $first], ['worker-b', $second]] as [$worker, $action]) {
                $commands[] = [
                    PHP_BINARY,
                    BASE_PATH . '/tests/Probes/economic-action-worker.php',
                    'mysql',
                    '-',
                    $barrier,
                    $worker,
                    $action['action_id'],
                    $action['source_type'],
                    $action['source_order_id'],
                    (string) $subscriptionId,
                    $action['delta_type'],
                    (string) $action['delta_value'],
                ];
            }
            foreach (Process::runConcurrent($commands, 30) as $result) {
                $test->assertSame(0, $result['exit_code'], 'MySQL economic worker failed: ' . trim($result['stdout'] . ' ' . $result['stderr']));
                $test->assertContains('OK economic-action', $result['stdout']);
            }
        };

        $deviceId = $seed('device');
        $runPair('device', $deviceId,
            ['action_id' => 'device_upgrade:mysql-device-a-' . $deviceId, 'source_type' => EconomicActionService::SOURCE_DEVICE_UPGRADE, 'source_order_id' => 'mysql-device-a-' . $deviceId, 'delta_type' => EconomicActionService::DELTA_DEVICE_LIMIT, 'delta_value' => 1],
            ['action_id' => 'device_upgrade:mysql-device-b-' . $deviceId, 'source_type' => EconomicActionService::SOURCE_DEVICE_UPGRADE, 'source_order_id' => 'mysql-device-b-' . $deviceId, 'delta_type' => EconomicActionService::DELTA_DEVICE_LIMIT, 'delta_value' => 1],
        );
        $trafficId = $seed('traffic');
        $runPair('traffic', $trafficId,
            ['action_id' => 'traffic_addon:mysql-traffic-a-' . $trafficId, 'source_type' => EconomicActionService::SOURCE_TRAFFIC_ADDON, 'source_order_id' => 'mysql-traffic-a-' . $trafficId, 'delta_type' => EconomicActionService::DELTA_TRAFFIC_GB, 'delta_value' => 10],
            ['action_id' => 'traffic_addon:mysql-traffic-b-' . $trafficId, 'source_type' => EconomicActionService::SOURCE_TRAFFIC_ADDON, 'source_order_id' => 'mysql-traffic-b-' . $trafficId, 'delta_type' => EconomicActionService::DELTA_TRAFFIC_GB, 'delta_value' => 20],
        );
        $renewalId = $seed('renewal');
        $runPair('renewal', $renewalId,
            ['action_id' => 'subscription_renewal:mysql-renew-a-' . $renewalId, 'source_type' => EconomicActionService::SOURCE_RENEWAL, 'source_order_id' => 'mysql-renew-a-' . $renewalId, 'delta_type' => EconomicActionService::DELTA_EXPIRES_DAYS, 'delta_value' => 30],
            ['action_id' => 'subscription_renewal:mysql-renew-b-' . $renewalId, 'source_type' => EconomicActionService::SOURCE_RENEWAL, 'source_order_id' => 'mysql-renew-b-' . $renewalId, 'delta_type' => EconomicActionService::DELTA_EXPIRES_DAYS, 'delta_value' => 30],
        );
        $mixedId = $seed('mixed');
        $runPair('mixed', $mixedId,
            ['action_id' => 'subscription_renewal:mysql-mixed-a-' . $mixedId, 'source_type' => EconomicActionService::SOURCE_RENEWAL, 'source_order_id' => 'mysql-mixed-a-' . $mixedId, 'delta_type' => EconomicActionService::DELTA_EXPIRES_DAYS, 'delta_value' => 30],
            ['action_id' => 'promo:mysql-mixed-b-' . $mixedId, 'source_type' => EconomicActionService::SOURCE_PROMO, 'source_order_id' => 'mysql-mixed-b-' . $mixedId, 'delta_type' => EconomicActionService::DELTA_EXPIRES_DAYS, 'delta_value' => 5],
        );

        $test->assertSame(4, (int) $pdo->query('SELECT device_limit FROM subscriptions WHERE id=' . $deviceId)->fetchColumn());
        $test->assertSame(130, (int) $pdo->query('SELECT traffic_gb FROM subscriptions WHERE id=' . $trafficId)->fetchColumn());
        $test->assertSame(strtotime('2030-03-02 10:00:00'), strtotime((string) $pdo->query('SELECT expires_at FROM subscriptions WHERE id=' . $renewalId)->fetchColumn()));
        $test->assertSame(strtotime('2030-02-05 10:00:00'), strtotime((string) $pdo->query('SELECT expires_at FROM subscriptions WHERE id=' . $mixedId)->fetchColumn()));
        $test->assertSame(8, (int) $pdo->query('SELECT COUNT(*) FROM economic_actions WHERE subscription_id IN (' . implode(',', [$deviceId, $trafficId, $renewalId, $mixedId]) . ')')->fetchColumn());
    });
};
