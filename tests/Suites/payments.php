<?php

declare(strict_types=1);

use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Domain\PromoCodeService;
use Vpn\Cabinet\Domain\ReferralService;
use Vpn\Cabinet\Payment\CatalogService;
use Vpn\Cabinet\Payment\DeviceUpgradeService;
use Vpn\Cabinet\Payment\EconomicActionService;
use Vpn\Cabinet\Payment\PaymentService;
use Vpn\Cabinet\Payment\SubscriptionRenewalService;
use Vpn\Cabinet\Payment\TrafficAddonService;
use Vpn\Cabinet\Payment\WebhookEventService;
use Vpn\Cabinet\Payment\WebhookLeaseBusy;
use Vpn\Cabinet\Payment\WebhookPermanentFailure;
use Vpn\Cabinet\Payment\WebhookProcessingCrash;
use Vpn\Cabinet\Payment\WebhookRetryableFailure;
use Vpn\Cabinet\Security\RateLimitExceeded;
use Vpn\Cabinet\Security\WebhookRequestGuard;
use Vpn\Cabinet\Tests\Fakes\FakeCryptoPay;
use Vpn\Cabinet\Tests\Fakes\FakeSmtp;
use Vpn\Cabinet\Tests\Fakes\FakeTelegram;
use Vpn\Cabinet\Tests\Fakes\FakeThreeXUi;
use Vpn\Cabinet\Tests\Fakes\FakeYooKassa;
use Vpn\Cabinet\Tests\Framework\TestContext;
use Vpn\Cabinet\Tests\Framework\TestSuite;
use Vpn\Cabinet\Tests\Support\TestDatabase;
use Vpn\Cabinet\Vpn\ProvisioningService;
use Vpn\Cabinet\Vpn\SubscriptionAdminService;

