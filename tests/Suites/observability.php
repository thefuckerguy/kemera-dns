<?php

declare(strict_types=1);

use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Logger;
use Vpn\Cabinet\Domain\TicketNotificationOutbox;
use Vpn\Cabinet\Http\OperationsController;
use Vpn\Cabinet\Operations\AlertEvaluator;
use Vpn\Cabinet\Operations\CorrelationContext;
use Vpn\Cabinet\Operations\HeartbeatStore;
use Vpn\Cabinet\Operations\OperationsMetricsService;
use Vpn\Cabinet\Operations\PrometheusExporter;
use Vpn\Cabinet\Payment\EconomicActionService;
use Vpn\Cabinet\Payment\PaymentService;
use Vpn\Cabinet\Payment\WebhookEventService;
use Vpn\Cabinet\Queue\JobWorker;
use Vpn\Cabinet\Tests\Fakes\FakeTelegram;
use Vpn\Cabinet\Tests\Framework\TestContext;
use Vpn\Cabinet\Tests\Framework\TestSuite;
use Vpn\Cabinet\Tests\Support\TestDatabase;

return static function (TestSuite $suite): void {
    $suite->test('T16-ACCESS metrics bearer is fail-closed and never accepted from a URL', static function (TestContext $test): void {
        $bearer = 'test-prometheus-bearer-0123456789';
        $hash = hash('sha256', $bearer);
        $test->assertSame(404, OperationsController::accessStatus('Bearer ' . $bearer, ''));
        $test->assertSame(403, OperationsController::accessStatus('', $hash));
        $test->assertSame(403, OperationsController::accessStatus('Bearer wrong-prometheus-bearer-012345', $hash));
        $test->assertSame(200, OperationsController::accessStatus('Bearer ' . $bearer, $hash));

        $_SERVER['HTTP_X_CORRELATION_ID'] = "bad\nheader";
        $generated = CorrelationContext::initializeHttp();
        $test->assertTrue($generated !== "bad\nheader" && CorrelationContext::normalize($generated) === $generated);
        $_SERVER['HTTP_X_CORRELATION_ID'] = 'http-trace-20260827';
        $test->assertSame('http-trace-20260827', CorrelationContext::initializeHttp());
        unset($_SERVER['HTTP_X_CORRELATION_ID']);
    });

    $suite->test('T16-METRICS exporter is bounded, label-safe and exposes required gauges and alerts', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $heartbeatClock = strtotime('2026-08-27 11:55:00');
        $heartbeats = new HeartbeatStore($pdo, static function () use (&$heartbeatClock): int {
            return $heartbeatClock;
        });
        $started = $heartbeats->markStarted('cron');
        $heartbeatClock = strtotime('2026-08-27 11:56:00');
        $heartbeats->markFinished('cron', $started, 60000, 0);

        $pdo->exec("INSERT INTO jobs (type,payload,status,available_at,created_at) VALUES
            ('t16-pending','{}','pending','2026-08-27 11:00:00','2026-08-27 11:00:00'),
            ('t16-failed','{}','failed','2026-08-27 11:10:00','2026-08-27 11:10:00'),
            ('t16-future','{}','pending','2099-01-01 00:00:00','2020-01-01 00:00:00')");
        $pdo->exec("INSERT INTO webhook_events (provider,event_key,payload,state,received_at,updated_at)
            VALUES ('yookassa','t16-failed-webhook','{}','FAILED','2026-08-27 11:00:00','2026-08-27 11:01:00')");
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (9160001,'t16','T16')");
        $pdo->exec("INSERT INTO plans (code,name,duration_days,device_limit,traffic_gb,is_active) VALUES ('t16','T16',30,2,50,1)");
        $pdo->exec("INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,correlation_id,paid_at)
            VALUES ('t16-order-1',1,1,'yookassa',100,'RUB','paid','t16-order-key-1','t16-safe-correlation','2026-08-27 10:00:00'),
                   ('t16-order-2',1,1,'yookassa',100,'RUB','paid','t16-order-key-2','t16-safe-correlation','2026-08-27 10:00:00')");
        $pdo->exec("INSERT INTO subscriptions (user_id,plan_id,source_order_id,status,subscription_token,device_limit,traffic_gb,starts_at,expires_at,revocation_pending_at)
            VALUES (1,1,1,'error','t16-subscription-token-1',2,50,'2026-08-27 10:00:00','2030-01-01 00:00:00',NULL),
                   (1,1,2,'expired','t16-subscription-token-2',2,50,'2026-08-27 10:00:00','2026-08-27 11:00:00','2026-08-27 11:00:00')");
        $node = $pdo->prepare('INSERT INTO vpn_nodes (name,base_url,is_active,last_check_status,last_checked_at) VALUES (?,?,?,?,?)');
        $node->execute(['secret-node-name-must-not-be-label', 'https://node-one.example.test', 1, 'ok', '2026-08-27 11:59:00']);
        $node->execute(['failed-node', 'https://node-two.example.test', 1, 'error', '2026-08-27 11:59:00']);
        $node->execute(['stale-node', 'https://node-three.example.test', 1, 'ok', '2026-08-27 10:00:00']);
        $node->execute(['unknown-node', 'https://node-four.example.test', 1, null, null]);
        $pdo->exec("INSERT INTO vpn_accesses
            (subscription_id,node_id,client_email,client_uuid,sub_id,inbound_ids,status,desired_version,applied_version,desired_state,reconciliation_state,last_error)
            VALUES (1,1,'t16-a','t16-client-a','t16-sub-a','[1]','error',2,1,'active','pending','token=must-not-leak'),
                   (2,1,'t16-b','t16-client-b','t16-sub-b','[1]','pending',2,1,'revoked','revocation_pending','retry')");
        $pdo->exec("INSERT INTO telegram_inbox
            (update_id,received_at,processing_state,actor_type,actor_id,action_type,target_type,target_id,last_error_code,updated_at)
            VALUES (16001,'2026-08-27 11:00:00','failed','user','1','message','bot','root','RuntimeException','2026-08-27 11:01:00')");

        $now = strtotime('2026-08-27 12:00:00');
        $metrics = new OperationsMetricsService($pdo, static fn (): int => $now, static fn (): int => 500, $test->tempDir('t16-storage'));
        $alerts = new AlertEvaluator([
            'cron_stale_seconds' => 300,
            'queue_age_seconds' => 300,
            'webhook_failures' => 1,
            'provisioning_backlog' => 1,
            'revoke_backlog' => 1,
            'disk_reserve_bytes' => 1000,
        ]);
        $exporter = new PrometheusExporter($metrics, $alerts, 65536);
        $payload = $exporter->render();
        $test->assertTrue(strlen($payload) < 65536 && str_ends_with($payload, "# EOF\n"));
        foreach ([
            'vpn_cabinet_queue_depth{queue="jobs",state="pending"} 2',
            'vpn_cabinet_queue_depth{queue="jobs",state="failed"} 1',
            'vpn_cabinet_queue_oldest_age_seconds{queue="jobs"} 3600',
            'vpn_cabinet_failed_jobs 1',
            'vpn_cabinet_payment_webhook_failures 1',
            'vpn_cabinet_provisioning_failures{stage="access"} 1',
            'vpn_cabinet_provisioning_backlog{stage="access"} 1',
            'vpn_cabinet_revoke_pending{stage="subscription"} 1',
            'vpn_cabinet_node_health{status="healthy"} 1',
            'vpn_cabinet_notification_failures{channel="telegram"} 1',
            'vpn_cabinet_alert_active{condition="queue_age"} 1',
            'vpn_cabinet_alert_active{condition="disk_reserve"} 1',
        ] as $expected) {
            $test->assertContains($expected, $payload);
        }
        $test->assertFalse(str_contains($payload, 'secret-node-name-must-not-be-label'));
        $test->assertFalse(str_contains($payload, 'must-not-leak'));
        $test->expectException(LengthException::class, static fn (): string => (new PrometheusExporter($metrics, $alerts, 4096))->render());

        $bearer = 'prometheus-controller-bearer-012345';
        Config::set('observability.metrics_token_hash', hash('sha256', $bearer));
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $bearer;
        $_SERVER['REQUEST_METHOD'] = 'HEAD';
        ob_start();
        (new OperationsController($exporter))->metrics();
        $head = (string) ob_get_clean();
        $test->assertSame(200, http_response_code());
        $test->assertSame('', $head, 'HEAD exporter emitted a body');
        unset($_SERVER['HTTP_AUTHORIZATION']);
        $_SERVER['REQUEST_METHOD'] = 'GET';
    });

    $suite->test('T16-HEARTBEAT partial worker failure degrades then a safe retry records success', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $clock = strtotime('2026-08-27 12:00:00');
        $store = new HeartbeatStore($pdo, static function () use (&$clock): int {
            return $clock;
        });
        $pdo->exec("INSERT INTO jobs (type,payload,correlation_id,status,available_at,created_at)
            VALUES ('unknown-t16-job','{}','worker-trace-20260827','pending','2026-08-27 11:00:00','2026-08-27 11:00:00')");
        $worker = new JobWorker(heartbeats: $store);
        $test->assertSame(1, $worker->run(1));
        foreach (['worker', 'queue_processing'] as $name) {
            $row = $pdo->query("SELECT * FROM operational_heartbeats WHERE name='" . $name . "'")->fetch(PDO::FETCH_ASSOC);
            $test->assertSame('degraded', (string) $row['status']);
            $test->assertSame(1, (int) $row['error_count']);
            $test->assertSame('', (string) ($row['last_succeeded_at'] ?? ''));
        }

        $pdo->exec("UPDATE jobs SET available_at='2099-01-01 00:00:00'");
        $clock += 60;
        $test->assertSame(0, $worker->run(1));
        $test->assertSame('healthy', (string) $pdo->query("SELECT status FROM operational_heartbeats WHERE name='worker'")->fetchColumn());
        $test->assertTrue((string) $pdo->query("SELECT last_succeeded_at FROM operational_heartbeats WHERE name='worker'")->fetchColumn() !== '');
        $test->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM operational_heartbeats')->fetchColumn());
    });

    $suite->test('T16-CORRELATION durable order webhook jobs provisioning outbox and notification share one trace', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (9160002,'trace','Trace')");
        $pdo->exec("INSERT INTO plans (code,name,duration_days,device_limit,traffic_gb,is_active) VALUES ('trace','Trace',30,2,50,1)");
        $pdo->exec("INSERT INTO plan_periods (period_key,plan_id,period_type,duration_days,is_free,is_active)
            VALUES ('trace-free-period',1,'purchase',30,1,1)");
        $user = (array) $pdo->query('SELECT * FROM users WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        $trace = 'http-order-trace-20260827';
        $order = CorrelationContext::run($trace, static fn (): array => (new PaymentService())->createOrder($user, 1, 'free', 'trace-free-period'));
        $test->assertSame($trace, (string) $order['correlation_id']);
        $subscriptionId = (int) $pdo->query('SELECT id FROM subscriptions WHERE source_order_id=' . (int) $order['id'])->fetchColumn();

        $eventService = new WebhookEventService(
            static fn (): int => strtotime('2026-08-27 12:00:00'),
            static fn (): string => 't16-webhook-lease-token',
        );
        $lease = CorrelationContext::run($trace, static fn (): ?array => $eventService->receiveAndClaim(
            'yookassa',
            'payment.succeeded:t16-correlation',
            ['event' => 'payment.succeeded'],
            'succeeded',
            'revision-1',
        ));
        $test->assertTrue(is_array($lease));

        $seen = null;
        $actions = new EconomicActionService(static function () use (&$seen): void {
            $seen = CorrelationContext::current();
        });
        $actionId = EconomicActionService::actionId(EconomicActionService::SOURCE_DEVICE_UPGRADE, 't16-correlation');
        CorrelationContext::run($trace, static fn (): array => $actions->apply(
            $actionId,
            EconomicActionService::SOURCE_DEVICE_UPGRADE,
            't16-correlation',
            $subscriptionId,
            EconomicActionService::DELTA_DEVICE_LIMIT,
            1,
        ));
        $test->assertTrue($actions->dispatchAction($actionId));
        $test->assertSame($trace, $seen, 'Economic outbox did not restore correlation before provisioning sync');

        $pdo->exec("INSERT INTO tickets (public_id,user_id,subject,status) VALUES ('T16TRACE0001',1,'Trace','waiting_support')");
        CorrelationContext::run($trace, static function () use ($pdo): void {
            (new TicketNotificationOutbox())->enqueue($pdo, 1, null, TicketNotificationOutbox::USER_CLOSED, 't16:trace:notification');
        });
        $notificationCorrelation = null;
        $telegram = new FakeTelegram();
        $telegram->transport->enqueue('/sendMessage', static function () use (&$notificationCorrelation): array {
            $notificationCorrelation = CorrelationContext::current();
            return [
                'status' => 200,
                'headers' => ['content-type' => 'application/json'],
                'body' => '{"ok":true,"result":{"message_id":16001}}',
                'json' => ['ok' => true, 'result' => ['message_id' => 16001]],
            ];
        });
        $test->assertSame(['processed' => 1, 'failed' => 0], (new TicketNotificationOutbox($telegram->api))->run(1));
        $test->assertSame($trace, $notificationCorrelation, 'Notification dispatch did not restore durable correlation');

        $pdo->prepare('INSERT INTO jobs (type,payload,dedupe_key,correlation_id,available_at) VALUES ("provision_order",?,?,?,?)')
            ->execute([json_encode(['order_id' => (int) $order['id']], JSON_THROW_ON_ERROR), 't16-trace-job', $trace, Database::now()]);

        foreach (['orders', 'webhook_events', 'economic_actions', 'economic_action_outbox', 'ticket_notification_outbox', 'jobs'] as $table) {
            $test->assertSame($trace, (string) $pdo->query('SELECT correlation_id FROM ' . $table . ' ORDER BY rowid DESC LIMIT 1')->fetchColumn(), 'Correlation lost in ' . $table);
        }

        $logPath = $test->tempDir('t16-job-log') . '/app.log';
        Config::set('observability.log_path', $logPath);
        Config::set('observability.disk_reserve_bytes', 0);
        $test->assertSame(1, (new JobWorker())->run(1));
        $jobLog = (string) file_get_contents($logPath);
        $test->assertContains('"event":"Job failed"', $jobLog);
        $test->assertContains('"correlation_id":"' . $trace . '"', $jobLog, 'Job worker did not restore correlation before provisioning');
        Config::set('observability.log_path', '');
    });

    $suite->test('T16-LOGS structured redaction rotation and disk budget exclude secrets and PII', static function (TestContext $test): void {
        $directory = $test->tempDir('t16-logs');
        $path = $directory . '/app.log';
        Config::set('observability.log_path', $path);
        Config::set('observability.log_max_entry_bytes', 4096);
        Config::set('observability.log_max_file_bytes', 65536);
        Config::set('observability.log_max_files', 2);
        Config::set('observability.log_disk_budget_bytes', 131072);
        Config::set('observability.disk_reserve_bytes', 0);
        CorrelationContext::adopt('structured-log-trace-20260827');
        Logger::warning('Delivery for user@example.test failed', [
            'telegram_token' => 'telegram-secret-value',
            'telegram_id' => '916000299999',
            'raw_hwid' => 'raw-hwid-value',
            'subscription_url' => 'https://sub.example.test/s/raw-subscription-token-123456/view',
            'detail' => 'Bearer bearer-secret-value token=query-secret-value',
        ]);
        for ($index = 0; $index < 80; $index++) {
            Logger::info('Rotation fixture ' . $index, ['detail' => str_repeat('x', 2000)]);
        }
        Logger::warning('Final redaction fixture for user@example.test', [
            'telegram_token' => 'telegram-secret-value',
            'telegram_id' => '916000299999',
            'raw_hwid' => 'raw-hwid-value',
            'subscription_url' => 'https://sub.example.test/s/raw-subscription-token-123456/view',
            'detail' => 'Bearer bearer-secret-value token=query-secret-value',
        ]);

        $contents = '';
        $bytes = 0;
        foreach ([$path, $path . '.1', $path . '.2'] as $candidate) {
            if (!is_file($candidate)) {
                continue;
            }
            $bytes += (int) filesize($candidate);
            $part = (string) file_get_contents($candidate);
            $contents .= $part;
            foreach (array_filter(explode("\n", $part)) as $line) {
                $record = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
                $test->assertSame('structured-log-trace-20260827', (string) ($record['correlation_id'] ?? ''));
                $test->assertTrue(isset($record['timestamp'], $record['level'], $record['event'], $record['context']));
            }
        }
        $test->assertTrue(is_file($path . '.1'), 'Log rotation did not create a bounded rotated file');
        $test->assertFalse(is_file($path . '.2'), 'Configured max files was exceeded');
        $test->assertTrue($bytes <= 131072, 'Log disk budget was exceeded');
        foreach (['user@example.test', 'telegram-secret-value', '916000299999', 'raw-hwid-value', 'raw-subscription-token-123456', 'bearer-secret-value', 'query-secret-value'] as $forbidden) {
            $test->assertFalse(str_contains($contents, $forbidden), 'Structured log leaked ' . $forbidden);
        }
        $test->assertContains('[redacted]', $contents);
        Config::set('observability.log_path', '');
    });
};
