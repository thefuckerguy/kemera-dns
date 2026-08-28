<?php

declare(strict_types=1);

use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Payment\EconomicActionService;
use Vpn\Cabinet\Payment\FinanceMetricsService;
use Vpn\Cabinet\Payment\FinancialRegisterService;
use Vpn\Cabinet\Payment\PaymentService;
use Vpn\Cabinet\Payment\RecurringBillingService;
use Vpn\Cabinet\Payment\RecurringNotificationOutbox;
use Vpn\Cabinet\Payment\WebhookEventService;
use Vpn\Cabinet\Tests\Fakes\FakeTelegram;
use Vpn\Cabinet\Tests\Fakes\FakeYooKassa;
use Vpn\Cabinet\Tests\Framework\TestContext;
use Vpn\Cabinet\Tests\Framework\TestSuite;
use Vpn\Cabinet\Tests\Support\Process;
use Vpn\Cabinet\Tests\Support\TestDatabase;
use Vpn\Cabinet\Vpn\ProvisioningService;
use Vpn\Cabinet\Vpn\SubscriptionAdminService;

return static function (TestSuite $suite): void {
    /** @return array{pdo:PDO,user:array,user_id:int,plan_id:int,subscription_id:int,expires_at:string} */
    $fixture = static function (TestContext $test, int $now): array {
        $pdo = TestDatabase::sqlite($test);
        Config::set('recurring', [
            'enabled' => true,
            'zero_amount_binding_enabled' => true,
            'provider' => 'yookassa',
            'consent_version' => 't20-consent-v1',
            'grace_period_days' => 3,
            'max_attempts' => 4,
            'retry_backoff_seconds' => [3600, 21600, 86400],
            'lease_seconds' => 60,
            'reconcile_delay_seconds' => 60,
            'settled_reconcile_seconds' => 21600,
            'notification_lease_seconds' => 60,
        ]);
        Config::set('yookassa.receipt_enabled', false);
        $pdo->prepare('INSERT INTO users (telegram_id,username,first_name,receipt_email) VALUES (?,?,?,?)')
            ->execute([920001, 't20_user', 'T20', 't20@example.test']);
        $userId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO plans (code,name,duration_days,price_rub,price_crypto,device_limit,traffic_gb,is_active) VALUES (?,?,?,?,?,2,100,1)'
        )->execute(['t20-plan', 'T20 plan', 30, 100, 2]);
        $planId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,paid_at) VALUES (?,?,? ,"yookassa",100,"RUB","paid",?,?)'
        )->execute(['t20-source-order', $userId, $planId, 't20-source-key', date('Y-m-d H:i:s', $now - 86400)]);
        $orderId = (int) $pdo->lastInsertId();
        $expiresAt = date('Y-m-d H:i:s', $now);
        $pdo->prepare(
            'INSERT INTO subscriptions
             (user_id,plan_id,source_order_id,status,subscription_token,device_limit,traffic_gb,starts_at,expires_at,provisioned_at)
             VALUES (?,?,?,"active",?,2,100,?,?,?)'
        )->execute([
            $userId,
            $planId,
            $orderId,
            't20-subscription-token',
            date('Y-m-d H:i:s', $now - 2592000),
            $expiresAt,
            date('Y-m-d H:i:s', $now - 2592000),
        ]);
        return [
            'pdo' => $pdo,
            'user' => $pdo->query('SELECT * FROM users')->fetch(PDO::FETCH_ASSOC),
            'user_id' => $userId,
            'plan_id' => $planId,
            'subscription_id' => (int) $pdo->lastInsertId(),
            'expires_at' => $expiresAt,
        ];
    };

    /** @return array{mandate_id:string,policy_id:string} */
    $seedPolicy = static function (array $data, int $now, string $suffix = 'main'): array {
        $mandateId = '00000000-0000-4000-8000-' . str_pad(substr(hash('sha256', 'mandate-' . $suffix), 0, 12), 12, '0');
        $policyId = '00000000-0000-4000-8000-' . str_pad(substr(hash('sha256', 'policy-' . $suffix), 0, 12), 12, '0');
        $data['pdo']->prepare(
            'INSERT INTO recurring_mandates
             (id,user_id,provider,provider_payment_method_ref,status,consent_version,consented_at,setup_idempotency_key,provider_state,created_at,updated_at)
             VALUES (?,? ,"yookassa",?,"ACTIVE","t20-consent-v1",?,? ,"active",?,?)'
        )->execute([$mandateId, $data['user_id'], 'pm-' . $suffix, date('Y-m-d H:i:s', $now - 60), 'setup-' . $suffix, date('Y-m-d H:i:s', $now - 60), date('Y-m-d H:i:s', $now - 60)]);
        $data['pdo']->prepare(
            'INSERT INTO subscription_renewal_policies
             (id,subscription_id,mandate_id,enabled,next_attempt_at,renewal_period_days,grace_period_days,grace_until,amount,currency,revision,created_at,updated_at)
             VALUES (?,?,?,1,?,30,3,?,100,"RUB",1,?,?)'
        )->execute([
            $policyId,
            $data['subscription_id'],
            $mandateId,
            date('Y-m-d H:i:s', $now),
            date('Y-m-d H:i:s', $now + 259200),
            date('Y-m-d H:i:s', $now - 60),
            date('Y-m-d H:i:s', $now - 60),
        ]);
        return ['mandate_id' => $mandateId, 'policy_id' => $policyId];
    };

    $jsonResponse = static fn (array $payload): array => [
        'status' => 200,
        'headers' => [],
        'body' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        'json' => $payload,
    ];

    $payment = static function (string $attemptId, string $paymentId, string $status = 'succeeded', ?string $reason = null): array {
        $payload = [
            'id' => $paymentId,
            'status' => $status,
            'paid' => $status === 'succeeded',
            'amount' => ['value' => '100.00', 'currency' => 'RUB'],
            'metadata' => ['recurring_attempt_id' => $attemptId],
            'updated_at' => '2026-08-28T10:00:00+03:00',
            'refunded_amount' => ['value' => '0.00', 'currency' => 'RUB'],
        ];
        if ($reason !== null) {
            $payload['cancellation_details'] = ['reason' => $reason];
        }
        return $payload;
    };

    /** @return array{service:RecurringBillingService,outbox:RecurringNotificationOutbox,telegram:FakeTelegram} */
    $service = static function (FakeYooKassa $yoo, int &$now, ?callable $fault = null): array {
        $telegram = new FakeTelegram();
        $outbox = new RecurringNotificationOutbox($telegram->api);
        return [
            'service' => new RecurringBillingService(
                provider: $yoo->gateway,
                economicActions: new EconomicActionService(static function (): void {
                }),
                webhookEvents: new WebhookEventService(),
                notifications: $outbox,
                clock: static function () use (&$now): int {
                    return $now;
                },
                faultInjector: $fault,
            ),
            'outbox' => $outbox,
            'telegram' => $telegram,
        ];
    };

    $suite->test('T20-CONSENT missing or stale consent creates no mandate policy or provider call', static function (TestContext $test) use ($fixture, $service): void {
        $now = strtotime('2026-08-28 10:00:00');
        $data = $fixture($test, $now);
        $yoo = new FakeYooKassa();
        $recurring = $service($yoo, $now)['service'];
        $test->expectException(RuntimeException::class, static fn () => $recurring->beginMandate($data['user'], $data['subscription_id'], '0', 't20-consent-v1', false), 'согласие');
        $test->expectException(RuntimeException::class, static fn () => $recurring->beginMandate($data['user'], $data['subscription_id'], '0', 'stale', true), 'согласие');
        $test->assertSame(0, (int) $data['pdo']->query('SELECT COUNT(*) FROM recurring_mandates')->fetchColumn());
        $test->assertSame(0, (int) $data['pdo']->query('SELECT COUNT(*) FROM subscription_renewal_policies')->fetchColumn());
        $test->assertCount(0, $yoo->transport->calls());
    });

    $suite->test('T20-MANDATE hosted zero-amount binding activates policy without card credentials', static function (TestContext $test) use ($fixture, $service, $jsonResponse): void {
        $now = strtotime('2026-08-28 10:00:00');
        $data = $fixture($test, $now);
        $yoo = new FakeYooKassa();
        $yoo->transport->enqueue(
            static fn (string $method, string $url): bool => $method === 'POST' && str_ends_with($url, '/payment_methods'),
            static function (string $method, string $url, array $headers, array $body) use ($jsonResponse): array {
                $mandateId = (string) $body['metadata']['recurring_mandate_id'];
                return $jsonResponse([
                    'id' => 'pm-t20-bind',
                    'status' => 'pending',
                    'saved' => false,
                    'confirmation' => ['type' => 'redirect', 'confirmation_url' => 'https://yoomoney.example.test/bind'],
                    'metadata' => ['recurring_mandate_id' => $mandateId],
                ]);
            },
        );
        $bundle = $service($yoo, $now);
        $mandate = $bundle['service']->beginMandate($data['user'], $data['subscription_id'], '0', 't20-consent-v1', true);
        $yoo->paymentMethod([
            'id' => 'pm-t20-bind',
            'status' => 'active',
            'saved' => true,
            'title' => 'Bank card *4477',
            'metadata' => ['recurring_mandate_id' => $mandate['id']],
            // The service must ignore even masked card metadata returned by the provider.
            'card' => ['first6' => '555555', 'last4' => '4477'],
        ]);
        $test->assertTrue($bundle['service']->confirmMandateForUser($data['user_id'], $mandate['id']));
        $stored = $data['pdo']->query('SELECT * FROM recurring_mandates')->fetch(PDO::FETCH_ASSOC);
        $policy = $data['pdo']->query('SELECT * FROM subscription_renewal_policies')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame(RecurringBillingService::MANDATE_ACTIVE, (string) $stored['status']);
        $test->assertSame('pm-t20-bind', (string) $stored['provider_payment_method_ref']);
        $test->assertFalse(array_key_exists('card', $stored));
        $test->assertSame(1, (int) $policy['enabled']);
        $test->assertSame(1, (int) $data['pdo']->query('SELECT COUNT(*) FROM renewal_notification_outbox')->fetchColumn());
    });

    $suite->test('T20-MANDATE-CALLBACK strips card fields before durable webhook storage', static function (TestContext $test) use ($fixture, $service, $jsonResponse): void {
        $now = strtotime('2026-08-28 10:00:00');
        $data = $fixture($test, $now);
        $yoo = new FakeYooKassa();
        $yoo->transport->enqueue(
            static fn (string $method, string $url): bool => $method === 'POST' && str_ends_with($url, '/payment_methods'),
            static function (string $method, string $url, array $headers, array $body) use ($jsonResponse): array {
                return $jsonResponse([
                    'id' => 'pm-t20-callback',
                    'status' => 'pending',
                    'saved' => false,
                    'confirmation' => ['confirmation_url' => 'https://yoomoney.example.test/bind-callback'],
                    'metadata' => ['recurring_mandate_id' => (string) $body['metadata']['recurring_mandate_id']],
                ]);
            },
        );
        $bundle = $service($yoo, $now);
        $mandate = $bundle['service']->beginMandate($data['user'], $data['subscription_id'], '0', 't20-consent-v1', true);
        $active = [
            'id' => 'pm-t20-callback',
            'status' => 'active',
            'saved' => true,
            'title' => 'Bank card *4477',
            'metadata' => ['recurring_mandate_id' => $mandate['id']],
            'card' => ['first6' => '555555', 'last4' => '4477', 'expiry_year' => '2030'],
        ];
        $yoo->paymentMethod($active);
        $notification = ['event' => 'payment_method.active', 'object' => $active];
        $bundle['service']->acceptMandateWebhook($notification);
        $bundle['service']->acceptMandateWebhook($notification);
        $event = $data['pdo']->query('SELECT payload,provider_payload FROM webhook_events')->fetch(PDO::FETCH_ASSOC);
        $stored = (string) $event['payload'] . (string) $event['provider_payload'];
        $test->assertFalse(str_contains($stored, '"card"'));
        $test->assertFalse(str_contains($stored, '555555'));
        $test->assertSame(RecurringBillingService::MANDATE_ACTIVE, (string) $data['pdo']->query('SELECT status FROM recurring_mandates')->fetchColumn());
        $test->assertCount(2, $yoo->transport->calls(), 'Duplicate callback should not repeat provider GET');
    });

    $suite->test('T20-DUPLICATE-CRON repeated scheduler execution makes one charge and one entitlement delta', static function (TestContext $test) use ($fixture, $seedPolicy, $service, $payment, $jsonResponse): void {
        $now = strtotime('2026-08-28 10:00:00');
        $data = $fixture($test, $now);
        $seedPolicy($data, $now);
        $yoo = new FakeYooKassa();
        $yoo->recurring(static function (string $method, string $url, array $headers, array $body) use ($payment, $jsonResponse): array {
            return $jsonResponse($payment((string) $body['metadata']['recurring_attempt_id'], 'pay-cron-once'));
        });
        $recurring = $service($yoo, $now)['service'];
        $first = $recurring->run();
        $expiresAfterFirst = (string) $data['pdo']->query('SELECT expires_at FROM subscriptions')->fetchColumn();
        $second = $recurring->run();
        $test->assertSame(1, $first['scheduled']);
        $test->assertSame(1, $first['succeeded']);
        $test->assertSame(0, $second['scheduled']);
        $test->assertSame(1, (int) $data['pdo']->query('SELECT COUNT(*) FROM renewal_attempts')->fetchColumn());
        $test->assertSame(1, (int) $data['pdo']->query('SELECT COUNT(*) FROM economic_actions')->fetchColumn());
        $test->assertCount(1, $yoo->transport->calls());
        $test->assertTrue(strtotime($expiresAfterFirst) >= strtotime('+30 days', $now));
        $test->assertSame($expiresAfterFirst, (string) $data['pdo']->query('SELECT expires_at FROM subscriptions')->fetchColumn(), 'Duplicate cron reapplied renewal delta');
        $register = (new FinancialRegisterService($data['pdo']))->paginate(['type' => 'recurring_renewal']);
        $test->assertSame(1, $register['total']);
        $test->assertSame('succeeded', (string) $register['rows'][0]['status']);
        $metrics = (new FinanceMetricsService($data['pdo']))->paidSince(date('Y-m-d H:i:s', $now - 3600));
        $test->assertSame(1, (int) $metrics['kinds']['recurring_renewal']['operation_count']);
    });

    $suite->test('T20-CONCURRENT-CRON simultaneous schedulers make one provider call and one entitlement delta', static function (TestContext $test) use ($fixture, $seedPolicy): void {
        $now = strtotime('2026-08-28 10:00:00');
        $data = $fixture($test, $now);
        $seedPolicy($data, $now, 'concurrent');
        $databasePath = (string) $data['pdo']->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'];
        $directory = $test->tempDir('vpn-recurring-race');
        $barrier = $directory . '/barrier.log';
        $calls = $directory . '/provider-calls.log';
        $commands = [];
        foreach (['worker-a', 'worker-b'] as $worker) {
            $commands[] = [
                PHP_BINARY,
                BASE_PATH . '/tests/Probes/recurring-cron-worker.php',
                $databasePath,
                $barrier,
                $calls,
                $worker,
                (string) $now,
            ];
        }
        foreach (Process::runConcurrent($commands, 30) as $result) {
            $test->assertSame(0, $result['exit_code'], 'Recurring cron worker failed: ' . trim($result['stderr']));
            $test->assertContains('OK recurring-cron', $result['stdout']);
        }
        $providerCalls = is_file($calls) ? (file($calls, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
        $test->assertCount(1, $providerCalls, 'Concurrent cron reached the provider more than once');
        $test->assertSame(1, (int) $data['pdo']->query('SELECT COUNT(*) FROM renewal_attempts')->fetchColumn());
        $test->assertSame(1, (int) $data['pdo']->query('SELECT COUNT(*) FROM economic_actions')->fetchColumn());
        $test->assertSame(1, (int) $data['pdo']->query('SELECT COUNT(*) FROM economic_action_outbox')->fetchColumn());
        $test->assertSame(RecurringBillingService::SUCCEEDED, (string) $data['pdo']->query('SELECT state FROM renewal_attempts')->fetchColumn());
        $test->assertTrue(strtotime((string) $data['pdo']->query('SELECT expires_at FROM subscriptions')->fetchColumn()) >= strtotime('+30 days', $now));
    });

    $suite->test('T20-MANDATE-REVOKED and user disable block provider calls and enforce ownership', static function (TestContext $test) use ($fixture, $seedPolicy, $service): void {
        $now = strtotime('2026-08-28 10:00:00');
        $data = $fixture($test, $now);
        $ids = $seedPolicy($data, $now);
        $yoo = new FakeYooKassa();
        $recurring = $service($yoo, $now)['service'];
        $test->expectException(RuntimeException::class, static fn () => $recurring->disableForUser($data['user_id'] + 1, $data['subscription_id']), 'не найдена');
        $test->assertTrue($recurring->revokeMandateForUser($data['user_id'], $ids['mandate_id']));
        $result = $recurring->run();
        $test->assertSame(0, $result['scheduled']);
        $test->assertCount(0, $yoo->transport->calls());
        $test->assertSame(0, (int) $data['pdo']->query('SELECT enabled FROM subscription_renewal_policies')->fetchColumn());
        $test->assertSame(RecurringBillingService::MANDATE_REVOKED, (string) $data['pdo']->query('SELECT status FROM recurring_mandates')->fetchColumn());
    });

    $suite->test('T20-USER-DISABLE self-service disable wins before cron and is repeat-safe', static function (TestContext $test) use ($fixture, $seedPolicy, $service): void {
        $now = strtotime('2026-08-28 10:00:00');
        $data = $fixture($test, $now);
        $seedPolicy($data, $now, 'disable');
        $yoo = new FakeYooKassa();
        $recurring = $service($yoo, $now)['service'];
        $test->assertTrue($recurring->disableForUser($data['user_id'], $data['subscription_id']));
        $test->assertFalse($recurring->disableForUser($data['user_id'], $data['subscription_id']));
        $result = $recurring->run();
        $test->assertSame(0, $result['scheduled']);
        $test->assertSame(0, $result['processed']);
        $test->assertCount(0, $yoo->transport->calls());
        $test->assertSame('user', (string) $data['pdo']->query('SELECT disabled_reason FROM subscription_renewal_policies')->fetchColumn());
        $test->assertSame(0, (int) $data['pdo']->query('SELECT COUNT(*) FROM renewal_attempts')->fetchColumn());
    });

    $suite->test('T20-USER-DISABLE-RACE in-flight success never re-enables a user-disabled policy', static function (TestContext $test) use ($fixture, $seedPolicy, $service, $payment, $jsonResponse): void {
        $now = strtotime('2026-08-28 10:00:00');
        $data = $fixture($test, $now);
        $seedPolicy($data, $now, 'disable-race');
        $yoo = new FakeYooKassa();
        $yoo->recurring(static function (string $method, string $url, array $headers, array $body) use ($payment, $jsonResponse): array {
            return $jsonResponse($payment((string) $body['metadata']['recurring_attempt_id'], 'pay-disable-race'));
        });
        $recurring = null;
        $bundle = $service($yoo, $now, static function (string $point) use (&$recurring, $data): void {
            if ($point === 'after_provider_effect') {
                $recurring->disableForUser($data['user_id'], $data['subscription_id']);
            }
        });
        $recurring = $bundle['service'];
        $test->assertSame(1, $recurring->run()['succeeded']);
        $policy = $data['pdo']->query('SELECT enabled,disabled_reason FROM subscription_renewal_policies')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame(0, (int) $policy['enabled']);
        $test->assertSame('user', (string) $policy['disabled_reason']);
        $test->assertSame(1, (int) $data['pdo']->query('SELECT COUNT(*) FROM economic_actions')->fetchColumn());
        $test->assertCount(1, $yoo->transport->calls());
    });

    $suite->test('T20-TIMEOUT-AFTER-CHARGE replays identical idempotency key and applies one renewal', static function (TestContext $test) use ($fixture, $seedPolicy, $service, $payment, $jsonResponse): void {
        $now = strtotime('2026-08-28 10:00:00');
        $data = $fixture($test, $now);
        $seedPolicy($data, $now, 'timeout');
        $yoo = new FakeYooKassa();
        $yoo->recurring(static function (): array {
            throw new RuntimeException('timeout after provider effect');
        });
        $yoo->recurring(static function (string $method, string $url, array $headers, array $body) use ($payment, $jsonResponse): array {
            return $jsonResponse($payment((string) $body['metadata']['recurring_attempt_id'], 'pay-timeout-replay'));
        });
        $recurring = $service($yoo, $now)['service'];
        $first = $recurring->run();
        $test->assertSame(1, $first['errors']);
        $test->assertSame(RecurringBillingService::PROCESSING, (string) $data['pdo']->query('SELECT state FROM renewal_attempts')->fetchColumn());
        $now += 61;
        $second = $recurring->run();
        $test->assertSame(1, $second['succeeded']);
        $calls = $yoo->transport->calls();
        $test->assertCount(2, $calls);
        $test->assertSame($calls[0]['idempotency_key_hash'], $calls[1]['idempotency_key_hash']);
        $test->assertSame(1, (int) $data['pdo']->query('SELECT COUNT(*) FROM economic_actions')->fetchColumn());
    });

    $suite->test('T20-LOCAL-CRASH provider success before local finalize recovers with one business effect', static function (TestContext $test) use ($fixture, $seedPolicy, $service, $payment, $jsonResponse): void {
        $now = strtotime('2026-08-28 10:00:00');
        $data = $fixture($test, $now);
        $seedPolicy($data, $now, 'crash');
        $yoo = new FakeYooKassa();
        for ($index = 0; $index < 2; $index++) {
            $yoo->recurring(static function (string $method, string $url, array $headers, array $body) use ($payment, $jsonResponse): array {
                return $jsonResponse($payment((string) $body['metadata']['recurring_attempt_id'], 'pay-local-crash'));
            });
        }
        $crashOnce = true;
        $bundle = $service($yoo, $now, static function (string $point) use (&$crashOnce): void {
            if ($point === 'after_provider_effect' && $crashOnce) {
                $crashOnce = false;
                throw new RuntimeException('local crash after provider success');
            }
        });
        $test->assertSame(1, $bundle['service']->run()['errors']);
        $now += 61;
        $test->assertSame(1, $bundle['service']->run()['succeeded']);
        $test->assertSame(1, (int) $data['pdo']->query('SELECT COUNT(*) FROM economic_actions')->fetchColumn());
        $test->assertSame(RecurringBillingService::SUCCEEDED, (string) $data['pdo']->query('SELECT state FROM renewal_attempts')->fetchColumn());
    });

    $suite->test('T20-INSUFFICIENT-FUNDS retry backoff succeeds once and notifications are durable', static function (TestContext $test) use ($fixture, $seedPolicy, $service, $payment, $jsonResponse): void {
        $now = strtotime('2026-08-28 10:00:00');
        $data = $fixture($test, $now);
        $seedPolicy($data, $now, 'retry');
        $yoo = new FakeYooKassa();
        $yoo->recurring(static function (string $method, string $url, array $headers, array $body) use ($payment, $jsonResponse): array {
            return $jsonResponse($payment((string) $body['metadata']['recurring_attempt_id'], 'pay-insufficient', 'canceled', 'insufficient_funds'));
        });
        $yoo->recurring(static function (string $method, string $url, array $headers, array $body) use ($payment, $jsonResponse): array {
            return $jsonResponse($payment((string) $body['metadata']['recurring_attempt_id'], 'pay-retry-success'));
        });
        $bundle = $service($yoo, $now);
        $first = $bundle['service']->run();
        $test->assertSame(1, $first['retryable_failed']);
        $states = $data['pdo']->query('SELECT state FROM renewal_attempts ORDER BY attempt_number')->fetchAll(PDO::FETCH_COLUMN);
        $test->assertSame([RecurringBillingService::RETRYABLE_FAILED, RecurringBillingService::RETRY], $states);
        $now += 3599;
        $test->assertSame(0, $bundle['service']->run()['processed']);
        $now += 2;
        $test->assertSame(1, $bundle['service']->run()['succeeded']);
        $bundle['telegram']->reply('sendMessage', ['message_id' => 7001])->reply('sendMessage', ['message_id' => 7002]);
        $notifications = $bundle['outbox']->run();
        $test->assertSame(2, $notifications['processed']);
        $test->assertSame(2, (int) $data['pdo']->query('SELECT COUNT(*) FROM renewal_notification_outbox WHERE status="done"')->fetchColumn());
        $test->assertSame(1, (int) $data['pdo']->query('SELECT COUNT(*) FROM economic_actions')->fetchColumn());
    });

    $suite->test('T20-RECONCILIATION pending provider payment is finalized by later GET without a second charge', static function (TestContext $test) use ($fixture, $seedPolicy, $service, $payment, $jsonResponse): void {
        $now = strtotime('2026-08-28 10:00:00');
        $data = $fixture($test, $now);
        $seedPolicy($data, $now, 'pending');
        $yoo = new FakeYooKassa();
        $yoo->recurring(static function (string $method, string $url, array $headers, array $body) use ($payment, $jsonResponse): array {
            return $jsonResponse($payment((string) $body['metadata']['recurring_attempt_id'], 'pay-pending', 'pending'));
        });
        $bundle = $service($yoo, $now);
        $test->assertSame(1, $bundle['service']->run()['pending']);
        $attemptId = (string) $data['pdo']->query('SELECT id FROM renewal_attempts')->fetchColumn();
        $yoo->payment($payment($attemptId, 'pay-pending', 'succeeded'));
        $now += 61;
        $test->assertSame(1, $bundle['service']->run()['succeeded']);
        $calls = $yoo->transport->calls();
        $test->assertSame('POST', $calls[0]['method']);
        $test->assertSame('GET', $calls[1]['method']);
        $test->assertSame(1, (int) $data['pdo']->query('SELECT COUNT(*) FROM economic_actions')->fetchColumn());
    });

    $suite->test('T20-DUPLICATE-CALLBACK one recurring callback effect survives duplicate delivery', static function (TestContext $test) use ($fixture, $seedPolicy, $service, $payment): void {
        $now = strtotime('2026-08-28 10:00:00');
        $data = $fixture($test, $now);
        $ids = $seedPolicy($data, $now, 'callback');
        $attemptId = '00000000-0000-4000-8000-000000002020';
        $data['pdo']->prepare(
            'INSERT INTO renewal_attempts
             (id,renewal_cycle_key,policy_id,mandate_id,subscription_id,expected_amount,currency,provider,provider_payment_id,state,attempt_number,idempotency_key,scheduled_at,available_at,lease_until,created_at,updated_at)
             VALUES (?,"callback-cycle",?,?,?,100,"RUB","yookassa","pay-callback","PROCESSING",1,"callback-idempotency",?,?,?, ?,?)'
        )->execute([$attemptId, $ids['policy_id'], $ids['mandate_id'], $data['subscription_id'], date('Y-m-d H:i:s', $now), date('Y-m-d H:i:s', $now), date('Y-m-d H:i:s', $now + 60), date('Y-m-d H:i:s', $now), date('Y-m-d H:i:s', $now)]);
        $verifiedPayment = $payment($attemptId, 'pay-callback');
        $verifiedPayment['payment_method'] = ['card' => ['first6' => '555555', 'last4' => '4477']];
        $yoo = (new FakeYooKassa())->payment($verifiedPayment);
        $bundle = $service($yoo, $now);
        $payments = new PaymentService(yooKassa: $yoo->gateway, recurringBilling: $bundle['service']);
        $notification = ['event' => 'payment.succeeded', 'object' => ['id' => 'pay-callback', 'metadata' => ['recurring_attempt_id' => $attemptId]]];
        $payments->acceptYooKassaWebhook($notification);
        $payments->acceptYooKassaWebhook($notification);
        $test->assertSame(RecurringBillingService::SUCCEEDED, (string) $data['pdo']->query('SELECT state FROM renewal_attempts')->fetchColumn());
        $test->assertSame(1, (int) $data['pdo']->query('SELECT COUNT(*) FROM webhook_events')->fetchColumn());
        $test->assertSame(1, (int) $data['pdo']->query('SELECT COUNT(*) FROM economic_actions')->fetchColumn());
        $test->assertCount(1, $yoo->transport->calls());
        $webhookEvidence = $data['pdo']->query('SELECT payload,provider_payload FROM webhook_events')->fetch(PDO::FETCH_ASSOC);
        $test->assertFalse(str_contains((string) $webhookEvidence['payload'] . (string) $webhookEvidence['provider_payload'], '555555'));
    });

    $suite->test('T20-REFUND-CHARGEBACK events disable renewal without silently shortening entitlement', static function (TestContext $test) use ($fixture, $seedPolicy, $service): void {
        $now = strtotime('2026-08-28 10:00:00');
        $data = $fixture($test, $now);
        $ids = $seedPolicy($data, $now, 'reversal');
        $attemptId = '00000000-0000-4000-8000-000000002021';
        $data['pdo']->prepare(
            'INSERT INTO renewal_attempts
             (id,renewal_cycle_key,policy_id,mandate_id,subscription_id,expected_amount,currency,provider,provider_payment_id,state,attempt_number,idempotency_key,scheduled_at,available_at,provider_state,financial_state,finalized_at,succeeded_at,created_at,updated_at)
             VALUES (?,"reversal-cycle",?,?,?,100,"RUB","yookassa","pay-reversal","SUCCEEDED",1,"reversal-idempotency",?, ?,"succeeded","SETTLED",?,?,?,?)'
        )->execute([$attemptId, $ids['policy_id'], $ids['mandate_id'], $data['subscription_id'], date('Y-m-d H:i:s', $now), date('Y-m-d H:i:s', $now), date('Y-m-d H:i:s', $now), date('Y-m-d H:i:s', $now), date('Y-m-d H:i:s', $now), date('Y-m-d H:i:s', $now)]);
        $before = (string) $data['pdo']->query('SELECT expires_at FROM subscriptions')->fetchColumn();
        $yoo = (new FakeYooKassa())->refund([
            'id' => 'refund-t20',
            'status' => 'succeeded',
            'payment_id' => 'pay-reversal',
            'amount' => ['value' => '100.00', 'currency' => 'RUB'],
            'created_at' => '2026-08-28T11:00:00+03:00',
        ]);
        $bundle = $service($yoo, $now);
        $payments = new PaymentService(yooKassa: $yoo->gateway, recurringBilling: $bundle['service']);
        $payments->acceptYooKassaWebhook(['event' => 'refund.succeeded', 'object' => ['id' => 'refund-t20', 'payment_id' => 'pay-reversal']]);
        $test->assertSame(RecurringBillingService::FINANCIAL_REFUNDED, (string) $data['pdo']->query('SELECT financial_state FROM renewal_attempts')->fetchColumn());
        $test->assertSame(0, (int) $data['pdo']->query('SELECT enabled FROM subscription_renewal_policies')->fetchColumn());
        $test->assertSame($before, (string) $data['pdo']->query('SELECT expires_at FROM subscriptions')->fetchColumn());
        $test->assertTrue($bundle['service']->recordFinancialEvent($attemptId, 'chargeback', 'chargeback-t20', 100, 'RUB', '2026-08-28 12:00:00'));
        $test->assertSame(RecurringBillingService::FINANCIAL_CHARGEBACK, (string) $data['pdo']->query('SELECT financial_state FROM renewal_attempts')->fetchColumn());
        $test->assertSame(RecurringBillingService::MANDATE_REVOKED, (string) $data['pdo']->query('SELECT status FROM recurring_mandates')->fetchColumn());
        $test->assertSame(2, (int) $data['pdo']->query('SELECT COUNT(*) FROM recurring_financial_events')->fetchColumn());
    });

    $suite->test('T20-GRACE expiry waits through active policy then revokes after grace closes', static function (TestContext $test) use ($fixture, $seedPolicy, $service): void {
        $now = strtotime('2026-08-28 10:00:00');
        $data = $fixture($test, $now);
        $seedPolicy($data, $now, 'grace');
        $yoo = new FakeYooKassa();
        $bundle = $service($yoo, $now);
        $provisioning = new ProvisioningService(clock: static function () use (&$now): int {
            return $now;
        });
        $test->assertSame(0, $provisioning->expireDue(), 'Active recurring grace must suppress revoke');
        $now += 259201;
        $bundle['service']->run();
        $test->assertSame(1, $provisioning->expireDue(), 'Expired grace must release subscription revoke');
        $test->assertSame('expired', (string) $data['pdo']->query('SELECT status FROM subscriptions')->fetchColumn());
        $test->assertCount(0, $yoo->transport->calls());
    });

    $suite->test('T20-COMPAT existing hard user delete removes recurring foreign-key rows atomically', static function (TestContext $test) use ($fixture, $seedPolicy): void {
        $now = strtotime('2026-08-28 10:00:00');
        $data = $fixture($test, $now);
        $seedPolicy($data, $now, 'user-delete');
        (new SubscriptionAdminService())->deleteUser($data['user_id']);
        $test->assertSame(0, (int) $data['pdo']->query('SELECT COUNT(*) FROM users')->fetchColumn());
        $test->assertSame(0, (int) $data['pdo']->query('SELECT COUNT(*) FROM subscriptions')->fetchColumn());
        $test->assertSame(0, (int) $data['pdo']->query('SELECT COUNT(*) FROM recurring_mandates')->fetchColumn());
        $test->assertSame(0, (int) $data['pdo']->query('SELECT COUNT(*) FROM subscription_renewal_policies')->fetchColumn());
    });
};