return static function (TestSuite $suite): void {
    $seedOrder = static function (TestContext $test, string $provider, string $externalId, string $publicId = 'order-fixture-1'): array {
        $pdo = TestDatabase::sqlite($test);
        $pdo->prepare('INSERT INTO users (telegram_id,username,first_name,receipt_email) VALUES (?,?,?,?)')
            ->execute([910001, 'payment_fixture', 'Payment', 'receipt@example.test']);
        $userId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO plans (code,name,duration_days,price_rub,price_crypto,crypto_asset,device_limit,traffic_gb,is_active) VALUES (?,?,?,?,?,?,?,?,1)')
            ->execute(['fixture', 'Fixture plan', 30, 100, 2, 'USDT', 2, 50]);
        $planId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO vpn_nodes (name,base_url,api_mode,verify_tls,is_active) VALUES (?,?,?,?,1)')
            ->execute(['Fixture node', 'https://panel.example.test', 'auto', 1]);
        $nodeId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO plan_targets (plan_id,node_id,inbound_ids) VALUES (?,?,?)')
            ->execute([$planId, $nodeId, '[7]']);
        $pdo->prepare(
            'INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,external_id,idempotency_key,expires_at)
             VALUES (?,?,?,?,?,? ,"pending",?,?,?)'
        )->execute([$publicId, $userId, $planId, $provider, $provider === 'cryptopay' ? 2 : 100, $provider === 'cryptopay' ? 'USDT' : 'RUB', $externalId, '00000000-0000-4000-8000-000000000001', '2026-08-28 12:00:00']);
        return ['pdo' => $pdo, 'order_id' => (int) $pdo->lastInsertId(), 'public_id' => $publicId];
    };

    $service = static function (
        FakeYooKassa $yoo,
        FakeCryptoPay $crypto,
        FakeThreeXUi $node,
        FakeTelegram $telegram,
        ?WebhookEventService $events = null,
        ?callable $faultInjector = null,
    ): PaymentService {
        $telegram->reply('sendMessage', ['message_id' => 501]);
        $provisioning = new ProvisioningService($telegram->api, static fn (array $target): FakeThreeXUi => $node);
        return new PaymentService(
            cryptoPay: $crypto->gateway,
            yooKassa: $yoo->gateway,
            referrals: new ReferralService(),
            provisioning: $provisioning,
            webhookEvents: $events ?? new WebhookEventService(),
            webhookFaultInjector: $faultInjector,
        );
    };

    $yooPayload = static fn (string $externalId, string $publicId, string $status = 'succeeded'): array => [
        'id' => $externalId,
        'status' => $status,
        'paid' => $status === 'succeeded',
        'metadata' => ['order_id' => $publicId],
        'amount' => ['value' => '100.00', 'currency' => 'RUB'],
    ];

    $suite->test('PAY-WEBHOOK-DUPLICATE YooKassa terminal duplicate has one DB and remote effect', static function (TestContext $test) use ($seedOrder, $service, $yooPayload): void {
        $fixture = $seedOrder($test, 'yookassa', 'yk-duplicate');
        $yoo = new FakeYooKassa();
        $crypto = new FakeCryptoPay();
        $node = new FakeThreeXUi();
        $telegram = new FakeTelegram();
        $yoo->payment($yooPayload('yk-duplicate', $fixture['public_id']));
        $payments = $service($yoo, $crypto, $node, $telegram);
        $notification = ['event' => 'payment.succeeded', 'object' => ['id' => 'yk-duplicate']];
        $payments->acceptYooKassaWebhook($notification);
        $payments->acceptYooKassaWebhook($notification);
        $test->assertSame('paid', (string) $fixture['pdo']->query('SELECT status FROM orders')->fetchColumn());
        $test->assertSame(1, (int) $fixture['pdo']->query('SELECT COUNT(*) FROM webhook_events WHERE processed_at IS NOT NULL')->fetchColumn());
        $test->assertSame(1, (int) $fixture['pdo']->query('SELECT COUNT(*) FROM subscriptions')->fetchColumn());
        $test->assertCount(1, $node->calls(), 'Duplicate webhook called 3X-UI more than once');
        $test->assertCount(1, $yoo->transport->calls(), 'Duplicate webhook re-fetched YooKassa');
    });

    $suite->test('PAY-CRYPTO-DUPLICATE raw-body HMAC and duplicate event are idempotent', static function (TestContext $test) use ($seedOrder, $service): void {
        $fixture = $seedOrder($test, 'cryptopay', 'cp-duplicate', 'order-fixture-crypto');
        $yoo = new FakeYooKassa();
        $crypto = new FakeCryptoPay();
        $node = new FakeThreeXUi();
        $telegram = new FakeTelegram();
        $payments = $service($yoo, $crypto, $node, $telegram);
        $body = json_encode([
            'update_id' => 8001,
            'update_type' => 'invoice_paid',
            'payload' => [
                'invoice_id' => 'cp-duplicate',
                'status' => 'paid',
                'asset' => 'USDT',
                'amount' => '2',
                'payload' => $fixture['public_id'],
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $secret = hash('sha256', (string) Config::get('cryptopay.token'), true);
        $signature = hash_hmac('sha256', $body, $secret);
        $payments->acceptCryptoWebhook($body, $signature);
        $payments->acceptCryptoWebhook($body, $signature);
        $test->assertSame('paid', (string) $fixture['pdo']->query('SELECT status FROM orders')->fetchColumn());
        $test->assertSame(1, (int) $fixture['pdo']->query('SELECT COUNT(*) FROM webhook_events')->fetchColumn());
        $test->assertCount(1, $node->calls(), 'Duplicate Crypto Pay event called 3X-UI more than once');
    });

    $suite->test('T09-YOOKASSA-CANCELED verified canceled state finalizes without fulfilment', static function (TestContext $test) use ($seedOrder, $service, $yooPayload): void {
        $fixture = $seedOrder($test, 'yookassa', 'yk-canceled', 'order-fixture-canceled');
        $yoo = (new FakeYooKassa())->payment($yooPayload('yk-canceled', $fixture['public_id'], 'canceled'));
        $node = new FakeThreeXUi();
        $service($yoo, new FakeCryptoPay(), $node, new FakeTelegram())
            ->acceptYooKassaWebhook(['event' => 'payment.canceled', 'object' => ['id' => 'yk-canceled']]);
        $test->assertSame('canceled', (string) $fixture['pdo']->query('SELECT status FROM orders')->fetchColumn());
        $event = $fixture['pdo']->query('SELECT state,provider_state,finalized_at FROM webhook_events')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame(WebhookEventService::FINALIZED, (string) $event['state']);
        $test->assertSame('canceled', (string) $event['provider_state']);
        $test->assertTrue((string) $event['finalized_at'] !== '');
        $test->assertCount(0, $node->calls());
        $test->assertSame(0, (int) $fixture['pdo']->query('SELECT COUNT(*) FROM subscriptions')->fetchColumn());
    });

    $suite->test('PAY-INVALID invalid Crypto Pay signature has no DB or remote side effect', static function (TestContext $test) use ($seedOrder, $service): void {
        $fixture = $seedOrder($test, 'cryptopay', 'cp-invalid', 'order-fixture-invalid');
        $yoo = new FakeYooKassa();
        $crypto = new FakeCryptoPay();
        $node = new FakeThreeXUi();
        $telegram = new FakeTelegram();
        $payments = $service($yoo, $crypto, $node, $telegram);
        $test->expectException(RuntimeException::class, static fn () => $payments->acceptCryptoWebhook('{"update_type":"invoice_paid"}', 'invalid'), 'подпись');
        $test->assertSame('pending', (string) $fixture['pdo']->query('SELECT status FROM orders')->fetchColumn());
        $test->assertSame(0, (int) $fixture['pdo']->query('SELECT COUNT(*) FROM webhook_events')->fetchColumn());
        $test->assertCount(0, $node->calls());
    });

    $suite->test('T09-PENDING-TERMINAL non-terminal observation does not swallow a later terminal state', static function (TestContext $test) use ($seedOrder, $service, $yooPayload): void {
        $fixture = $seedOrder($test, 'yookassa', 'yk-state', 'order-fixture-state');
        $yoo = new FakeYooKassa();
        $crypto = new FakeCryptoPay();
        $node = new FakeThreeXUi();
        $telegram = new FakeTelegram();
        $yoo->payment($yooPayload('yk-state', $fixture['public_id'], 'pending'));
        $yoo->payment($yooPayload('yk-state', $fixture['public_id'], 'succeeded'));
        $payments = $service($yoo, $crypto, $node, $telegram);
        $notification = ['event' => 'payment.succeeded', 'object' => ['id' => 'yk-state']];
        $test->expectException(WebhookRetryableFailure::class, static fn () => $payments->acceptYooKassaWebhook($notification), 'non-terminal');
        $payments->acceptYooKassaWebhook($notification);
        $test->assertSame('paid', (string) $fixture['pdo']->query('SELECT status FROM orders')->fetchColumn(), 'Pending observation swallowed later terminal provider state');
        $test->assertCount(1, $node->calls(), 'Terminal transition must provision exactly once');
        $event = $fixture['pdo']->query('SELECT state,attempts,provider_state,finalized_at FROM webhook_events')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame(WebhookEventService::FINALIZED, (string) $event['state']);
        $test->assertSame(2, (int) $event['attempts']);
        $test->assertSame('succeeded', (string) $event['provider_state']);
        $test->assertTrue((string) $event['finalized_at'] !== '');
    });

    $suite->test('T09-LEGACY-STALE-CLAIM old unprocessed claim is recoverable by lease takeover', static function (TestContext $test) use ($seedOrder, $service, $yooPayload): void {
        $fixture = $seedOrder($test, 'yookassa', 'yk-stale', 'order-fixture-stale');
        $fixture['pdo']->prepare('INSERT INTO webhook_events (provider,event_key,payload,processed_at,created_at) VALUES (?,?,?,?,?)')
            ->execute(['yookassa', 'payment.succeeded:yk-stale', '{}', null, '2026-08-26 10:00:00']);
        $yoo = new FakeYooKassa();
        $crypto = new FakeCryptoPay();
        $node = new FakeThreeXUi();
        $telegram = new FakeTelegram();
        $yoo->payment($yooPayload('yk-stale', $fixture['public_id']));
        $payments = $service($yoo, $crypto, $node, $telegram);
        $payments->acceptYooKassaWebhook(['event' => 'payment.succeeded', 'object' => ['id' => 'yk-stale']]);
        $test->assertSame('paid', (string) $fixture['pdo']->query('SELECT status FROM orders')->fetchColumn(), 'Stale claim permanently suppresses terminal webhook');
        $test->assertCount(1, $node->calls(), 'Recovered stale claim must provision once');
        $test->assertSame(WebhookEventService::FINALIZED, (string) $fixture['pdo']->query('SELECT state FROM webhook_events')->fetchColumn());
    });

    $suite->test('T09-SCHEMA-LOCAL unknown YooKassa id is rejected before event storage or provider call', static function (TestContext $test) use ($seedOrder, $service, $yooPayload): void {
        $fixture = $seedOrder($test, 'yookassa', 'yk-known', 'order-fixture-known');
        $yoo = (new FakeYooKassa())->payment($yooPayload('yk-unknown', 'unknown-order'));
        $payments = $service($yoo, new FakeCryptoPay(), new FakeThreeXUi(), new FakeTelegram());
        $test->expectException(
            WebhookPermanentFailure::class,
            static fn () => $payments->acceptYooKassaWebhook(['event' => 'payment.succeeded', 'object' => ['id' => 'yk-unknown']]),
            'не найден',
        );
        $test->assertSame(0, (int) $fixture['pdo']->query('SELECT COUNT(*) FROM webhook_events')->fetchColumn());
        $test->assertCount(0, $yoo->transport->calls());
    });

    $suite->test('T09-SCHEMA malformed YooKassa notification is rejected before storage and verification', static function (TestContext $test) use ($seedOrder, $service): void {
        $fixture = $seedOrder($test, 'yookassa', 'yk-schema', 'order-fixture-schema');
        $yoo = new FakeYooKassa();
        $payments = $service($yoo, new FakeCryptoPay(), new FakeThreeXUi(), new FakeTelegram());
        $test->expectException(
            WebhookPermanentFailure::class,
            static fn () => $payments->acceptYooKassaWebhook(['event' => 'payment.succeeded', 'object' => ['id' => []]]),
            'payment id',
        );
        $test->assertSame('pending', (string) $fixture['pdo']->query('SELECT status FROM orders')->fetchColumn());
        $test->assertSame(0, (int) $fixture['pdo']->query('SELECT COUNT(*) FROM webhook_events')->fetchColumn());
        $test->assertCount(0, $yoo->transport->calls());
    });

    $suite->test('T09-FAILED verified provider mismatch is terminal and has no fulfilment side effect', static function (TestContext $test) use ($seedOrder, $service, $yooPayload): void {
        $fixture = $seedOrder($test, 'yookassa', 'yk-provider-mismatch', 'order-provider-mismatch');
        $payment = $yooPayload('yk-provider-mismatch', 'different-order');
        $yoo = (new FakeYooKassa())->payment($payment);
        $node = new FakeThreeXUi();
        $payments = $service($yoo, new FakeCryptoPay(), $node, new FakeTelegram());
        $notification = ['event' => 'payment.succeeded', 'object' => ['id' => 'yk-provider-mismatch']];
        $test->expectException(WebhookPermanentFailure::class, static fn () => $payments->acceptYooKassaWebhook($notification), 'Metadata');
        $payments->acceptYooKassaWebhook($notification);
        $event = $fixture['pdo']->query('SELECT state,attempts,last_error,finalized_at FROM webhook_events')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame(WebhookEventService::FAILED, (string) $event['state']);
        $test->assertSame(1, (int) $event['attempts']);
        $test->assertContains('Metadata', (string) $event['last_error']);
        $test->assertTrue((string) $event['finalized_at'] !== '');
        $test->assertSame('pending', (string) $fixture['pdo']->query('SELECT status FROM orders')->fetchColumn());
        $test->assertCount(1, $yoo->transport->calls());
        $test->assertCount(0, $node->calls());
    });

    $suite->test('T09-PROVIDER-BUDGET exhausted request budget makes the event retryable without outbound calls', static function (TestContext $test) use ($seedOrder, $service, $yooPayload): void {
        $fixture = $seedOrder($test, 'yookassa', 'yk-budget', 'order-fixture-budget');
        $yoo = (new FakeYooKassa())->payment($yooPayload('yk-budget', $fixture['public_id']));
        Config::set('webhooks.provider_call_budget', 0);
        try {
            $payments = $service($yoo, new FakeCryptoPay(), new FakeThreeXUi(), new FakeTelegram());
            $test->expectException(
                RuntimeException::class,
                static fn () => $payments->acceptYooKassaWebhook(['event' => 'payment.succeeded', 'object' => ['id' => 'yk-budget']]),
                'provider-call budget',
            );
        } finally {
            Config::set('webhooks.provider_call_budget', 1);
        }
        $test->assertCount(0, $yoo->transport->calls());
        $event = $fixture['pdo']->query('SELECT state,attempts,last_error FROM webhook_events')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame(WebhookEventService::RETRYABLE, (string) $event['state']);
        $test->assertSame(1, (int) $event['attempts']);
        $test->assertContains('provider-call budget', (string) $event['last_error']);
    });

    $suite->test('T09-CRASH-AFTER-CLAIM stale RECEIVED lease is reclaimed and finalized', static function (TestContext $test) use ($seedOrder, $service, $yooPayload): void {
        $fixture = $seedOrder($test, 'yookassa', 'yk-crash-claim', 'order-crash-claim');
        $now = strtotime('2026-08-27 12:00:00');
        $events = new WebhookEventService(static function () use (&$now): int {
            return $now;
        });
        $crashingYoo = (new FakeYooKassa())->payment($yooPayload('yk-crash-claim', $fixture['public_id']));
        $crashing = $service(
            $crashingYoo,
            new FakeCryptoPay(),
            new FakeThreeXUi(),
            new FakeTelegram(),
            $events,
            static function (string $point): void {
                if ($point === 'after_claim') {
                    throw new WebhookProcessingCrash('Synthetic crash after claim');
                }
            },
        );
        $notification = ['event' => 'payment.succeeded', 'object' => ['id' => 'yk-crash-claim']];
        $test->expectException(WebhookProcessingCrash::class, static fn () => $crashing->acceptYooKassaWebhook($notification));
        $event = $events->find('yookassa', 'payment.succeeded:yk-crash-claim');
        $test->assertSame(WebhookEventService::RECEIVED, (string) $event['state']);
        $test->assertTrue((string) $event['lease_token'] !== '');
        $test->assertCount(0, $crashingYoo->transport->calls());

        $busyYoo = (new FakeYooKassa())->payment($yooPayload('yk-crash-claim', $fixture['public_id']));
        $busy = $service($busyYoo, new FakeCryptoPay(), new FakeThreeXUi(), new FakeTelegram(), $events);
        $test->expectException(WebhookLeaseBusy::class, static fn () => $busy->acceptYooKassaWebhook($notification), 'lease');
        $test->assertCount(0, $busyYoo->transport->calls());

        $now += 61;
        $healthyYoo = (new FakeYooKassa())->payment($yooPayload('yk-crash-claim', $fixture['public_id']));
        $healthyNode = new FakeThreeXUi();
        $service($healthyYoo, new FakeCryptoPay(), $healthyNode, new FakeTelegram(), $events)
            ->acceptYooKassaWebhook($notification);
        $event = $events->find('yookassa', 'payment.succeeded:yk-crash-claim');
        $test->assertSame(WebhookEventService::FINALIZED, (string) $event['state']);
        $test->assertSame(2, (int) $event['attempts']);
        $test->assertCount(1, $healthyYoo->transport->calls());
        $test->assertCount(1, $healthyNode->calls());
    });

    $suite->test('T09-CRASH-AFTER-VERIFICATION resumes stored provider payload without a second GET', static function (TestContext $test) use ($seedOrder, $service, $yooPayload): void {
        $fixture = $seedOrder($test, 'yookassa', 'yk-crash-verify', 'order-crash-verify');
        $now = strtotime('2026-08-27 13:00:00');
        $events = new WebhookEventService(static function () use (&$now): int {
            return $now;
        });
        $firstYoo = (new FakeYooKassa())->payment($yooPayload('yk-crash-verify', $fixture['public_id']));
        $crashing = $service(
            $firstYoo,
            new FakeCryptoPay(),
            new FakeThreeXUi(),
            new FakeTelegram(),
            $events,
            static function (string $point): void {
                if ($point === 'after_external_verification') {
                    throw new WebhookProcessingCrash('Synthetic crash after external verification');
                }
            },
        );
        $notification = ['event' => 'payment.succeeded', 'object' => ['id' => 'yk-crash-verify']];
        $test->expectException(WebhookProcessingCrash::class, static fn () => $crashing->acceptYooKassaWebhook($notification));
        $test->assertSame(WebhookEventService::VERIFIED, (string) $events->find('yookassa', 'payment.succeeded:yk-crash-verify')['state']);
        $test->assertCount(1, $firstYoo->transport->calls());

        $now += 61;
        $secondYoo = new FakeYooKassa();
        $healthyNode = new FakeThreeXUi();
        $service($secondYoo, new FakeCryptoPay(), $healthyNode, new FakeTelegram(), $events)
            ->acceptYooKassaWebhook($notification);
        $event = $events->find('yookassa', 'payment.succeeded:yk-crash-verify');
        $test->assertSame(WebhookEventService::FINALIZED, (string) $event['state']);
        $test->assertCount(0, $secondYoo->transport->calls(), 'Verified recovery spent another provider call');
        $test->assertCount(1, $healthyNode->calls());
    });

    $suite->test('T09-CRASH-AFTER-DB resumes PROCESSING without duplicate entitlement or provider call', static function (TestContext $test) use ($seedOrder, $service, $yooPayload): void {
        $fixture = $seedOrder($test, 'yookassa', 'yk-crash-db', 'order-crash-db');
        $now = strtotime('2026-08-27 14:00:00');
        $events = new WebhookEventService(static function () use (&$now): int {
            return $now;
        });
        $firstYoo = (new FakeYooKassa())->payment($yooPayload('yk-crash-db', $fixture['public_id']));
        $firstNode = new FakeThreeXUi();
        $crashing = $service(
            $firstYoo,
            new FakeCryptoPay(),
            $firstNode,
            new FakeTelegram(),
            $events,
            static function (string $point): void {
                if ($point === 'after_db_transition') {
                    throw new WebhookProcessingCrash('Synthetic crash after DB transition');
                }
            },
        );
        $notification = ['event' => 'payment.succeeded', 'object' => ['id' => 'yk-crash-db']];
        $test->expectException(WebhookProcessingCrash::class, static fn () => $crashing->acceptYooKassaWebhook($notification));
        $test->assertSame('paid', (string) $fixture['pdo']->query('SELECT status FROM orders')->fetchColumn());
        $test->assertSame(WebhookEventService::PROCESSING, (string) $events->find('yookassa', 'payment.succeeded:yk-crash-db')['state']);
        $test->assertSame(1, (int) $fixture['pdo']->query('SELECT COUNT(*) FROM subscriptions')->fetchColumn());
        $test->assertCount(1, $firstNode->calls());

        $now += 61;
        $secondYoo = new FakeYooKassa();
        $secondNode = new FakeThreeXUi();
        $service($secondYoo, new FakeCryptoPay(), $secondNode, new FakeTelegram(), $events)
            ->acceptYooKassaWebhook($notification);
        $test->assertSame(WebhookEventService::FINALIZED, (string) $events->find('yookassa', 'payment.succeeded:yk-crash-db')['state']);
        $test->assertSame(1, (int) $fixture['pdo']->query('SELECT COUNT(*) FROM subscriptions')->fetchColumn());
        $test->assertCount(0, $secondYoo->transport->calls());
        $test->assertCount(0, $secondNode->calls(), 'Recovered DB transition repeated remote provisioning');
    });

    $suite->test('T09-CATALOG crash between ticket and order update recovers one fulfilment', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (910701,'catalog_fixture','Catalog')");
        $pdo->exec("INSERT INTO catalog_products (code,name,item_type,price_rub,is_active) VALUES ('catalog-fixture','Catalog fixture','service',500,1)");
        $pdo->exec("INSERT INTO catalog_orders (public_id,user_id,product_code,provider,amount,currency,status,external_id,idempotency_key) VALUES ('catalog-order-1',1,'catalog-fixture','yookassa',500,'RUB','pending','catalog-ext-1','00000000-0000-4000-8000-000000000701')");
        $catalog = new CatalogService();
        $order = $catalog->findByExternal('yookassa', 'catalog-ext-1') ?? throw new RuntimeException('Catalog fixture missing');
        $pdo->exec("CREATE TRIGGER t09_catalog_fail_paid BEFORE UPDATE OF status ON catalog_orders WHEN NEW.status='paid' BEGIN SELECT RAISE(ABORT,'synthetic catalog crash'); END");
        $test->expectException(PDOException::class, static fn () => $catalog->complete($order, ['status' => 'succeeded']), 'synthetic catalog crash');
        $test->assertSame('processing', (string) $pdo->query("SELECT status FROM catalog_orders WHERE public_id='catalog-order-1'")->fetchColumn());
        $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM tickets WHERE source_catalog_order_id='catalog-order-1'")->fetchColumn());
        $pdo->exec('DROP TRIGGER t09_catalog_fail_paid');
        $catalog->complete($order, ['status' => 'succeeded']);
        $test->assertSame('paid', (string) $pdo->query("SELECT status FROM catalog_orders WHERE public_id='catalog-order-1'")->fetchColumn());
        $test->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM tickets WHERE source_catalog_order_id='catalog-order-1'")->fetchColumn());
        $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM ticket_messages')->fetchColumn());
    });

    $suite->test('T09-REQUEST-GUARD enforces body and DB-backed source rate limits', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $now = strtotime('2026-08-27 15:00:00');
        $guard = new WebhookRequestGuard(static function () use (&$now): int {
            return $now;
        });
        Config::set('webhooks.max_body_bytes', 1024);
        Config::set('webhooks.rate_limit_source', 2);
        Config::set('webhooks.rate_limit_global', 100);
        Config::set('webhooks.rate_limit_window_seconds', 60);
        try {
            $guard->assertBodySize(str_repeat('x', 1024), 1024);
            $test->expectException(LengthException::class, static fn () => $guard->assertBodySize(str_repeat('x', 1025), 1025));
            $guard->consume('yookassa', '203.0.113.10');
            $guard->consume('yookassa', '203.0.113.10');
            $limited = $test->expectException(RateLimitExceeded::class, static fn () => $guard->consume('yookassa', '203.0.113.10'));
            $test->assertSame(60, $limited->retryAfter());
        } finally {
            Config::set('webhooks.max_body_bytes', 262144);
            Config::set('webhooks.rate_limit_source', 120);
            Config::set('webhooks.rate_limit_global', 3000);
            Config::set('webhooks.rate_limit_window_seconds', 60);
        }
        $test->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM webhook_rate_limits')->fetchColumn());
        $test->assertSame(3, (int) $pdo->query("SELECT attempts FROM webhook_rate_limits WHERE bucket_key<>'global'")->fetchColumn());
    });

    $suite->test('FAKES provider fixtures are stateful and never require external network', static function (TestContext $test): void {
        $smtp = new FakeSmtp();
        $smtp->send('recipient@example.test', 'Fixture', 'Synthetic body');
        $test->assertCount(1, $smtp->messages());
        $test->expectException(RuntimeException::class, static fn () => $smtp->send('not-an-email', 'Fixture', 'Body'));
    });

    $suite->test('T08-PERMISSION device action cannot target another user subscription', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (910101,'owner_fixture','Owner')");
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (910102,'attacker_fixture','Attacker')");
        $pdo->exec("INSERT INTO plans (code,name,duration_days,device_limit,traffic_gb,device_addon_enabled,device_price_rub,is_active) VALUES ('t08-owner','T08 owner',30,2,50,1,100,1)");
        $pdo->exec("INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,paid_at) VALUES ('t08-owner-order',1,1,'yookassa',100,'RUB','paid','00000000-0000-4000-8000-000000000101','2026-08-27 10:00:00')");
        $pdo->exec("INSERT INTO subscriptions (user_id,plan_id,source_order_id,status,subscription_token,device_limit,traffic_gb,starts_at,expires_at) VALUES (1,1,1,'active','t08-owner-token',2,50,'2026-08-27 10:00:00','2030-08-27 10:00:00')");
        $crypto = new FakeCryptoPay();
        $yoo = new FakeYooKassa();
        $service = new DeviceUpgradeService($crypto->gateway, $yoo->gateway);
        $test->expectException(RuntimeException::class, static fn () => $service->create(['id' => 2], 1, 1, 'yookassa'), 'не найдена');
        $test->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM device_upgrade_orders')->fetchColumn());
        $test->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM economic_actions')->fetchColumn());
        $test->assertCount(0, $yoo->transport->calls());
    });

    $suite->test('T08-COMPLETION different payable orders add and duplicate completion is a no-op', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (910301,'completion_fixture','Completion')");
        $pdo->exec("INSERT INTO plans (code,name,duration_days,device_limit,traffic_gb,is_active) VALUES ('t08-completion','T08 completion',30,2,100,1)");
        $pdo->exec("INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,paid_at) VALUES ('t08-completion-order',1,1,'yookassa',100,'RUB','paid','00000000-0000-4000-8000-000000000301','2026-08-27 10:00:00')");
        $pdo->exec("INSERT INTO subscriptions (user_id,plan_id,source_order_id,status,subscription_token,device_limit,traffic_gb,starts_at,expires_at) VALUES (1,1,1,'active','t08-completion-token',2,100,'2026-08-27 10:00:00','2030-01-01 10:00:00')");
        $deviceInsert = $pdo->prepare('INSERT INTO device_upgrade_orders (public_id,user_id,subscription_id,provider,quantity,target_limit,amount,currency,status,idempotency_key) VALUES (?,1,1,"yookassa",1,3,100,"RUB","pending",?)');
        $deviceInsert->execute(['device-complete-a', '00000000-0000-4000-8000-000000000302']);
        $deviceInsert->execute(['device-complete-b', '00000000-0000-4000-8000-000000000303']);
        $trafficInsert = $pdo->prepare('INSERT INTO traffic_addon_orders (public_id,user_id,subscription_id,plan_id,addon_type,provider,quantity,unit_gb,amount,currency,status,idempotency_key) VALUES (?,1,1,1,"traffic","yookassa",1,10,100,"RUB","pending",?)');
        $trafficInsert->execute(['traffic-complete-a', '00000000-0000-4000-8000-000000000304']);
        $trafficInsert->execute(['traffic-complete-b', '00000000-0000-4000-8000-000000000305']);
        $renewalInsert = $pdo->prepare('INSERT INTO subscription_renewal_orders (public_id,user_id,subscription_id,plan_id,provider,duration_days,amount,currency,status,idempotency_key) VALUES (?,1,1,1,"yookassa",30,100,"RUB","pending",?)');
        $renewalInsert->execute(['renew-complete-a', '00000000-0000-4000-8000-000000000306']);
        $renewalInsert->execute(['renew-complete-b', '00000000-0000-4000-8000-000000000307']);

        $device = new DeviceUpgradeService();
        foreach (['device-complete-a', 'device-complete-b', 'device-complete-a'] as $publicId) {
            $device->complete(['public_id' => $publicId], ['fixture' => $publicId]);
        }
        $traffic = new TrafficAddonService();
        foreach (['traffic-complete-a', 'traffic-complete-b', 'traffic-complete-a'] as $publicId) {
            $traffic->complete(['public_id' => $publicId], ['fixture' => $publicId]);
        }
        $renewal = new SubscriptionRenewalService();
        foreach (['renew-complete-a', 'renew-complete-b', 'renew-complete-a'] as $publicId) {
            $renewal->complete(['public_id' => $publicId], ['fixture' => $publicId]);
        }

        $subscription = $pdo->query('SELECT * FROM subscriptions WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        $test->assertSame(4, (int) $subscription['device_limit']);
        $test->assertSame(120, (int) $subscription['traffic_gb']);
        $test->assertSame(strtotime('2030-03-02 10:00:00'), strtotime((string) $subscription['expires_at']));
        $test->assertSame(6, (int) $subscription['entitlement_version']);
        $test->assertSame(6, (int) $pdo->query('SELECT COUNT(*) FROM economic_actions WHERE status="applied"')->fetchColumn());
        $test->assertSame(6, (int) $pdo->query('SELECT COUNT(*) FROM economic_action_outbox WHERE status="done"')->fetchColumn());
        $test->assertSame(6, (int) $pdo->query('SELECT (SELECT COUNT(*) FROM device_upgrade_orders WHERE status="paid")+(SELECT COUNT(*) FROM traffic_addon_orders WHERE status="paid")+(SELECT COUNT(*) FROM subscription_renewal_orders WHERE status="paid")')->fetchColumn());
    });

    $suite->test('T08-POST-COMMIT-RETRY paid source and local delta survive remote crash', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (910401,'crash_fixture','Crash')");
        $pdo->exec("INSERT INTO plans (code,name,duration_days,device_limit,traffic_gb,is_active) VALUES ('t08-crash','T08 crash',30,2,100,1)");
        $pdo->exec("INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,paid_at) VALUES ('t08-crash-order',1,1,'yookassa',100,'RUB','paid','00000000-0000-4000-8000-000000000401','2026-08-27 10:00:00')");
        $pdo->exec("INSERT INTO subscriptions (user_id,plan_id,source_order_id,status,subscription_token,device_limit,traffic_gb,starts_at,expires_at) VALUES (1,1,1,'active','t08-crash-token',2,100,'2026-08-27 10:00:00','2030-01-01 10:00:00')");
        $pdo->exec("INSERT INTO device_upgrade_orders (public_id,user_id,subscription_id,provider,quantity,target_limit,amount,currency,status,idempotency_key) VALUES ('device-crash',1,1,'yookassa',1,3,100,'RUB','pending','00000000-0000-4000-8000-000000000402')");
        $crashingActions = new EconomicActionService(static function (): void {
            throw new RuntimeException('Synthetic remote timeout after commit');
        });
        $crashing = new DeviceUpgradeService(
            subscriptions: new SubscriptionAdminService(),
            economicActions: $crashingActions,
        );
        $test->expectException(RuntimeException::class, static fn () => $crashing->complete(['public_id' => 'device-crash'], ['fixture' => 'paid']), 'Synthetic remote timeout');
        $test->assertSame('paid', (string) $pdo->query("SELECT status FROM device_upgrade_orders WHERE public_id='device-crash'")->fetchColumn());
        $test->assertSame(3, (int) $pdo->query('SELECT device_limit FROM subscriptions WHERE id=1')->fetchColumn());
        $test->assertSame('pending', (string) $pdo->query('SELECT status FROM economic_action_outbox')->fetchColumn());
        $pdo->exec('UPDATE economic_action_outbox SET available_at=CURRENT_TIMESTAMP');
        $remoteCalls = 0;
        $healthyActions = new EconomicActionService(static function () use (&$remoteCalls): void {
            $remoteCalls++;
        });
        $healthy = new DeviceUpgradeService(
            subscriptions: new SubscriptionAdminService(),
            economicActions: $healthyActions,
        );
        $healthy->complete(['public_id' => 'device-crash'], ['fixture' => 'retry']);
        $test->assertSame(1, $remoteCalls);
        $test->assertSame(3, (int) $pdo->query('SELECT device_limit FROM subscriptions WHERE id=1')->fetchColumn());
        $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM economic_actions')->fetchColumn());
        $test->assertSame('done', (string) $pdo->query('SELECT status FROM economic_action_outbox')->fetchColumn());
    });

    $suite->test('T08-PROMO extension uses the shared action ledger and cannot be redeemed twice', static function (TestContext $test): void {
        $pdo = TestDatabase::sqlite($test);
        $pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('t08_promo_admin','fixture','Promo Admin','owner',1)");
        $pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (910501,'promo_fixture','Promo')");
        $pdo->exec("INSERT INTO plans (code,name,duration_days,device_limit,traffic_gb,is_active) VALUES ('t08-promo','T08 promo',30,2,100,1)");
        $pdo->exec("INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,paid_at) VALUES ('t08-promo-order',1,1,'yookassa',100,'RUB','paid','00000000-0000-4000-8000-000000000501','2026-08-27 10:00:00')");
        $pdo->exec("INSERT INTO subscriptions (user_id,plan_id,source_order_id,status,subscription_token,device_limit,traffic_gb,starts_at,expires_at) VALUES (1,1,1,'active','t08-promo-token',2,100,'2026-08-27 10:00:00','2030-01-01 10:00:00')");
        $pdo->exec("INSERT INTO vpn_nodes (name,base_url,api_mode,verify_tls,is_active) VALUES ('Promo Node','https://panel.example.test','auto',1,1)");
        $pdo->exec("INSERT INTO plan_targets (plan_id,node_id,inbound_ids) VALUES (1,1,'[7]')");
        $promo = new PromoCodeService();
        $promo->createBatch(1, 1, 5, 1, 1, null, 'T08PROMO');
        $result = $promo->redeem(['id' => 1], 'T08PROMO', 'extend', 1);
        $test->assertSame(strtotime('2030-01-06 10:00:00'), strtotime((string) $result['expires_at']));
        $test->assertSame('promo', (string) $pdo->query('SELECT source_type FROM economic_actions')->fetchColumn());
        $test->assertSame(5, (int) $pdo->query('SELECT delta_value FROM economic_actions')->fetchColumn());
        $test->assertSame('active', (string) $pdo->query('SELECT status FROM promo_redemptions')->fetchColumn());
        $test->expectException(RuntimeException::class, static fn () => $promo->redeem(['id' => 1], 'T08PROMO', 'extend', 1));
        $test->assertSame(strtotime('2030-01-06 10:00:00'), strtotime((string) $pdo->query('SELECT expires_at FROM subscriptions WHERE id=1')->fetchColumn()));
        $test->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM economic_actions')->fetchColumn());
    });
};
