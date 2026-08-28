<?php

declare(strict_types=1);

use Vpn\Cabinet\Core\AdminRoutePolicy;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Product\ActivationFollowUpService;
use Vpn\Cabinet\Product\GuidedActivationService;
use Vpn\Cabinet\Product\ProductEventReconciler;
use Vpn\Cabinet\Product\ProductEventService;
use Vpn\Cabinet\Product\ProductEventTaxonomy;
use Vpn\Cabinet\Product\ProductFunnelService;
use Vpn\Cabinet\Tests\Framework\TestContext;
use Vpn\Cabinet\Tests\Framework\TestSuite;
use Vpn\Cabinet\Tests\Support\Process;
use Vpn\Cabinet\Tests\Support\TestDatabase;
use Vpn\Cabinet\Vpn\ConnectionActivityService;

return static function (TestSuite $suite): void {
    $seedSubscription = static function (TestContext $test, string $suffix = 'one', int $telegramId = 9170001): array {
        $pdo = TestDatabase::sqlite($test);
        $pdo->prepare('INSERT INTO users (telegram_id,username,first_name) VALUES (?,?,?)')
            ->execute([$telegramId, 't17_' . $suffix, 'T17']);
        $pdo->prepare('INSERT INTO plans (code,name,duration_days,device_limit,traffic_gb,is_active) VALUES (?,?,30,2,50,1)')
            ->execute(['t17-' . $suffix, 'T17 ' . $suffix]);
        $paidAt = date('Y-m-d H:i:s', time() - 3 * 86400);
        $pdo->prepare(
            'INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,paid_at)
             VALUES (?,1,1,"yookassa",100,"RUB","paid",?,?)'
        )->execute(['t17-order-' . $suffix, 't17-key-' . $suffix, $paidAt]);
        $pdo->prepare(
            'INSERT INTO subscriptions
             (user_id,plan_id,source_order_id,status,subscription_token,device_limit,traffic_gb,starts_at,expires_at,provisioned_at)
             VALUES (1,1,1,"active",?,2,50,?,?,?)'
        )->execute([
            'raw-subscription-token-' . $suffix,
            $paidAt,
            date('Y-m-d H:i:s', time() + 30 * 86400),
            date('Y-m-d H:i:s', strtotime($paidAt) + 60),
        ]);
        return ['pdo' => $pdo, 'paid_at' => $paidAt, 'subscription_id' => 1];
    };

    $suite->test('T17-EVENT deterministic idempotency survives duplicate and retry after commit', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (9170101,'event','Event')");
        $key = ProductEventService::idempotencyKey(ProductEventTaxonomy::REGISTERED, 1, 'user', 1);
        $test->assertSame($key, ProductEventService::idempotencyKey(ProductEventTaxonomy::REGISTERED, 1, 'user', 1));

        $faulted = new ProductEventService(static function (): void {
            throw new RuntimeException('synthetic post-commit crash');
        });
        $test->expectException(RuntimeException::class, static fn (): bool => $faulted->record(
            ProductEventTaxonomy::REGISTERED,
            1,
            'user',
            1,
            'web',
        ));
        $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM product_events')->fetchColumn());
        $test->assertFalse((new ProductEventService())->record(ProductEventTaxonomy::REGISTERED, 1, 'user', 1, 'web'));
        $row = $pdo->query('SELECT * FROM product_events')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame($key, (string) $row['idempotency_key']);
        $test->assertSame(ProductEventTaxonomy::VERSION, (string) $row['taxonomy_version']);
    });

    $suite->test('T17-PRIVACY sensitive context and unsafe subjects fail without DB side effects', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (9170102,'privacy','Privacy')");
        $events = new ProductEventService();
        foreach (['raw_subscription_token', 'ip_address', 'raw_hwid', 'vpn_credential'] as $field) {
            $test->expectException(InvalidArgumentException::class, static fn (): bool => $events->record(
                ProductEventTaxonomy::REGISTERED,
                1,
                'user',
                1,
                'web',
                [$field => 'must-not-persist'],
            ));
        }
        foreach ([['signal' => '203.0.113.77'], ['provider' => 'raw-subscription-token-value']] as $context) {
            $test->expectException(InvalidArgumentException::class, static fn (): bool => $events->record(
                ProductEventTaxonomy::REGISTERED,
                1,
                'user',
                1,
                'web',
                $context,
            ));
        }
        $test->expectException(InvalidArgumentException::class, static fn (): bool => $events->record(
            ProductEventTaxonomy::CONFIG_IMPORTED,
            1,
            'subscription',
            'raw-token-as-subject',
            'web',
        ));
        $test->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM product_events')->fetchColumn());
    });

    $suite->test('T17-FUNNEL reports an ordered registration to first-connection cohort', static function (TestContext $test) use ($seedSubscription): void {
        $seedSubscription($test, 'funnel', 9170103);
        $events = new ProductEventService();
        $journey = [
            [ProductEventTaxonomy::REGISTERED, 'user', 1, '-24 hours'],
            [ProductEventTaxonomy::CHECKOUT_STARTED, 'order', 1, '-21 hours'],
            [ProductEventTaxonomy::PAID, 'order', 1, '-20 hours'],
            [ProductEventTaxonomy::PROVISIONED, 'subscription', 1, '-19 hours'],
            [ProductEventTaxonomy::FIRST_CONNECTION, 'subscription', 1, '-18 hours'],
        ];
        foreach ($journey as [$event, $subjectType, $subjectId, $when]) {
            $events->record($event, 1, $subjectType, $subjectId, 'web', [], date('Y-m-d H:i:s', strtotime($when)));
        }
        $summary = (new ProductFunnelService())->summary(30);
        $test->assertSame([1, 1, 1, 1, 1], array_column($summary['stages'], 'count'));
        $test->assertSame(7200, $summary['median_paid_to_first_seconds']);
        $test->assertSame(0, $summary['followups']['open']);
    });

    $suite->test('T17-ONBOARDING enforces ownership and tracks client steps without token context', static function (TestContext $test) use ($seedSubscription): void {
        $fixture = $seedSubscription($test, 'guided', 9170104);
        Config::set('app.subscription_url', 'https://subscription.example.test');
        $guided = new GuidedActivationService();
        $test->expectException(RuntimeException::class, static fn (): array => $guided->stateFor(2, 1, 'karing'));
        $test->expectException(InvalidArgumentException::class, static fn (): array => $guided->stateFor(1, 1, 'unknown'));
        $state = $guided->stateFor(1, 1, 'karing');
        $test->assertSame('karing', (string) $state['selected_client']['code']);
        $test->assertTrue(str_starts_with((string) $state['selected_client']['import_url'], 'karing://'));
        $test->assertSame(3, (int) $fixture['pdo']->query('SELECT COUNT(*) FROM product_events')->fetchColumn());
        $serialized = json_encode($fixture['pdo']->query('SELECT subject_id,context_json FROM product_events')->fetchAll(PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR);
        $test->assertFalse(str_contains($serialized, 'raw-subscription-token-guided'));
    });

    $suite->test('T17-CONNECTION server signal creates one FIRST_CONNECTION and stores no IP in event', static function (TestContext $test) use ($seedSubscription): void {
        $fixture = $seedSubscription($test, 'connection', 9170105);
        $pdo = $fixture['pdo'];
        $pdo->exec("INSERT INTO vpn_nodes (name,base_url,is_active) VALUES ('T17 node','https://node.example.test',1)");
        $pdo->exec("INSERT INTO vpn_accesses
            (subscription_id,node_id,client_email,client_uuid,sub_id,inbound_ids,status)
            VALUES (1,1,'t17@example.test','t17-client','t17-sub','[1]','active')");
        $client = new class {
            public function activitySnapshot(array $emails): array
            {
                return [
                    $emails[0] => [
                        'available' => true,
                        'is_online' => true,
                        'last_online_at' => date('Y-m-d H:i:s', time() - 60),
                        'upload_bytes' => 100,
                        'download_bytes' => 200,
                        'ips' => ['203.0.113.77'],
                        'ip_limit_usable' => true,
                        'warning' => '',
                    ],
                ];
            }
        };
        $service = new ConnectionActivityService(static fn (array $node): object => $client);
        $test->assertSame(1, $service->syncActive()['accesses']);
        $test->assertSame(1, $service->syncActive()['accesses']);
        $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM product_events WHERE event_name='FIRST_CONNECTION'")->fetchColumn());
        $context = (string) $pdo->query("SELECT context_json FROM product_events WHERE event_name='FIRST_CONNECTION'")->fetchColumn();
        $test->assertContains('online', $context);
        $test->assertFalse(str_contains($context, '203.0.113.77'));
    });

    $suite->test('T17-FOLLOWUP is internal, repeat-safe, resolvable and suppressible', static function (TestContext $test) use ($seedSubscription): void {
        $fixture = $seedSubscription($test, 'followup', 9170106);
        Config::set('activation.followup_grace_hours', 24);
        Config::set('activation.followup_max_per_run', 100);
        Config::set('activation.followup_max_per_user', 3);
        $service = new ActivationFollowUpService();
        $test->assertSame(['created' => 1, 'resolved' => 0, 'limited' => 0], $service->run());
        $test->assertSame(['created' => 0, 'resolved' => 0, 'limited' => 0], $service->run());
        $followUp = $fixture['pdo']->query('SELECT * FROM activation_followups')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame('internal', (string) $followUp['channel']);
        $test->assertSame(0, (int) $followUp['is_marketing']);
        $test->assertSame(date('Y-m-d H:i:s', strtotime($fixture['paid_at']) + 86400), (string) $followUp['due_at']);

        (new ProductEventService())->recordForSubscription(ProductEventTaxonomy::FIRST_CONNECTION, 1, 'connection_sync');
        $test->assertSame(['created' => 0, 'resolved' => 1, 'limited' => 0], $service->run());
        $test->assertSame(ActivationFollowUpService::RESOLVED, (string) $fixture['pdo']->query('SELECT status FROM activation_followups')->fetchColumn());

        $fixture['pdo']->exec("DELETE FROM product_events WHERE event_name='FIRST_CONNECTION'");
        $fixture['pdo']->exec('DELETE FROM activation_followups');
        $fixture['pdo']->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('t17-owner','fixture','T17 Owner','owner',1)");
        $test->assertSame(1, $service->run()['created']);
        $id = (string) $fixture['pdo']->query('SELECT id FROM activation_followups')->fetchColumn();
        $service->suppress($id, 1, 30);
        $test->assertSame(ActivationFollowUpService::SUPPRESSED, (string) $fixture['pdo']->query('SELECT status FROM activation_followups')->fetchColumn());
        $test->assertSame(0, $service->run()['created']);
    });

    $suite->test('T17-FOLLOWUP-LIMIT enforces the per-user operational cap', static function (TestContext $test) use ($seedSubscription): void {
        $fixture = $seedSubscription($test, 'limit', 9170110);
        $pdo = $fixture['pdo'];
        $pdo->prepare(
            'INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,paid_at)
             VALUES ("t17-order-limit-2",1,1,"yookassa",100,"RUB","paid","t17-key-limit-2",?)'
        )->execute([$fixture['paid_at']]);
        $pdo->prepare(
            'INSERT INTO subscriptions
             (user_id,plan_id,source_order_id,status,subscription_token,device_limit,traffic_gb,starts_at,expires_at,provisioned_at)
             VALUES (1,1,2,"active","raw-subscription-token-limit-2",2,50,?,?,?)'
        )->execute([$fixture['paid_at'], date('Y-m-d H:i:s', time() + 30 * 86400), $fixture['paid_at']]);
        Config::set('activation.followup_max_per_user', 1);
        $result = (new ActivationFollowUpService())->run();
        $test->assertSame(1, $result['created']);
        $test->assertSame(1, $result['limited']);
        $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM activation_followups')->fetchColumn());
    });

    $suite->test('T17-RECONCILE backfills legacy lifecycle once and excludes manual records', static function (TestContext $test) use ($seedSubscription): void {
        $fixture = $seedSubscription($test, 'reconcile', 9170107);
        $fixture['pdo']->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (9170207,'manual','Manual')");
        $fixture['pdo']->prepare(
            'INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,provider_payload,paid_at)
             VALUES ("t17-manual-order",2,1,"yookassa",0,"RUB","paid","t17-manual-key",?,?)'
        )->execute(['{"manual":true,"kind":"manual"}', $fixture['paid_at']]);
        $fixture['pdo']->prepare(
            'INSERT INTO subscriptions
             (user_id,plan_id,source_order_id,status,subscription_token,device_limit,traffic_gb,starts_at,expires_at,provisioned_at)
             VALUES (2,1,2,"active","raw-manual-token",2,50,?,?,?)'
        )->execute([$fixture['paid_at'], date('Y-m-d H:i:s', time() + 30 * 86400), $fixture['paid_at']]);
        $reconciler = new ProductEventReconciler();
        $first = $reconciler->run(100);
        $second = $reconciler->run(100);
        $test->assertTrue($first['recorded'] >= 6, 'Legacy lifecycle was not projected');
        $test->assertSame(0, $second['recorded']);
        $test->assertSame(1, (int) $fixture['pdo']->query("SELECT COUNT(*) FROM product_events WHERE event_name='PAID'")->fetchColumn());
        $test->assertSame(0, (int) $fixture['pdo']->query("SELECT COUNT(*) FROM product_events WHERE event_name IN ('PAID','PROVISIONING_STARTED','PROVISIONED') AND user_id=2")->fetchColumn());
    });

    $suite->test('T17-CONCURRENCY concurrent duplicate event has one durable side effect', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (9170108,'race','Race')");
        $path = (string) $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'];
        $barrier = $test->tempDir('t17-event-race') . '/barrier.log';
        $commands = [];
        foreach (['worker-a', 'worker-b'] as $worker) {
            $commands[] = [PHP_BINARY, BASE_PATH . '/tests/Probes/concurrency-worker.php', 'product-event', $path, $barrier, '', $worker];
        }
        foreach (Process::runConcurrent($commands, 30) as $result) {
            $test->assertSame(0, $result['exit_code'], trim($result['stderr'] . "\n" . $result['stdout']));
        }
        $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM product_events')->fetchColumn());
    });

    $suite->test('T17-CONCURRENCY simultaneous follow-up scans create one queue row', static function (TestContext $test) use ($seedSubscription): void {
        $fixture = $seedSubscription($test, 'followup-race', 9170109);
        $pdo = $fixture['pdo'];
        $path = (string) $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'];
        $barrier = $test->tempDir('t17-followup-race') . '/barrier.log';
        $commands = [];
        foreach (['worker-a', 'worker-b'] as $worker) {
            $commands[] = [PHP_BINARY, BASE_PATH . '/tests/Probes/concurrency-worker.php', 'activation-followup', $path, $barrier, '', $worker];
        }
        foreach (Process::runConcurrent($commands, 30) as $result) {
            $test->assertSame(0, $result['exit_code'], trim($result['stderr'] . "\n" . $result['stdout']));
        }
        $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM activation_followups')->fetchColumn());
    });

    $suite->test('T17-RBAC funnel and suppression endpoints require dashboard grant', static function (TestContext $test): void {
        $test->assertSame('dashboard', AdminRoutePolicy::sectionFor('/admin/product-funnel'));
        $test->assertSame('dashboard', AdminRoutePolicy::sectionFor('/admin/product-funnel/follow-ups/example/suppress'));
        $test->assertSame('marketing', AdminRoutePolicy::sectionFor('/admin/promotions'));
    });
};
