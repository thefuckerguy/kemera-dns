<?php

declare(strict_types=1);

use Vpn\Cabinet\Payment\EconomicActionReconciler;
use Vpn\Cabinet\Payment\EconomicActionService;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Domain\BroadcastService;
use Vpn\Cabinet\Import\LegacyImportService;
use Vpn\Cabinet\Tests\Fakes\FakeTelegram;
use Vpn\Cabinet\Tests\Fakes\FakeThreeXUi;
use Vpn\Cabinet\Tests\Framework\TestContext;
use Vpn\Cabinet\Tests\Framework\TestSuite;
use Vpn\Cabinet\Tests\Support\Process;
use Vpn\Cabinet\Tests\Support\RevokeConcurrencyContract;
use Vpn\Cabinet\Tests\Support\TestDatabase;
use Vpn\Cabinet\Vpn\ProvisioningService;
use Vpn\Cabinet\Vpn\SubscriptionAdminService;
use Vpn\Cabinet\Vpn\Subscription\SubscriptionTemplateService;

return static function (TestSuite $suite): void {
    RevokeConcurrencyContract::register(
        $suite,
        'sqlite',
        static fn (TestContext $test): PDO => TestDatabase::sqlite($test),
    );

    $seedBroadcast = static function (TestContext $test): array {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('broadcast-owner','fixture','Broadcast owner','owner',1)");
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (970001,'broadcast_user','Broadcast')");
        $pdo->exec("INSERT INTO broadcasts (admin_id,title,message,audience,status,total_count,scheduled_at) VALUES (1,'BCAST-01','Synthetic delivery','all','queued',1,CURRENT_TIMESTAMP)");
        $pdo->exec('INSERT INTO broadcast_deliveries (broadcast_id,user_id) VALUES (1,1)');
        $path = (string) $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'];
        return ['pdo' => $pdo, 'path' => $path];
    };

    $runBroadcastPair = static function (TestContext $test, array $fixture, string $mode): array {
        $directory = $test->tempDir('vpn-broadcast-' . $mode);
        $barrier = $directory . '/barrier.log';
        $calls = $directory . '/calls.log';
        $commands = [];
        foreach (['worker-a', 'worker-b'] as $worker) {
            $commands[] = [
                PHP_BINARY,
                BASE_PATH . '/tests/Probes/concurrency-worker.php',
                'broadcast',
                $fixture['path'],
                $barrier,
                $calls,
                $worker,
                $mode,
            ];
        }
        $results = Process::runConcurrent($commands, 30);
        foreach ($results as $result) {
            $test->assertSame(0, $result['exit_code'], 'Broadcast worker failed: ' . trim($result['stdout'] . ' ' . $result['stderr']));
            $test->assertContains('OK broadcast ' . $mode, $result['stdout']);
        }
        return is_file($calls) ? (file($calls, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
    };

    $suite->test('BCAST-01 two workers atomically claim one delivery and make one Telegram call', static function (TestContext $test) use ($seedBroadcast, $runBroadcastPair): void {
        $fixture = $seedBroadcast($test);
        $calls = $runBroadcastPair($test, $fixture, 'normal');
        $test->assertSame(1, count($calls), 'Two workers reached fake Telegram for one delivery: ' . json_encode($calls, JSON_THROW_ON_ERROR));
        $delivery = $fixture['pdo']->query('SELECT * FROM broadcast_deliveries WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame(BroadcastService::DELIVERY_SENT, (string) $delivery['delivery_state']);
        $test->assertSame(1, (int) $delivery['attempt_count'], 'A losing worker acquired delivery rights');
        $test->assertSame(1, (int) $delivery['attempts']);
        $test->assertSame(null, $delivery['lease_token']);
        $test->assertSame(null, $delivery['lease_until']);
        $test->assertTrue((string) $delivery['processing_started_at'] !== '');
        $test->assertTrue((string) $delivery['sent_at'] !== '');
    });

    $suite->test('BCAST-01 hung owner loses an expired lease before send and the reclaimer alone calls Telegram', static function (TestContext $test) use ($seedBroadcast, $runBroadcastPair): void {
        $fixture = $seedBroadcast($test);
        $calls = $runBroadcastPair($test, $fixture, 'stale-handoff');
        $test->assertSame(['telegram:worker-b'], $calls);
        $delivery = $fixture['pdo']->query('SELECT delivery_state,attempt_count,lease_token,sent_at FROM broadcast_deliveries WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame(BroadcastService::DELIVERY_SENT, (string) $delivery['delivery_state']);
        $test->assertSame(2, (int) $delivery['attempt_count']);
        $test->assertSame(null, $delivery['lease_token']);
        $test->assertTrue((string) $delivery['sent_at'] !== '');
    });

    $suite->test('BCAST-01 expired PROCESSING delivery is reclaimable and owner-fenced finalization succeeds', static function (TestContext $test) use ($seedBroadcast): void {
        $fixture = $seedBroadcast($test);
        $fixture['pdo']->prepare(
            'UPDATE broadcast_deliveries SET delivery_state="PROCESSING",attempt_count=1,attempts=1,lease_token="dead-worker",lease_until=?,processing_started_at=? WHERE id=1'
        )->execute([Database::after('-1 minute'), Database::after('-2 minutes')]);
        $fake = (new FakeTelegram())->reply('sendMessage', ['message_id' => 8802]);
        (new BroadcastService($fake->api))->processBatch(1, 25);
        $delivery = $fixture['pdo']->query('SELECT delivery_state,attempt_count,telegram_message_id,lease_token FROM broadcast_deliveries WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame(BroadcastService::DELIVERY_SENT, (string) $delivery['delivery_state']);
        $test->assertSame(2, (int) $delivery['attempt_count']);
        $test->assertSame(8802, (int) $delivery['telegram_message_id']);
        $test->assertSame(null, $delivery['lease_token']);
        $test->assertSame(1, count($fake->transport->calls()));
    });

    $suite->test('BCAST-01 timeout before remote acceptance becomes retryable and retry sends once', static function (TestContext $test) use ($seedBroadcast): void {
        $fixture = $seedBroadcast($test);
        $remoteAccepted = 0;
        $fake = new FakeTelegram();
        $fake->transport
            ->enqueue('/sendMessage', static function (): array {
                throw new RuntimeException('Synthetic timeout before Telegram accepted the request');
            })
            ->enqueue('/sendMessage', static function () use (&$remoteAccepted): array {
                $remoteAccepted++;
                return [
                    'status' => 200,
                    'headers' => [],
                    'body' => '{"ok":true,"result":{"message_id":8803}}',
                    'json' => ['ok' => true, 'result' => ['message_id' => 8803]],
                ];
            });
        $service = new BroadcastService($fake->api);
        $service->processBatch(1, 25);
        $failed = $fixture['pdo']->query('SELECT delivery_state,attempt_count,lease_token,last_error FROM broadcast_deliveries WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame(BroadcastService::DELIVERY_RETRYABLE_FAILED, (string) $failed['delivery_state']);
        $test->assertSame(1, (int) $failed['attempt_count']);
        $test->assertSame(null, $failed['lease_token']);
        $test->assertContains('timeout', (string) $failed['last_error']);
        $test->assertSame(0, $remoteAccepted);

        $service->processBatch(1, 25);
        $sent = $fixture['pdo']->query('SELECT delivery_state,attempt_count,last_error FROM broadcast_deliveries WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame(BroadcastService::DELIVERY_SENT, (string) $sent['delivery_state']);
        $test->assertSame(2, (int) $sent['attempt_count']);
        $test->assertSame(null, $sent['last_error']);
        $test->assertSame(1, $remoteAccepted);

        // Even if another job invokes the service, SENT is not a candidate.
        $fixture['pdo']->exec('UPDATE broadcasts SET status="sending" WHERE id=1');
        $service->processBatch(1, 25);
        $test->assertSame(2, count($fake->transport->calls()));
        $test->assertSame(2, (int) $fixture['pdo']->query('SELECT attempt_count FROM broadcast_deliveries WHERE id=1')->fetchColumn());
    });

    $suite->test('BCAST-01 timeout after fake remote acceptance exposes the documented at-least-once retry boundary', static function (TestContext $test) use ($seedBroadcast): void {
        $fixture = $seedBroadcast($test);
        $remoteAccepted = 0;
        $fake = new FakeTelegram();
        $fake->transport
            ->enqueue('/sendMessage', static function () use (&$remoteAccepted): array {
                $remoteAccepted++;
                throw new RuntimeException('Synthetic timeout after Telegram accepted the request');
            })
            ->enqueue('/sendMessage', static function () use (&$remoteAccepted): array {
                $remoteAccepted++;
                return [
                    'status' => 200,
                    'headers' => [],
                    'body' => '{"ok":true,"result":{"message_id":8804}}',
                    'json' => ['ok' => true, 'result' => ['message_id' => 8804]],
                ];
            });
        $service = new BroadcastService($fake->api);
        $service->processBatch(1, 25);
        $test->assertSame(BroadcastService::DELIVERY_RETRYABLE_FAILED, (string) $fixture['pdo']->query('SELECT delivery_state FROM broadcast_deliveries WHERE id=1')->fetchColumn());
        $test->assertSame(1, $remoteAccepted);
        $service->processBatch(1, 25);
        $test->assertSame(BroadcastService::DELIVERY_SENT, (string) $fixture['pdo']->query('SELECT delivery_state FROM broadcast_deliveries WHERE id=1')->fetchColumn());
        $test->assertSame(2, $remoteAccepted, 'Ambiguous Bot API timeout did not exercise at-least-once duplicate boundary');
    });

    $suite->test('BCAST-01 worker crash after accepted send leaves lease evidence and stale recovery is fenced', static function (TestContext $test) use ($seedBroadcast): void {
        $fixture = $seedBroadcast($test);
        $directory = $test->tempDir('vpn-broadcast-crash');
        $barrier = $directory . '/barrier.log';
        $calls = $directory . '/calls.log';
        $crash = Process::run([
            PHP_BINARY,
            BASE_PATH . '/tests/Probes/concurrency-worker.php',
            'broadcast',
            $fixture['path'],
            $barrier,
            $calls,
            'worker-a',
            'crash-after-send',
        ]);
        $test->assertSame(70, $crash['exit_code'], 'Synthetic worker did not crash after fake remote success');
        $processing = $fixture['pdo']->query('SELECT delivery_state,attempt_count,lease_token,lease_until,sent_at FROM broadcast_deliveries WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame(BroadcastService::DELIVERY_PROCESSING, (string) $processing['delivery_state']);
        $test->assertSame(1, (int) $processing['attempt_count']);
        $test->assertTrue((string) $processing['lease_token'] !== '');
        $test->assertTrue((string) $processing['lease_until'] !== '');
        $test->assertSame(null, $processing['sent_at']);

        $fixture['pdo']->prepare('UPDATE broadcast_deliveries SET lease_until=? WHERE id=1')->execute([Database::after('-1 second')]);
        $recovery = Process::run([
            PHP_BINARY,
            BASE_PATH . '/tests/Probes/concurrency-worker.php',
            'broadcast',
            $fixture['path'],
            $barrier,
            $calls,
            'worker-b',
            'recover',
        ]);
        $test->assertSame(0, $recovery['exit_code'], trim($recovery['stdout'] . ' ' . $recovery['stderr']));
        $accepted = is_file($calls) ? (file($calls, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
        $test->assertSame(2, count($accepted), 'Crash recovery did not expose the two accepted at-least-once attempts');
        $delivery = $fixture['pdo']->query('SELECT delivery_state,attempt_count,lease_token,sent_at FROM broadcast_deliveries WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame(BroadcastService::DELIVERY_SENT, (string) $delivery['delivery_state']);
        $test->assertSame(2, (int) $delivery['attempt_count']);
        $test->assertSame(null, $delivery['lease_token']);
        $test->assertTrue((string) $delivery['sent_at'] !== '');
    });

    $suite->test('BCAST-01 definitive Telegram 400 becomes FINAL_FAILED and is terminal', static function (TestContext $test) use ($seedBroadcast): void {
        $fixture = $seedBroadcast($test);
        $fake = new FakeTelegram();
        $fake->transport->enqueueJson('/sendMessage', ['ok' => false, 'description' => 'synthetic bad request'], 400);
        (new BroadcastService($fake->api))->processBatch(1, 25);
        $delivery = $fixture['pdo']->query('SELECT delivery_state,attempt_count,last_error,lease_token FROM broadcast_deliveries WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame(BroadcastService::DELIVERY_FINAL_FAILED, (string) $delivery['delivery_state']);
        $test->assertSame(1, (int) $delivery['attempt_count']);
        $test->assertContains('HTTP 400', (string) $delivery['last_error']);
        $test->assertSame(null, $delivery['lease_token']);
        $test->assertSame(1, (int) $fixture['pdo']->query('SELECT failed_count FROM broadcasts WHERE id=1')->fetchColumn());
    });

    $seedEntitlement = static function (TestContext $test): array {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (920001,'entitlement','Entitlement')");
        $pdo->exec("INSERT INTO plans (code,name,duration_days,device_limit,traffic_gb,is_active) VALUES ('entitlement','Entitlement',30,2,100,1)");
        $pdo->exec("INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,paid_at) VALUES ('source-order',1,1,'yookassa',100,'RUB','paid','00000000-0000-4000-8000-000000000010','2026-08-27 10:00:00')");
        $pdo->exec("INSERT INTO subscriptions (user_id,plan_id,source_order_id,status,subscription_token,device_limit,traffic_gb,starts_at,expires_at) VALUES (1,1,1,'active','entitlement-token',2,100,'2026-08-27 10:00:00','2030-01-01 10:00:00')");
        $path = (string) $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'];
        return ['pdo' => $pdo, 'path' => $path, 'subscription_id' => 1];
    };

    $runPair = static function (TestContext $test, array $fixture, array $first, array $second): void {
        $directory = $test->tempDir('vpn-economic-race');
        $barrier = $directory . '/barrier.log';
        $commands = [];
        foreach ([['worker-a', $first], ['worker-b', $second]] as [$worker, $action]) {
            $commands[] = [
                PHP_BINARY,
                BASE_PATH . '/tests/Probes/economic-action-worker.php',
                'sqlite',
                $fixture['path'],
                $barrier,
                $worker,
                $action['action_id'],
                $action['source_type'],
                $action['source_order_id'],
                (string) $fixture['subscription_id'],
                $action['delta_type'],
                (string) $action['delta_value'],
            ];
        }
        foreach (Process::runConcurrent($commands, 30) as $result) {
            $test->assertSame(0, $result['exit_code'], 'Economic action worker failed: ' . trim($result['stderr']));
            $test->assertContains('OK economic-action', $result['stdout']);
        }
    };

    $suite->test('T08-CONCURRENT-DEVICE two device actions preserve both paid deltas', static function (TestContext $test) use ($seedEntitlement, $runPair): void {
        $fixture = $seedEntitlement($test);
        $runPair($test, $fixture,
            ['action_id' => 'device_upgrade:device-a', 'source_type' => EconomicActionService::SOURCE_DEVICE_UPGRADE, 'source_order_id' => 'device-a', 'delta_type' => EconomicActionService::DELTA_DEVICE_LIMIT, 'delta_value' => 1],
            ['action_id' => 'device_upgrade:device-b', 'source_type' => EconomicActionService::SOURCE_DEVICE_UPGRADE, 'source_order_id' => 'device-b', 'delta_type' => EconomicActionService::DELTA_DEVICE_LIMIT, 'delta_value' => 1],
        );
        $test->assertSame(4, (int) $fixture['pdo']->query('SELECT device_limit FROM subscriptions WHERE id=1')->fetchColumn());
        $test->assertSame(2, (int) $fixture['pdo']->query('SELECT COUNT(*) FROM economic_actions WHERE status="applied"')->fetchColumn());
        $test->assertSame(2, (int) $fixture['pdo']->query('SELECT COUNT(*) FROM economic_action_outbox')->fetchColumn());
    });

    $suite->test('T08-CONCURRENT-TRAFFIC two traffic actions preserve both paid deltas', static function (TestContext $test) use ($seedEntitlement, $runPair): void {
        $fixture = $seedEntitlement($test);
        $runPair($test, $fixture,
            ['action_id' => 'traffic_addon:traffic-a', 'source_type' => EconomicActionService::SOURCE_TRAFFIC_ADDON, 'source_order_id' => 'traffic-a', 'delta_type' => EconomicActionService::DELTA_TRAFFIC_GB, 'delta_value' => 10],
            ['action_id' => 'traffic_addon:traffic-b', 'source_type' => EconomicActionService::SOURCE_TRAFFIC_ADDON, 'source_order_id' => 'traffic-b', 'delta_type' => EconomicActionService::DELTA_TRAFFIC_GB, 'delta_value' => 20],
        );
        $test->assertSame(130, (int) $fixture['pdo']->query('SELECT traffic_gb FROM subscriptions WHERE id=1')->fetchColumn());
        $test->assertSame(2, (int) $fixture['pdo']->query('SELECT entitlement_version FROM subscriptions WHERE id=1')->fetchColumn());
    });

    $suite->test('T08-CONCURRENT-DUPLICATE same action id has one local effect and one outbox row', static function (TestContext $test) use ($seedEntitlement, $runPair): void {
        $fixture = $seedEntitlement($test);
        $duplicate = ['action_id' => 'device_upgrade:duplicate', 'source_type' => EconomicActionService::SOURCE_DEVICE_UPGRADE, 'source_order_id' => 'duplicate', 'delta_type' => EconomicActionService::DELTA_DEVICE_LIMIT, 'delta_value' => 1];
        $runPair($test, $fixture, $duplicate, $duplicate);
        $test->assertSame(3, (int) $fixture['pdo']->query('SELECT device_limit FROM subscriptions WHERE id=1')->fetchColumn());
        $test->assertSame(1, (int) $fixture['pdo']->query('SELECT COUNT(*) FROM economic_actions')->fetchColumn());
        $test->assertSame(1, (int) $fixture['pdo']->query('SELECT COUNT(*) FROM economic_action_outbox')->fetchColumn());
    });

    $suite->test('T08-CONCURRENT-RENEWAL two renewals extend the locked current expiry twice', static function (TestContext $test) use ($seedEntitlement, $runPair): void {
        $fixture = $seedEntitlement($test);
        $runPair($test, $fixture,
            ['action_id' => 'subscription_renewal:renew-a', 'source_type' => EconomicActionService::SOURCE_RENEWAL, 'source_order_id' => 'renew-a', 'delta_type' => EconomicActionService::DELTA_EXPIRES_DAYS, 'delta_value' => 30],
            ['action_id' => 'subscription_renewal:renew-b', 'source_type' => EconomicActionService::SOURCE_RENEWAL, 'source_order_id' => 'renew-b', 'delta_type' => EconomicActionService::DELTA_EXPIRES_DAYS, 'delta_value' => 30],
        );
        $expiresAt = (string) $fixture['pdo']->query('SELECT expires_at FROM subscriptions WHERE id=1')->fetchColumn();
        $test->assertSame(strtotime('2030-03-02 10:00:00'), strtotime($expiresAt));
    });

    $suite->test('T08-CONCURRENT-RENEWAL-PROMO renewal and promo extension preserve both deltas', static function (TestContext $test) use ($seedEntitlement, $runPair): void {
        $fixture = $seedEntitlement($test);
        $runPair($test, $fixture,
            ['action_id' => 'subscription_renewal:renew-mixed', 'source_type' => EconomicActionService::SOURCE_RENEWAL, 'source_order_id' => 'renew-mixed', 'delta_type' => EconomicActionService::DELTA_EXPIRES_DAYS, 'delta_value' => 30],
            ['action_id' => 'promo:promo-mixed', 'source_type' => EconomicActionService::SOURCE_PROMO, 'source_order_id' => 'promo-mixed', 'delta_type' => EconomicActionService::DELTA_EXPIRES_DAYS, 'delta_value' => 5],
        );
        $expiresAt = (string) $fixture['pdo']->query('SELECT expires_at FROM subscriptions WHERE id=1')->fetchColumn();
        $test->assertSame(strtotime('2030-02-05 10:00:00'), strtotime($expiresAt));
    });

    $suite->test('T08-DUPLICATE-CRASH duplicate action and post-commit crash never reapply delta', static function (TestContext $test) use ($seedEntitlement): void {
        $fixture = $seedEntitlement($test);
        $crashing = new EconomicActionService(static function (): void {
            throw new RuntimeException('Synthetic crash after DB commit');
        });
        $actionId = 'traffic_addon:crash-action';
        $crashing->apply($actionId, EconomicActionService::SOURCE_TRAFFIC_ADDON, 'crash-action', 1, EconomicActionService::DELTA_TRAFFIC_GB, 10);
        $crashing->apply($actionId, EconomicActionService::SOURCE_TRAFFIC_ADDON, 'crash-action', 1, EconomicActionService::DELTA_TRAFFIC_GB, 10);
        $test->expectException(RuntimeException::class, static fn () => $crashing->apply('traffic_addon:invalid', EconomicActionService::SOURCE_TRAFFIC_ADDON, 'invalid', 1, EconomicActionService::DELTA_TRAFFIC_GB, 0), 'Invalid economic action delta');
        $test->expectException(RuntimeException::class, static fn () => $crashing->dispatchAction($actionId), 'Synthetic crash');
        $test->assertSame(110, (int) $fixture['pdo']->query('SELECT traffic_gb FROM subscriptions WHERE id=1')->fetchColumn());
        $test->assertSame(1, (int) $fixture['pdo']->query('SELECT COUNT(*) FROM economic_actions')->fetchColumn());
        $fixture['pdo']->exec('UPDATE economic_action_outbox SET available_at=CURRENT_TIMESTAMP');
        $remoteCalls = 0;
        $healthy = new EconomicActionService(static function () use (&$remoteCalls): void {
            $remoteCalls++;
        });
        $test->assertTrue($healthy->dispatchAction($actionId));
        $test->assertTrue($healthy->dispatchAction($actionId));
        $test->assertSame(1, $remoteCalls);
        $test->assertSame(110, (int) $fixture['pdo']->query('SELECT traffic_gb FROM subscriptions WHERE id=1')->fetchColumn());
    });

    $suite->test('T09-CONCURRENT-WEBHOOK simultaneous duplicate creates one catalog ticket and one provider call', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (920901,'catalog_concurrent','Catalog')");
        $pdo->exec("INSERT INTO catalog_products (code,name,item_type,price_rub,is_active) VALUES ('catalog-concurrent','Catalog concurrent','service',500,1)");
        $pdo->exec("INSERT INTO catalog_orders (public_id,user_id,product_code,provider,amount,currency,status,external_id,idempotency_key) VALUES ('catalog-concurrent-order',1,'catalog-concurrent','yookassa',500,'RUB','pending','catalog-concurrent-ext','00000000-0000-4000-8000-000000000901')");
        $databasePath = (string) $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'];
        $directory = $test->tempDir('vpn-webhook-race');
        $barrier = $directory . '/barrier.log';
        $calls = $directory . '/calls.log';
        $commands = [];
        foreach (['worker-a', 'worker-b'] as $worker) {
            $commands[] = [PHP_BINARY, BASE_PATH . '/tests/Probes/concurrency-worker.php', 'webhook', $databasePath, $barrier, $calls, $worker];
        }
        foreach (Process::runConcurrent($commands, 30) as $result) {
            $test->assertSame(0, $result['exit_code'], 'Webhook worker failed: ' . trim($result['stderr']));
            $test->assertContains('OK webhook', $result['stdout']);
        }
        $effects = is_file($calls) ? (file($calls, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
        $test->assertSame(1, count($effects), 'Duplicate webhook exceeded provider-call budget across the active lease');
        $test->assertSame('paid', (string) $pdo->query("SELECT status FROM catalog_orders WHERE public_id='catalog-concurrent-order'")->fetchColumn());
        $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM tickets WHERE source_catalog_order_id='catalog-concurrent-order'")->fetchColumn());
        $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM ticket_messages')->fetchColumn());
        $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM webhook_events WHERE state='FINALIZED'")->fetchColumn());
    });

    $suite->test('T08-RECONCILIATION paid pointer with pending action is repaired once', static function (TestContext $test) use ($seedEntitlement): void {
        $fixture = $seedEntitlement($test);
        $fixture['pdo']->exec("INSERT INTO economic_actions (action_id,source_type,source_order_id,subscription_id,delta_type,delta_value,status) VALUES ('device_upgrade:reconcile','device_upgrade','reconcile',1,'device_limit',1,'pending')");
        $fixture['pdo']->exec("INSERT INTO device_upgrade_orders (public_id,user_id,subscription_id,provider,quantity,target_limit,amount,currency,status,idempotency_key,economic_action_id,paid_at) VALUES ('reconcile',1,1,'yookassa',1,3,100,'RUB','paid','00000000-0000-4000-8000-000000000099','device_upgrade:reconcile','2026-08-27 12:00:00')");
        $reconciler = new EconomicActionReconciler(new EconomicActionService(static function (): void {
        }));
        $test->assertSame(1, $reconciler->paidWithoutEntitlementCount());
        $result = $reconciler->run();
        $test->assertSame(1, $result['pending_applied']);
        $test->assertSame(0, $result['paid_without_entitlement']);
        $test->assertSame(3, (int) $fixture['pdo']->query('SELECT device_limit FROM subscriptions WHERE id=1')->fetchColumn());
        $reconciler->run();
        $test->assertSame(3, (int) $fixture['pdo']->query('SELECT device_limit FROM subscriptions WHERE id=1')->fetchColumn());
    });

    $suite->test('T10-CONCURRENT-PROVISIONING two executors produce one stable remote effect and notification', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (930001,'provision','Provision')");
        $pdo->exec("INSERT INTO plans (code,name,duration_days,device_limit,traffic_gb,is_active) VALUES ('provision','Provision',30,2,50,1)");
        $pdo->exec("INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,paid_at) VALUES ('provision-order',1,1,'yookassa',100,'RUB','paid','00000000-0000-4000-8000-000000000020','2026-08-27 10:00:00')");
        $pdo->exec("INSERT INTO vpn_nodes (name,base_url,api_mode,verify_tls,is_active) VALUES ('Node','https://panel.example.test','auto',1,1)");
        $pdo->exec("INSERT INTO plan_targets (plan_id,node_id,inbound_ids) VALUES (1,1,'[7]')");
        $databasePath = (string) $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'];
        $directory = $test->tempDir('vpn-provision-race');
        $barrier = $directory . '/barrier.log';
        $calls = $directory . '/calls.log';
        $commands = [];
        foreach (['worker-a', 'worker-b'] as $worker) {
            $commands[] = [PHP_BINARY, BASE_PATH . '/tests/Probes/concurrency-worker.php', 'provisioning', $databasePath, $barrier, $calls, $worker];
        }
        $results = Process::runConcurrent($commands, 30);
        $effects = is_file($calls) ? (file($calls, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
        $remoteEffects = array_values(array_filter($effects, static fn (string $line): bool => str_starts_with($line, 'provision:')));
        $notifications = array_values(array_filter($effects, static fn (string $line): bool => $line === 'notification:ready'));
        $test->assertSame(1, count($remoteEffects), 'Concurrent executors called remote provisioning more than once');
        $test->assertSame(1, count($notifications), 'Concurrent executors emitted duplicate access-ready notifications');
        foreach ($results as $result) {
            $test->assertSame('', trim($result['stderr']), 'Provisioning worker wrote stderr');
            $test->assertContains('OK provisioning', $result['stdout'], 'Provisioning worker did not complete: ' . trim($result['stdout'] . ' ' . $result['stderr']));
        }
        $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM vpn_accesses')->fetchColumn());
        $access = $pdo->query('SELECT attempt,desired_version,applied_version,reconciliation_state,remote_idempotency_key FROM vpn_accesses')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame(1, (int) $access['attempt']);
        $test->assertSame((int) $access['desired_version'], (int) $access['applied_version']);
        $test->assertSame(ProvisioningService::RECONCILIATION_ACTIVE, (string) $access['reconciliation_state']);
        $test->assertTrue((string) $access['remote_idempotency_key'] !== '');
    });

    $suite->test('T13-CONCURRENT-IMPORT atomic lease lets one worker import and the other observe the active or completed claim', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('owner','fixture','Owner','owner',1)");
        $pdo->exec("INSERT INTO plans (code,name,duration_days,device_limit,traffic_gb,is_active) VALUES ('t13-race','T13 race',30,2,50,1)");
        $directory = $test->tempDir('vpn-t13-import-race');
        $source = $directory . '/legacy.sqlite';
        $legacy = new PDO('sqlite:' . $source);
        $legacy->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $legacy->exec('CREATE TABLE users (telegram_id INTEGER PRIMARY KEY,username TEXT,real_username TEXT,email TEXT,user_tag TEXT,is_blocked INTEGER,created_at TEXT,online_at TEXT,subscription_end_date TEXT,is_active INTEGER,limit_ip INTEGER,total_bytes INTEGER,invited_by INTEGER,partner_balance_rub REAL,partner_ref_code TEXT,partner_percent_rub REAL)');
        $legacy->exec("INSERT INTO users (telegram_id,username,real_username,subscription_end_date,is_active,invited_by,partner_balance_rub) VALUES (830001,'first','First','2030-01-01',1,0,10),(830002,'second','Second','2030-01-01',1,0,20)");
        $legacy = null;
        Config::set('legacy_import', ['max_users' => 50, 'max_rows' => 50, 'max_cell_bytes' => 65536, 'max_total_bytes' => 1048576, 'time_budget_seconds' => 10, 'batch_rows' => 1, 'lease_seconds' => 60]);
        $record = (new LegacyImportService())->stageLocalFile(1, $source, 'legacy.sqlite');
        $databasePath = (string) $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'];
        $barrier = $directory . '/barrier.log';
        $commands = [];
        foreach (['worker-a', 'worker-b'] as $worker) {
            $commands[] = [PHP_BINARY, BASE_PATH . '/tests/Probes/concurrency-worker.php', 'legacy-import', $databasePath, $barrier, (string) $record['id'], $worker];
        }
        $results = Process::runConcurrent($commands, 30);
        $completed = 0;
        foreach ($results as $result) {
            $test->assertSame(0, $result['exit_code'], 'Legacy import worker failed: ' . trim($result['stderr']));
            $test->assertContains('OK legacy-import', $result['stdout']);
            $completed += str_contains($result['stdout'], 'completed') ? 1 : 0;
        }
        $test->assertSame(1, $completed, 'Concurrent legacy import had zero or multiple completing workers');
        $test->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());
        $test->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM legacy_import_users')->fetchColumn());
        $test->assertSame(30.0, (float) $pdo->query('SELECT COALESCE(SUM(balance_rub),0) FROM referral_profiles')->fetchColumn());
        $import = $pdo->query('SELECT status,attempts,lease_token,archive_path,database_path FROM legacy_imports')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame('completed', (string) $import['status']);
        $test->assertSame(1, (int) $import['attempts']);
        $test->assertSame(null, $import['lease_token']);
        $test->assertSame(null, $import['archive_path']);
        $test->assertSame(null, $import['database_path']);
    });

    $suite->test('T13-CONCURRENT-MEDIA reservations serialize quota checks so one-count quota stores exactly one file', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('owner','fixture','Owner','owner',1)");
        $directory = $test->tempDir('vpn-t13-media-race');
        $fixture = $directory . '/fixture.png';
        file_put_contents($fixture, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true), LOCK_EX);
        $databasePath = (string) $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'];
        $barrier = $directory . '/barrier.log';
        $commands = [];
        foreach (['worker-a', 'worker-b'] as $worker) {
            $commands[] = [PHP_BINARY, BASE_PATH . '/tests/Probes/concurrency-worker.php', 'media-quota', $databasePath, $barrier, $fixture, $worker];
        }
        $results = Process::runConcurrent($commands, 30);
        $stored = 0;
        foreach ($results as $result) {
            $test->assertSame(0, $result['exit_code'], 'Media quota worker failed: ' . trim($result['stdout'] . ' ' . $result['stderr']));
            $test->assertContains('OK media-quota', $result['stdout']);
            $stored += str_contains($result['stdout'], 'stored') ? 1 : 0;
        }
        $test->assertSame(1, $stored, 'Concurrent media quota accepted zero or multiple files');
        $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM news_media WHERE status="ready"')->fetchColumn());
        $test->assertSame(1, count(glob($directory . '/media-storage/*') ?: []));
    });

    $suite->test('T15-CONCURRENT-TICKET admin close and user reply produce one winner and one conflict', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('owner','fixture','Owner','owner',1)");
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (940001,'ticket','Ticket')");
        $pdo->exec("INSERT INTO tickets (public_id,user_id,subject,status,last_message_at) VALUES ('T-FIXTURE',1,'Fixture','waiting_support','2026-08-27 10:00:00')");
        $databasePath = (string) $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'];
        $directory = $test->tempDir('vpn-ticket-race');
        $barrier = $directory . '/barrier.log';
        $calls = $directory . '/calls.log';
        $commands = [];
        foreach (['worker-a', 'worker-b'] as $worker) {
            $commands[] = [PHP_BINARY, BASE_PATH . '/tests/Probes/concurrency-worker.php', 'ticket', $databasePath, $barrier, $calls, $worker];
        }
        $results = Process::runConcurrent($commands, 30);
        foreach ($results as $result) {
            $test->assertSame(0, $result['exit_code'], 'Ticket worker failed: ' . trim($result['stderr']));
            $test->assertSame('', trim($result['stderr']), 'Ticket worker wrote stderr');
            $test->assertContains('OK ticket', $result['stdout'], 'Ticket worker did not complete');
        }
        $effects = is_file($calls) ? (file($calls, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
        $winners = array_values(array_filter($effects, static fn (string $line): bool => str_starts_with($line, 'won:')));
        $conflicts = array_values(array_filter($effects, static fn (string $line): bool => str_starts_with($line, 'conflict:')));
        $test->assertSame(1, count($winners), 'Concurrent close/reply did not produce exactly one winner');
        $test->assertSame(1, count($conflicts), 'Concurrent close/reply did not report exactly one conflict');
        $ticket = $pdo->query('SELECT status,version FROM tickets WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame(1, (int) $ticket['version']);
        $test->assertTrue(in_array((string) $ticket['status'], ['closed', 'waiting_support'], true));
        $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM ticket_messages')->fetchColumn(), 'Losing transition wrote a message');
        $test->assertSame(
            (string) $ticket['status'] === 'closed' ? 1 : 0,
            (int) $pdo->query("SELECT COUNT(*) FROM ticket_messages WHERE sender_type='system' AND body='Обращение закрыто'")->fetchColumn(),
        );
    });

    $suite->test('T18-CONCURRENT-TEMPLATE simultaneous saves allocate two immutable versions without lost audit', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('t18-concurrent','fixture','T18 Concurrent','owner',1)");
        (new SubscriptionTemplateService())->saveVersion(
            't18-concurrent',
            'T18 Concurrent',
            'mihomo',
            SubscriptionTemplateService::defaultJson('mihomo'),
            true,
            1,
            '127.0.0.1',
        );
        $databasePath = (string) $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'];
        $directory = $test->tempDir('vpn-t18-template-race');
        $barrier = $directory . '/barrier.log';
        $commands = [
            [PHP_BINARY, BASE_PATH . '/tests/Probes/subscription-template-worker.php', $databasePath, $barrier, 'worker-a', '7891'],
            [PHP_BINARY, BASE_PATH . '/tests/Probes/subscription-template-worker.php', $databasePath, $barrier, 'worker-b', '7892'],
        ];
        foreach (Process::runConcurrent($commands, 30) as $result) {
            $test->assertSame(0, $result['exit_code'], 'Template worker failed: ' . trim($result['stderr']));
            $test->assertContains('OK subscription-template', $result['stdout']);
        }
        $versions = $pdo->query("SELECT version,config_json FROM subscription_template_versions WHERE template_key='t18-concurrent' ORDER BY version")->fetchAll(PDO::FETCH_ASSOC);
        $test->assertCount(3, $versions);
        $test->assertSame([1, 2, 3], array_map(static fn (array $row): int => (int) $row['version'], $versions));
        $ports = array_map(static fn (array $row): int => (int) (json_decode((string) $row['config_json'], true, 16, JSON_THROW_ON_ERROR)['mixed_port'] ?? 0), $versions);
        sort($ports);
        $test->assertSame([7890, 7891, 7892], $ports);
        $test->assertSame(3, (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE entity_type='subscription_template' AND entity_id='t18-concurrent'")->fetchColumn());
    });
};
