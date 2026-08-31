<?php

declare(strict_types=1);

use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Database\SchemaComparator;
use Vpn\Cabinet\Domain\BotTextService;
use Vpn\Cabinet\Domain\TicketNotificationOutbox;
use Vpn\Cabinet\Import\LegacyImportService;
use Vpn\Cabinet\Payment\RecurringBillingService;
use Vpn\Cabinet\Payment\WebhookEventService;
use Vpn\Cabinet\Payment\WebhookLeaseBusy;
use Vpn\Cabinet\Tests\Fakes\FakeTelegram;
use Vpn\Cabinet\Tests\Fakes\FakeThreeXUi;
use Vpn\Cabinet\Tests\Fakes\StatefulFakeThreeXUi;
use Vpn\Cabinet\Tests\Framework\TestContext;
use Vpn\Cabinet\Tests\Framework\TestSuite;
use Vpn\Cabinet\Tests\Support\LegacyServerBaseline;
use Vpn\Cabinet\Tests\Support\Process;
use Vpn\Cabinet\Tests\Support\RevokeConcurrencyContract;
use Vpn\Cabinet\Tests\Support\TestDatabase;
use Vpn\Cabinet\Vpn\ProvisioningService;

return static function (TestSuite $suite): void {
    RevokeConcurrencyContract::register(
        $suite,
        'mysql',
        static fn (TestContext $test): PDO => TestDatabase::mysql($test),
    );

    /** @return array{results:list<array{exit_code:int,stdout:string,stderr:string}>,calls:list<string>} */
    $runWorkers = static function (TestContext $test, string $scenario, string $argument = ''): array {
        $directory = $test->tempDir('vpn-mysql-' . $scenario);
        $barrier = $directory . '/barrier.log';
        $callLog = $directory . '/calls.log';
        $commands = [];
        foreach (['worker-a', 'worker-b'] as $worker) {
            $commands[] = [
                PHP_BINARY,
                BASE_PATH . '/tests/Probes/concurrency-worker.php',
                $scenario,
                '-',
                $barrier,
                $callLog,
                $worker,
                $argument,
            ];
        }
        $results = Process::runConcurrent($commands, 40);
        foreach ($results as $result) {
            $test->assertSame(
                0,
                $result['exit_code'],
                'MySQL ' . $scenario . ' worker failed: ' . trim($result['stdout'] . ' ' . $result['stderr']),
            );
            $test->assertContains('OK ' . $scenario, $result['stdout']);
        }
        return [
            'results' => $results,
            'calls' => is_file($callLog) ? (file($callLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [],
        ];
    };

    /** @return array{user_id:int,plan_id:int,order_id:int,node_id:int} */
    $seedProvisioning = static function (PDO $pdo, string $label): array {
        $suffix = substr(hash('sha256', $label . random_bytes(8)), 0, 12);
        $pdo->prepare('INSERT INTO users (telegram_id,username,first_name) VALUES (?,?,?)')
            ->execute([random_int(100000000, 900000000), 'mysql_' . $suffix, 'MySQL']);
        $userId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO plans (code,name,duration_days,device_limit,traffic_gb,is_active) VALUES (?,?,?,?,?,1)')
            ->execute(['mysql-' . $suffix, 'MySQL ' . $label, 30, 2, 50]);
        $planId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,paid_at)
             VALUES (?,?,?,"yookassa",100,"RUB","paid",?,CURRENT_TIMESTAMP)'
        )->execute(['mysql-order-' . $suffix, $userId, $planId, 'mysql-key-' . $suffix]);
        $orderId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO vpn_nodes (name,base_url,api_mode,verify_tls,is_active)
             VALUES (?,"https://panel.example.test","auto",1,1)'
        )->execute(['MySQL node ' . $suffix]);
        $nodeId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO plan_targets (plan_id,node_id,inbound_ids) VALUES (?,? ,"[7]")')
            ->execute([$planId, $nodeId]);
        return compact('userId', 'planId', 'orderId', 'nodeId');
    };

    $suite->test('DB-MYSQL runtime identity fresh schema seed constraints charset and repeated initialization pass', static function (TestContext $test): void {
        $pdo = TestDatabase::mysql($test, seedPath: BASE_PATH . '/database/seed.sql');
        $pdo->exec((string) file_get_contents(BASE_PATH . '/database/schema.sql'));
        $pdo->exec((string) file_get_contents(BASE_PATH . '/database/seed.sql'));
        $database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        $test->assertContains('_t_', $database, 'Fresh test did not create an isolated physical database');
        $test->assertTrue((string) $pdo->query('SELECT VERSION()')->fetchColumn() !== '');
        $test->assertSame('REPEATABLE-READ', TestDatabase::mysqlTransactionIsolation($pdo));
        $test->assertSame(92, (int) $pdo->query(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type="BASE TABLE"'
        )->fetchColumn());
        $test->assertSame(0, (int) $pdo->query(
            'SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema=DATABASE() AND (engine<>"InnoDB" OR table_collation<>"utf8mb4_unicode_ci")'
        )->fetchColumn());
        $test->assertTrue((int) $pdo->query(
            'SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema=DATABASE()'
        )->fetchColumn() >= 70, 'Fresh schema has too few foreign keys');
        $test->assertTrue((int) $pdo->query(
            'SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE()'
        )->fetchColumn() >= 190, 'Fresh schema has too few indexes');
        $test->assertSame(3, (int) $pdo->query('SELECT COUNT(*) FROM plans')->fetchColumn());
        $test->assertSame(3, (int) $pdo->query('SELECT COUNT(*) FROM reply_templates')->fetchColumn());
        $test->assertSame(3, (int) $pdo->query('SELECT COUNT(*) FROM instructions')->fetchColumn());
        $test->assertSame(3, (int) $pdo->query('SELECT COUNT(*) FROM subscription_template_sets')->fetchColumn());
        $column = $pdo->query(
            'SELECT is_nullable,column_default,column_type,collation_name
             FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name="orders" AND column_name="amount"'
        )->fetch(PDO::FETCH_ASSOC);
        $test->assertSame('NO', (string) $column['is_nullable']);
        $test->assertSame('decimal(20,8)', strtolower((string) $column['column_type']));
        $test->assertSame(null, $column['column_default']);
        $test->assertSame(null, $column['collation_name']);
    });

    $suite->test('DB-MYSQL real 0.3.42 upgrade is repeat-safe and semantically identical to fresh latest', static function (TestContext $test): void {
        LegacyServerBaseline::verify();
        $fresh = TestDatabase::mysql($test, seedPath: BASE_PATH . '/database/seed.sql');
        $expected = SchemaComparator::capture($fresh);

        $upgrade = TestDatabase::mysql(
            $test,
            LegacyServerBaseline::dumpPath(),
        );
        TestDatabase::applyMigrations($upgrade, '0.3.43_rbac_deny_default.sql');
        $upgrade->exec((string) file_get_contents(BASE_PATH . '/database/seed.sql'));
        TestDatabase::applyMigrations($upgrade, '0.3.43_rbac_deny_default.sql');
        $upgrade->exec((string) file_get_contents(BASE_PATH . '/database/seed.sql'));

        $differences = SchemaComparator::differences(SchemaComparator::capture($upgrade), $expected);
        $test->assertSame([], $differences, 'MySQL fresh/0.3.42-upgrade semantic schema drift');
        $test->assertSame(3, (int) $upgrade->query('SELECT COUNT(*) FROM plans')->fetchColumn());
        $test->assertSame(3, (int) $upgrade->query('SELECT COUNT(*) FROM subscription_template_sets')->fetchColumn());
        $test->assertSame('299.00', (string) $upgrade->query("SELECT price_rub FROM plans WHERE code='start'")->fetchColumn());
    });

    $suite->test('DB-MYSQL and SQLite money default null timestamp uniqueness and case semantics are explicit', static function (TestContext $test): void {
        $mysql = TestDatabase::mysql($test);
        $mysql->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (810001,'money','Money')");
        $mysql->exec("INSERT INTO plans (code,name,duration_days,price_rub,device_limit,traffic_gb,is_active) VALUES ('CaseMoney','Money',30,100,1,0,1)");
        $mysql->exec("INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key) VALUES ('money-order',1,1,'yookassa',0.123456789,'RUB','pending','money-key')");
        $mysqlAmount = $mysql->query("SELECT amount FROM orders WHERE public_id='money-order'")->fetchColumn();
        $mysqlCreated = (string) $mysql->query("SELECT created_at FROM orders WHERE public_id='money-order'")->fetchColumn();
        $test->assertSame('0.12345679', (string) $mysqlAmount, 'MySQL DECIMAL(20,8) rounding changed');
        $test->assertTrue(is_string($mysqlAmount), 'PDO MySQL DECIMAL must remain a decimal string');
        $test->assertTrue(preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $mysqlCreated) === 1);
        $duplicateCase = $test->expectException(
            PDOException::class,
            static fn () => $mysql->exec("INSERT INTO plans (code,name,duration_days,device_limit,traffic_gb,is_active) VALUES ('casemoney','Duplicate case',30,1,0,1)"),
        );
        $test->assertSame('23000', (string) $duplicateCase->getCode(), 'MySQL utf8mb4_unicode_ci uniqueness is not case-insensitive');

        $sqlite = TestDatabase::sqlite($test);
        $sqlite->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (810001,'money','Money')");
        $sqlite->exec("INSERT INTO plans (code,name,duration_days,price_rub,device_limit,traffic_gb,is_active) VALUES ('CaseMoney','Money',30,100,1,0,1),('casemoney','Duplicate case',30,100,1,0,1)");
        $sqlite->exec("INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key) VALUES ('money-order',1,1,'yookassa',0.123456789,'RUB','pending','money-key')");
        $test->assertSame('real', (string) $sqlite->query("SELECT typeof(amount) FROM orders WHERE public_id='money-order'")->fetchColumn());
        $test->assertSame('integer', (string) $sqlite->query("SELECT typeof(price_rub) FROM plans WHERE code='CaseMoney'")->fetchColumn());
        $test->assertSame(2, (int) $sqlite->query("SELECT COUNT(*) FROM plans WHERE lower(code)='casemoney'")->fetchColumn());
        $sqliteContract = SchemaComparator::capture($sqlite);
        $test->assertSame('NUMERIC', $sqliteContract['orders']['columns']['amount']['affinity']);
        $test->assertFalse($sqliteContract['orders']['columns']['amount']['nullable']);
        $test->assertSame('CURRENT_TIMESTAMP', $sqliteContract['orders']['columns']['created_at']['default']);
    });

    $suite->test('T09-MYSQL duplicate webhook and stale lease have one provider effect and fenced finalizer', static function (TestContext $test) use ($runWorkers): void {
        $pdo = TestDatabase::mysql($test);
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (820001,'catalog','Catalog')");
        $pdo->exec("INSERT INTO catalog_products (code,name,item_type,price_rub,is_active) VALUES ('catalog-concurrent','Catalog concurrent','service',500,1)");
        $pdo->exec("INSERT INTO catalog_orders (public_id,user_id,product_code,provider,amount,currency,status,external_id,idempotency_key) VALUES ('catalog-concurrent-order',1,'catalog-concurrent','yookassa',500,'RUB','pending','catalog-concurrent-ext','mysql-webhook-key')");
        $race = $runWorkers($test, 'webhook');
        $test->assertSame(1, count(array_filter($race['calls'], static fn (string $line): bool => str_starts_with($line, 'provider:'))));
        $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM tickets WHERE source_catalog_order_id='catalog-concurrent-order'")->fetchColumn());
        $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM webhook_events WHERE state='FINALIZED'")->fetchColumn());

        Config::set('webhooks.lease_seconds', 10);
        $now = strtotime('2026-08-28 10:00:00');
        $firstService = new WebhookEventService(static fn (): int => $now, static fn (): string => 'mysql-lease-a');
        $first = $firstService->receiveAndClaim('fixture', 'stale-lease', ['event' => 1]);
        $firstService->markVerified($first, ['verified' => true], 'succeeded', 'rev-1');
        $firstService->markProcessing($first);
        $test->expectException(
            WebhookLeaseBusy::class,
            static fn () => $firstService->receiveAndClaim('fixture', 'stale-lease', ['event' => 1]),
        );
        $now += 11;
        $secondService = new WebhookEventService(static fn (): int => $now, static fn (): string => 'mysql-lease-b');
        $second = $secondService->receiveAndClaim('fixture', 'stale-lease', ['event' => 1]);
        $test->expectException(RuntimeException::class, static fn () => $firstService->finalize($first), 'потерянный переход');
        $secondService->finalize($second);
        $row = $pdo->query("SELECT state,attempts,lease_token FROM webhook_events WHERE event_key='stale-lease'")->fetch(PDO::FETCH_ASSOC);
        $test->assertSame('FINALIZED', (string) $row['state']);
        $test->assertSame(2, (int) $row['attempts']);
        $test->assertSame(null, $row['lease_token']);
    });

    $suite->test('T10-MYSQL parallel provision uses one row lease and one remote effect', static function (TestContext $test) use ($runWorkers, $seedProvisioning): void {
        $pdo = TestDatabase::mysql($test);
        $seedProvisioning($pdo, 'parallel-provision');
        $race = $runWorkers($test, 'provisioning');
        $access = $pdo->query('SELECT desired_version,applied_version,reconciliation_state,attempt,desired_payload FROM vpn_accesses')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame(
            1,
            count(array_filter($race['calls'], static fn (string $line): bool => str_starts_with($line, 'provision:'))),
            'Parallel provision call log: ' . json_encode($race['calls'], JSON_THROW_ON_ERROR)
                . '; access=' . json_encode($access, JSON_THROW_ON_ERROR),
        );
        $test->assertSame(
            1,
            count(array_filter($race['calls'], static fn (string $line): bool => $line === 'notification:ready')),
            'Parallel provision notification log: ' . json_encode($race['calls'], JSON_THROW_ON_ERROR),
        );
        $test->assertSame((int) $access['desired_version'], (int) $access['applied_version']);
        $test->assertSame(ProvisioningService::RECONCILIATION_ACTIVE, (string) $access['reconciliation_state']);
        $test->assertSame(1, (int) $access['attempt']);
    });

    $suite->test('BCAST-01-MYSQL two workers own one delivery sequentially and call Telegram once', static function (TestContext $test) use ($runWorkers): void {
        $pdo = TestDatabase::mysql($test);
        $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('broadcast-owner','fixture','Broadcast owner','owner',1)");
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (830001,'broadcast_user','Broadcast')");
        $pdo->exec("INSERT INTO broadcasts (admin_id,title,message,audience,status,total_count,scheduled_at) VALUES (1,'BCAST-01','Synthetic MySQL delivery','all','queued',1,CURRENT_TIMESTAMP)");
        $pdo->exec('INSERT INTO broadcast_deliveries (broadcast_id,user_id) VALUES (1,1)');
        $race = $runWorkers($test, 'broadcast', 'normal');
        $test->assertSame(1, count($race['calls']), 'MySQL workers both reached fake Telegram: ' . json_encode($race['calls'], JSON_THROW_ON_ERROR));
        $delivery = $pdo->query('SELECT delivery_state,attempt_count,lease_token,lease_until,sent_at FROM broadcast_deliveries WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame('SENT', (string) $delivery['delivery_state']);
        $test->assertSame(1, (int) $delivery['attempt_count']);
        $test->assertSame(null, $delivery['lease_token']);
        $test->assertSame(null, $delivery['lease_until']);
        $test->assertTrue((string) $delivery['sent_at'] !== '');
    });

    $suite->test('T10-MYSQL lease takeover and stale worker fencing preserve the newer desired state', static function (TestContext $test) use ($seedProvisioning): void {
        $pdo = TestDatabase::mysql($test);
        $fixture = $seedProvisioning($pdo, 'lease-takeover');
        $now = strtotime('2026-08-28 10:00:00');
        $node = new StatefulFakeThreeXUi();
        $telegram = (new FakeTelegram())->reply('sendMessage', ['message_id' => 9101]);
        $crashed = false;
        $worker = new ProvisioningService(
            telegram: $telegram->api,
            clientFactory: static fn (array $target): StatefulFakeThreeXUi => $node,
            clock: static function () use (&$now): int { return $now; },
            afterRemoteEffect: static function () use (&$crashed): void {
                if (!$crashed) {
                    $crashed = true;
                    throw new RuntimeException('Synthetic MySQL stale worker crash');
                }
            },
        );
        $test->expectException(RuntimeException::class, static fn () => $worker->provisionOrder($fixture['orderId']), 'stale worker crash');
        $leased = $pdo->query('SELECT * FROM vpn_accesses')->fetch(PDO::FETCH_ASSOC);
        $test->assertTrue((string) $leased['lease_token'] !== '');
        $test->assertSame(0, $worker->reconcilePending()['processed'], 'Active MySQL lease was taken over early');
        $now += 121;
        $healthy = new ProvisioningService(
            telegram: $telegram->api,
            clientFactory: static fn (array $target): StatefulFakeThreeXUi => $node,
            clock: static function () use (&$now): int { return $now; },
        );
        $test->assertSame(1, $healthy->reconcilePending()['applied']);
        $test->assertSame(1, $node->effectCount('provision'), 'Lease takeover duplicated the remote provision effect');

        $pdo->prepare(
            'UPDATE subscriptions SET status="expired",revocation_pending_at=? WHERE id=?'
        )->execute([date('Y-m-d H:i:s', $now), (int) $leased['subscription_id']]);
        $pdo->prepare(
            'UPDATE vpn_accesses SET desired_state="revoked",desired_version=desired_version+1,
             reconciliation_state="revocation_pending",next_attempt_at=? WHERE id=?'
        )->execute([date('Y-m-d H:i:s', $now), (int) $leased['id']]);
        $mutated = false;
        $stale = new ProvisioningService(
            telegram: $telegram->api,
            clientFactory: static fn (array $target): StatefulFakeThreeXUi => $node,
            clock: static function () use (&$now): int { return $now; },
            afterRemoteEffect: static function (array $lease) use (&$mutated, $pdo): void {
                if (!$mutated) {
                    $mutated = true;
                    $pdo->prepare('UPDATE vpn_accesses SET desired_version=desired_version+1 WHERE id=?')->execute([(int) $lease['access_id']]);
                }
            },
        );
        $stale->reconcileAccess((int) $leased['id'], true);
        $afterStale = $pdo->query('SELECT desired_version,applied_version FROM vpn_accesses')->fetch(PDO::FETCH_ASSOC);
        $test->assertTrue((int) $afterStale['desired_version'] > (int) $afterStale['applied_version']);
    });

    $suite->test('T10-MYSQL revoke retry and parallel revoke converge with one remote effect', static function (TestContext $test) use ($runWorkers, $seedProvisioning): void {
        $pdo = TestDatabase::mysql($test);
        $fixture = $seedProvisioning($pdo, 'revoke-retry');
        $now = strtotime('2026-08-28 11:00:00');
        $node = new StatefulFakeThreeXUi();
        $telegram = (new FakeTelegram())->reply('sendMessage', ['message_id' => 9102]);
        $service = new ProvisioningService(
            telegram: $telegram->api,
            clientFactory: static fn (array $target): StatefulFakeThreeXUi => $node,
            clock: static function () use (&$now): int { return $now; },
        );
        $service->provisionOrder($fixture['orderId']);
        $node->setAvailable(false);
        $test->expectException(RuntimeException::class, static fn () => $service->requestRevocation(1), 'unavailable');
        $test->assertSame('expired', (string) $pdo->query('SELECT status FROM subscriptions')->fetchColumn());
        $node->setAvailable(true);
        $now += 3;
        $test->assertSame(1, $service->reconcilePending()['applied']);
        $test->assertSame(1, $node->effectCount('disable'));

        $second = $seedProvisioning($pdo, 'parallel-revoke');
        $plain = new ProvisioningService(
            (new FakeTelegram())->reply('sendMessage', ['message_id' => 9103])->api,
            static fn (array $target): FakeThreeXUi => new FakeThreeXUi(),
        );
        $plain->provisionOrder($second['orderId']);
        $subscriptionId = (int) $pdo->query('SELECT MAX(id) FROM subscriptions')->fetchColumn();
        $accessId = (int) $pdo->query('SELECT MAX(id) FROM vpn_accesses')->fetchColumn();
        $pdo->prepare('UPDATE subscriptions SET status="expired",revocation_pending_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$subscriptionId]);
        $pdo->prepare(
            'UPDATE vpn_accesses SET desired_state="revoked",desired_version=applied_version+1,
             reconciliation_state="revocation_pending",next_attempt_at=CURRENT_TIMESTAMP,lease_token=NULL,lease_until=NULL WHERE id=?'
        )->execute([$accessId]);
        $race = $runWorkers($test, 'revoke');
        $test->assertSame(1, count(array_filter($race['calls'], static fn (string $line): bool => str_starts_with($line, 'disable:'))));
        $test->assertSame(ProvisioningService::RECONCILIATION_REVOKED, (string) $pdo->query('SELECT reconciliation_state FROM vpn_accesses WHERE id=' . $accessId)->fetchColumn());
    });

    $suite->test('T15-MYSQL simultaneous close reply and retryable outbox are atomic', static function (TestContext $test) use ($runWorkers): void {
        $pdo = TestDatabase::mysql($test);
        $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('owner','fixture','Owner','owner',1)");
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (840001,'ticket','Ticket')");
        $pdo->exec("INSERT INTO tickets (public_id,user_id,subject,status,last_message_at) VALUES ('T-MYSQL',1,'Fixture','waiting_support','2026-08-28 10:00:00')");
        $race = $runWorkers($test, 'ticket');
        $test->assertSame(1, count(array_filter($race['calls'], static fn (string $line): bool => str_starts_with($line, 'won:'))));
        $test->assertSame(1, count(array_filter($race['calls'], static fn (string $line): bool => str_starts_with($line, 'conflict:'))));
        $ticket = $pdo->query('SELECT status,version FROM tickets WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame(1, (int) $ticket['version']);
        $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM ticket_messages')->fetchColumn(), 'Losing ticket transition wrote a side effect');

        // Close/reply legitimately enqueues its own effects. The following
        // assertions exercise a separate retry/deduplication outbox contract.
        $pdo->exec('DELETE FROM ticket_notification_outbox');
        $messageId = (int) $pdo->query('SELECT id FROM ticket_messages LIMIT 1')->fetchColumn();
        $fake = new FakeTelegram();
        $fake->transport
            ->enqueueJson('/sendMessage', ['ok' => false, 'description' => 'synthetic mysql failure'], 500)
            ->enqueueJson('/sendMessage', ['ok' => true, 'result' => ['message_id' => 9201]], 200);
        $outbox = new TicketNotificationOutbox($fake->api, new BotTextService());
        Database::transaction(static function (PDO $transaction) use ($outbox, $messageId): void {
            $outbox->enqueue($transaction, 1, $messageId, TicketNotificationOutbox::USER_MESSAGE, 'mysql-message:1:user');
            $outbox->enqueue($transaction, 1, $messageId, TicketNotificationOutbox::USER_MESSAGE, 'mysql-message:1:user');
        });
        $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM ticket_notification_outbox')->fetchColumn());
        $test->assertSame(['processed' => 0, 'failed' => 1], $outbox->run());
        $pdo->exec("UPDATE ticket_notification_outbox SET available_at='2000-01-01 00:00:00'");
        $test->assertSame(['processed' => 1, 'failed' => 0], $outbox->run());
        $row = $pdo->query('SELECT status,attempts,lease_token,last_error FROM ticket_notification_outbox')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame('done', (string) $row['status']);
        $test->assertSame(2, (int) $row['attempts']);
        $test->assertSame(null, $row['lease_token']);
        $test->assertSame(null, $row['last_error']);
    });

    $suite->test('T20-MYSQL duplicate recurring cron makes one charge and one entitlement delta', static function (TestContext $test): void {
        $pdo = TestDatabase::mysql($test);
        $now = strtotime('2026-08-28 10:00:00');
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name,receipt_email) VALUES (850001,'recurring','Recurring','recurring@example.test')");
        $pdo->exec("INSERT INTO plans (code,name,duration_days,price_rub,device_limit,traffic_gb,is_active) VALUES ('recurring','Recurring',30,100,2,100,1)");
        $pdo->exec("INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,paid_at) VALUES ('recurring-source',1,1,'yookassa',100,'RUB','paid','recurring-source-key','2026-08-27 10:00:00')");
        $pdo->exec("INSERT INTO subscriptions (user_id,plan_id,source_order_id,status,subscription_token,device_limit,traffic_gb,starts_at,expires_at,provisioned_at) VALUES (1,1,1,'active','recurring-token',2,100,'2026-07-28 10:00:00','2026-08-28 10:00:00','2026-07-28 10:00:00')");
        $mandateId = '00000000-0000-4000-8000-000000008501';
        $policyId = '00000000-0000-4000-8000-000000008502';
        $pdo->prepare(
            'INSERT INTO recurring_mandates
             (id,user_id,provider,provider_payment_method_ref,status,consent_version,consented_at,setup_idempotency_key,provider_state,created_at,updated_at)
             VALUES (?,1,"yookassa","pm-mysql","ACTIVE","t20-consent-v1",?,"setup-mysql","active",?,?)'
        )->execute([$mandateId, date('Y-m-d H:i:s', $now - 60), date('Y-m-d H:i:s', $now - 60), date('Y-m-d H:i:s', $now - 60)]);
        $pdo->prepare(
            'INSERT INTO subscription_renewal_policies
             (id,subscription_id,mandate_id,enabled,next_attempt_at,renewal_period_days,grace_period_days,grace_until,amount,currency,revision,created_at,updated_at)
             VALUES (?,1,?,1,?,30,3,?,100,"RUB",1,?,?)'
        )->execute([$policyId, $mandateId, date('Y-m-d H:i:s', $now), date('Y-m-d H:i:s', $now + 259200), date('Y-m-d H:i:s', $now - 60), date('Y-m-d H:i:s', $now - 60)]);

        $directory = $test->tempDir('vpn-mysql-recurring');
        $barrier = $directory . '/barrier.log';
        $calls = $directory . '/calls.log';
        $commands = [];
        foreach (['worker-a', 'worker-b'] as $worker) {
            $commands[] = [PHP_BINARY, BASE_PATH . '/tests/Probes/recurring-cron-worker.php', '-', $barrier, $calls, $worker, (string) $now];
        }
        foreach (Process::runConcurrent($commands, 40) as $result) {
            $test->assertSame(0, $result['exit_code'], 'MySQL recurring worker failed: ' . trim($result['stdout'] . ' ' . $result['stderr']));
            $test->assertContains('OK recurring-cron', $result['stdout']);
        }
        $providerCalls = is_file($calls) ? (file($calls, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
        $test->assertSame(1, count($providerCalls), 'Duplicate MySQL cron reached the provider more than once');
        $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM renewal_attempts')->fetchColumn());
        $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM economic_actions')->fetchColumn());
        $test->assertSame(RecurringBillingService::SUCCEEDED, (string) $pdo->query('SELECT state FROM renewal_attempts')->fetchColumn());
    });

    $suite->test('T12-MYSQL duplicate Telegram update gives one process the lease and one business effect', static function (TestContext $test) use ($runWorkers): void {
        $pdo = TestDatabase::mysql($test);
        $pdo->exec('CREATE TABLE t12_effects (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,worker_id VARCHAR(32) NOT NULL,update_id BIGINT NOT NULL) ENGINE=InnoDB');
        $race = $runWorkers($test, 'telegram-duplicate');
        $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM t12_effects')->fetchColumn());
        $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM telegram_inbox WHERE processing_state='processed' AND attempts=1")->fetchColumn());
        $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM telegram_callback_actions WHERE processing_state='processed' AND attempts=1")->fetchColumn());
        $test->assertSame(1, count(array_filter(
            $race['results'],
            static fn (array $result): bool => str_contains($result['stdout'], ' processed'),
        )));
    });

    $suite->test('T13-MYSQL import claim allows one process to complete and fences the duplicate worker', static function (TestContext $test) use ($runWorkers): void {
        $pdo = TestDatabase::mysql($test);
        $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('owner','fixture','Owner','owner',1)");
        $pdo->exec("INSERT INTO plans (code,name,duration_days,device_limit,traffic_gb,is_active) VALUES ('t13-race','T13 race',30,2,50,1)");
        $directory = $test->tempDir('vpn-t13-mysql-import-race');
        $source = $directory . '/legacy.sqlite';
        $legacy = new PDO('sqlite:' . $source);
        $legacy->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $legacy->exec('CREATE TABLE users (telegram_id INTEGER PRIMARY KEY,username TEXT,real_username TEXT,email TEXT,user_tag TEXT,is_blocked INTEGER,created_at TEXT,online_at TEXT,subscription_end_date TEXT,is_active INTEGER,limit_ip INTEGER,total_bytes INTEGER,invited_by INTEGER,partner_balance_rub REAL,partner_ref_code TEXT,partner_percent_rub REAL)');
        $legacy->exec("INSERT INTO users (telegram_id,username,real_username,subscription_end_date,is_active,invited_by,partner_balance_rub) VALUES (930001,'first','First','2030-01-01',1,0,10),(930002,'second','Second','2030-01-01',1,0,20)");
        $legacy = null;
        Config::set('legacy_import', ['max_users' => 50, 'max_rows' => 50, 'max_cell_bytes' => 65536, 'max_total_bytes' => 1048576, 'time_budget_seconds' => 10, 'batch_rows' => 1, 'lease_seconds' => 60]);
        $record = (new LegacyImportService())->stageLocalFile(1, $source, 'legacy.sqlite');
        $race = $runWorkers($test, 'legacy-import', (string) $record['id']);
        $test->assertSame(1, count(array_filter(
            $race['results'],
            static fn (array $result): bool => str_contains($result['stdout'], ' completed '),
        )), 'Concurrent MySQL import had zero or multiple completing workers');
        $test->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());
        $test->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM legacy_import_users')->fetchColumn());
        $test->assertSame('30.00', (string) $pdo->query('SELECT COALESCE(SUM(balance_rub),0) FROM referral_profiles')->fetchColumn());
        $import = $pdo->query('SELECT status,attempts,lease_token,archive_path,database_path FROM legacy_imports')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame('completed', (string) $import['status']);
        $test->assertSame(1, (int) $import['attempts']);
        $test->assertSame(null, $import['lease_token']);
        $test->assertSame(null, $import['archive_path']);
        $test->assertSame(null, $import['database_path']);
    });

    $suite->test('JOBS-MYSQL stale lease and two workers claim exactly one job', static function (TestContext $test) use ($runWorkers): void {
        $pdo = TestDatabase::mysql($test);
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (860001,'jobs','Jobs')");
        $pdo->exec("INSERT INTO plans (code,name,duration_days,device_limit,traffic_gb,is_active) VALUES ('jobs','Jobs',30,2,100,1)");
        $pdo->exec("INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,paid_at) VALUES ('jobs-source',1,1,'yookassa',100,'RUB','paid','jobs-source-key',CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO subscriptions (user_id,plan_id,source_order_id,status,subscription_token,device_limit,traffic_gb,starts_at,expires_at) VALUES (1,1,1,'active','jobs-token',2,100,CURRENT_TIMESTAMP,'2030-01-01 00:00:00')");
        $payload = json_encode(['subscription_id' => 1, 'action' => 'device_limit', 'device_limit' => 5], JSON_THROW_ON_ERROR);
        $insert = $pdo->prepare('INSERT INTO jobs (type,payload,dedupe_key,status,available_at,locked_at) VALUES ("admin_subscription_action",?,?,"processing",CURRENT_TIMESTAMP,?)');
        $insert->execute([$payload, 'mysql-stale-job', '2000-01-01 00:00:00']);
        $insert->execute([$payload, 'mysql-active-job', date('Y-m-d H:i:s')]);
        $race = $runWorkers($test, 'job');
        $processedCounts = array_sum(array_map(static fn (array $result): int => str_contains($result['stdout'], 'processed=1') ? 1 : 0, $race['results']));
        $test->assertSame(1, $processedCounts, 'Two MySQL workers did not have exactly one successful claim');
        $stale = $pdo->query("SELECT status,attempts,locked_at FROM jobs WHERE dedupe_key='mysql-stale-job'")->fetch(PDO::FETCH_ASSOC);
        $active = $pdo->query("SELECT status,attempts FROM jobs WHERE dedupe_key='mysql-active-job'")->fetch(PDO::FETCH_ASSOC);
        $test->assertSame('done', (string) $stale['status']);
        $test->assertSame(1, (int) $stale['attempts']);
        $test->assertSame(null, $stale['locked_at']);
        $test->assertSame('processing', (string) $active['status'], 'Non-stale job lease was stolen');
        $test->assertSame(0, (int) $active['attempts']);
        $test->assertSame(5, (int) $pdo->query('SELECT device_limit FROM subscriptions WHERE id=1')->fetchColumn());
    });

    $suite->test('DB-MYSQL InnoDB row locks deadlock retry and affected-row CAS are proven', static function (TestContext $test) use ($runWorkers): void {
        $pdo = TestDatabase::mysql($test);
        $pdo->exec('CREATE TABLE mysql_deadlock_probe (id INT PRIMARY KEY,value_int INT NOT NULL) ENGINE=InnoDB');
        $pdo->exec('INSERT INTO mysql_deadlock_probe (id,value_int) VALUES (1,0),(2,0)');
        $race = $runWorkers($test, 'deadlock');
        $attempts = array_map(static fn (string $line): int => (int) substr($line, strrpos($line, ':') + 1), $race['calls']);
        $test->assertSame(2, count($attempts));
        $test->assertTrue(max($attempts) >= 2, 'The deterministic InnoDB deadlock did not exercise retry');
        $test->assertSame([2, 2], array_map('intval', $pdo->query('SELECT value_int FROM mysql_deadlock_probe ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)));
        $cas = $pdo->prepare('UPDATE mysql_deadlock_probe SET value_int=3 WHERE id=1 AND value_int=2');
        $cas->execute();
        $test->assertSame(1, $cas->rowCount(), 'Winning MySQL CAS affected-row count changed');
        $cas->execute();
        $test->assertSame(0, $cas->rowCount(), 'Losing MySQL CAS affected-row count changed');
        $pdo->exec('CREATE TABLE mysql_retry_exhaustion (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,status VARCHAR(32) NOT NULL,attempts INT NOT NULL,sql_state VARCHAR(8) NOT NULL,driver_code INT NOT NULL) ENGINE=InnoDB');
        $runWorkers($test, 'deadlock-exhaustion');
        $exhausted = $pdo->query('SELECT status,attempts,sql_state,driver_code FROM mysql_retry_exhaustion')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame('retry_exhausted', (string) $exhausted['status']);
        $test->assertSame(3, (int) $exhausted['attempts'], 'Bounded lock-wait retry did not stop after maxRetries + initial attempt');
        $test->assertTrue(in_array((string) $exhausted['sql_state'], ['40001', 'HY000'], true));
        $test->assertSame(1205, (int) $exhausted['driver_code']);
        $test->assertSame(2, (int) $pdo->query('SELECT value_int FROM mysql_deadlock_probe WHERE id=2')->fetchColumn(), 'Rolled-back retry attempts duplicated the business effect');
        $test->assertSame('REPEATABLE-READ', TestDatabase::mysqlTransactionIsolation($pdo));
    });
};
