<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Payment;

use Closure;
use PDO;
use RuntimeException;
use Throwable;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;
use Vpn\Cabinet\Core\Logger;
use Vpn\Cabinet\Domain\ReferralService;
use Vpn\Cabinet\Operations\CorrelationContext;
use Vpn\Cabinet\Product\ProductEventService;
use Vpn\Cabinet\Product\ProductEventTaxonomy;
use Vpn\Cabinet\Vpn\ProvisioningService;

final class PaymentService
{
    private readonly ?Closure $webhookFaultInjector;

    public function __construct(
        private readonly CryptoPayGateway $cryptoPay = new CryptoPayGateway(),
        private readonly YooKassaGateway $yooKassa = new YooKassaGateway(),
        private readonly ReferralService $referrals = new ReferralService(),
        private readonly ProvisioningService $provisioning = new ProvisioningService(),
        private readonly DeviceUpgradeService $deviceUpgrades = new DeviceUpgradeService(),
        private readonly TrafficAddonService $trafficAddons = new TrafficAddonService(),
        private readonly CatalogService $catalog = new CatalogService(),
        private readonly SubscriptionRenewalService $renewals = new SubscriptionRenewalService(),
        private readonly PlanPeriodService $planPeriods = new PlanPeriodService(),
        private readonly WebhookEventService $webhookEvents = new WebhookEventService(),
        ?callable $webhookFaultInjector = null,
        private readonly ProductEventService $productEvents = new ProductEventService(),
        private readonly RecurringBillingService $recurringBilling = new RecurringBillingService(),
    ) {
        $this->webhookFaultInjector = $webhookFaultInjector !== null
            ? Closure::fromCallable($webhookFaultInjector)
            : null;
    }

    public function createOrder(array $user, int $planId, string $provider, ?string $periodKey = null): array
    {
        if (!in_array($provider, ['cryptopay', 'yookassa', 'referral_balance', 'free'], true)) {
            throw new RuntimeException('Неизвестный способ оплаты');
        }
        $plan = $this->activePlan($planId);
        $period = $this->planPeriods->resolve($plan, PlanPeriodService::PURCHASE, $periodKey);
        if ($provider === 'free') {
            return $this->createFreeOrder($user, $plan, $period);
        }
        if ((int) ($period['is_free'] ?? 0) === 1) {
            throw new RuntimeException('Этот срок подключается бесплатно. Выберите бесплатное подключение.');
        }
        if ($provider === 'referral_balance') {
            return $this->createReferralBalanceOrder($user, $plan, $period);
        }
        $amount = $provider === 'cryptopay' ? (float) $period['price_crypto'] : (float) $period['price_rub'];
        $currency = $provider === 'cryptopay' ? strtoupper((string) $period['crypto_asset']) : 'RUB';
        if ($amount <= 0) {
            throw new RuntimeException('Для тарифа не настроена цена этого способа оплаты');
        }

        $publicId = Id::uuid();
        $idempotency = Id::uuid();
        $pdo = Database::connection();
        $orderId = Database::transaction(static function (PDO $pdo) use ($publicId, $user, $plan, $provider, $amount, $currency, $idempotency, $period): int {
            $stmt = $pdo->prepare(
                'INSERT INTO orders (public_id, user_id, plan_id, provider, amount, currency, status, idempotency_key, correlation_id, expires_at)
                 VALUES (?, ?, ?, ?, ?, ?, "creating", ?, ?, ?)'
            );
            $stmt->execute([$publicId, $user['id'], $plan['id'], $provider, $amount, $currency, $idempotency, CorrelationContext::ensure(), Database::after('+1 hour')]);
            $orderId = (int) $pdo->lastInsertId();
            $pdo->prepare('INSERT INTO order_plan_periods (order_id,period_key,duration_days) VALUES (?,?,?)')
                ->execute([$orderId, $period['period_key'] !== '' ? $period['period_key'] : null, $period['duration_days']]);
            return $orderId;
        });
        $this->productEvents->recordForOrderSafely(ProductEventTaxonomy::CHECKOUT_STARTED, $orderId);
        $order = $this->findOrder($orderId) ?? throw new RuntimeException('Заказ не создан');
        $paymentPlan = array_merge($plan, [
            'duration_days' => (int) $period['duration_days'],
            'price_rub' => (float) $period['price_rub'],
            'price_crypto' => (float) $period['price_crypto'],
            'crypto_asset' => (string) $period['crypto_asset'],
        ]);

        try {
            if ($provider === 'cryptopay') {
                $providerPayment = $this->cryptoPay->createInvoice($order, $paymentPlan);
                $externalId = (string) ($providerPayment['invoice_id'] ?? '');
                $paymentUrl = (string) ($providerPayment['bot_invoice_url'] ?? $providerPayment['web_app_invoice_url'] ?? $providerPayment['mini_app_invoice_url'] ?? '');
            } else {
                $providerPayment = $this->yooKassa->createPayment($order, $paymentPlan, $user);
                $externalId = (string) ($providerPayment['id'] ?? '');
                $paymentUrl = (string) ($providerPayment['confirmation']['confirmation_url'] ?? '');
            }
            if ($externalId === '' || $paymentUrl === '') {
                throw new RuntimeException('Платежная система не вернула идентификатор или ссылку оплаты');
            }
            $stmt = $pdo->prepare('UPDATE orders SET status="pending", external_id=?, payment_url=?, provider_payload=? WHERE id=?');
            $stmt->execute([$externalId, $paymentUrl, json_encode($providerPayment, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $orderId]);
            $this->productEvents->recordForOrderSafely(
                ProductEventTaxonomy::PAYMENT_CREATED,
                $orderId,
                'checkout',
                ['payment_mode' => 'gateway'],
            );
        } catch (Throwable $exception) {
            $pdo->prepare('UPDATE orders SET status="failed", error_message=? WHERE id=?')->execute([$exception->getMessage(), $orderId]);
            throw $exception;
        }

        return $this->findOrder($orderId) ?? throw new RuntimeException('Заказ не найден');
    }

    private function createFreeOrder(array $user, array $plan, array $period): array
    {
        if ((int) ($period['is_free'] ?? 0) !== 1) {
            throw new RuntimeException('Бесплатное подключение для этого срока не включено.');
        }
        $publicId = Id::uuid();
        $payload = [
            'payment_method' => 'free',
            'paid_without_gateway' => true,
            'period_key' => (string) ($period['period_key'] ?? ''),
            'duration_days' => (int) $period['duration_days'],
        ];
        $orderId = Database::transaction(static function (PDO $pdo) use ($user, $plan, $period, $publicId, $payload): int {
            $userLock = $pdo->prepare(Database::forUpdate('SELECT id FROM users WHERE id=?'));
            $userLock->execute([(int) $user['id']]);
            if (!$userLock->fetchColumn()) {
                throw new RuntimeException('Пользователь не найден.');
            }
            $existing = $pdo->prepare(
                'SELECT id FROM orders WHERE user_id=? AND plan_id=? AND status="paid" AND provider_payload LIKE ? LIMIT 1'
            );
            $existing->execute([(int) $user['id'], (int) $plan['id'], '%"payment_method":"free"%']);
            if ($existing->fetchColumn()) {
                throw new RuntimeException('Бесплатное подключение этого тарифа уже использовано. Продлите действующую подписку.');
            }

            // provider оставляем совместимым со старым MySQL ENUM; фактический
            // бесплатный способ однозначно зафиксирован в provider_payload.
            $stmt = $pdo->prepare(
                'INSERT INTO orders
                 (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,correlation_id,provider_payload,paid_at,expires_at)
                 VALUES (?,?,?,"yookassa",0,"RUB","paid",?,?,?,?,?)'
            );
            $stmt->execute([
                $publicId,
                (int) $user['id'],
                (int) $plan['id'],
                Id::uuid(),
                CorrelationContext::ensure(),
                json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                Database::now(),
                Database::now(),
            ]);
            $orderId = (int) $pdo->lastInsertId();
            $pdo->prepare('INSERT INTO order_plan_periods (order_id,period_key,duration_days) VALUES (?,?,?)')
                ->execute([$orderId, $period['period_key'] !== '' ? $period['period_key'] : null, (int) $period['duration_days']]);
            return $orderId;
        });

        $this->recordImmediatePaidJourney($orderId, 'free');

        try {
            $this->provisioning->provisionOrder($orderId);
        } catch (Throwable $exception) {
            Logger::error('Free order provisioning failed', ['order_id' => $orderId, 'error' => $exception->getMessage()]);
        }
        $order = $this->findOrder($orderId) ?? throw new RuntimeException('Бесплатный заказ не найден.');
        $order['payment_url'] = $this->activationUrlForOrder($orderId, (string) $order['public_id']);
        return $order;
    }

    private function createReferralBalanceOrder(array $user, array $plan, array $period): array
    {
        if (!(bool) Config::get('referrals.enabled', true) || !(bool) Config::get('referrals.balance_payments_enabled', true)) {
            throw new RuntimeException('Оплата с реферального баланса сейчас недоступна.');
        }
        $amount = round((float) $period['price_rub'], 2);
        if ($amount <= 0) {
            throw new RuntimeException('Для тарифа не настроена цена в рублях.');
        }
        $this->referrals->ensureProfile((int) $user['id']);
        $publicId = Id::uuid();
        $payload = [
            'payment_method' => 'referral_balance',
            'balance_debit_rub' => $amount,
            'paid_without_gateway' => true,
        ];
        $orderId = Database::transaction(static function (PDO $pdo) use ($user, $plan, $period, $amount, $publicId, $payload): int {
            $profile = $pdo->prepare(Database::forUpdate('SELECT balance_rub,is_enabled FROM referral_profiles WHERE user_id=?'));
            $profile->execute([(int) $user['id']]);
            $balance = $profile->fetch(PDO::FETCH_ASSOC);
            if (!$balance || (int) $balance['is_enabled'] !== 1) {
                throw new RuntimeException('Реферальная программа недоступна.');
            }
            if ((float) $balance['balance_rub'] + 0.00001 < $amount) {
                throw new RuntimeException('Недостаточно средств на реферальном балансе.');
            }
            // В старых MySQL-установках provider ограничен ENUM. Технически
            // сохраняем совместимое значение, а фактический способ фиксируем в payload.
            $stmt = $pdo->prepare(
                'INSERT INTO orders
                 (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,correlation_id,provider_payload,paid_at,expires_at)
                 VALUES (?,?,?,"yookassa",?,"RUB","paid",?,?,?,?,?)'
            );
            $stmt->execute([
                $publicId,
                (int) $user['id'],
                (int) $plan['id'],
                $amount,
                Id::uuid(),
                CorrelationContext::ensure(),
                json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                Database::now(),
                Database::now(),
            ]);
            $orderId = (int) $pdo->lastInsertId();
            $pdo->prepare('INSERT INTO order_plan_periods (order_id,period_key,duration_days) VALUES (?,?,?)')
                ->execute([$orderId, $period['period_key'] !== '' ? $period['period_key'] : null, (int) $period['duration_days']]);
            $pdo->prepare('UPDATE referral_profiles SET balance_rub=balance_rub-?,updated_at=? WHERE user_id=?')
                ->execute([$amount, Database::now(), (int) $user['id']]);
            $pdo->prepare(
                'INSERT INTO referral_balance_transactions (id,user_id,order_id,transaction_type,amount_rub,note,created_at)
                 VALUES (?,?,?,?,?,?,?)'
            )->execute([
                Id::uuid(),
                (int) $user['id'],
                $orderId,
                'purchase',
                -$amount,
                'Оплата тарифа «' . (string) $plan['name'] . '»',
                Database::now(),
            ]);
            return $orderId;
        });
        $this->recordImmediatePaidJourney($orderId, 'referral_balance');
        try {
            $this->provisioning->provisionOrder($orderId);
        } catch (Throwable $exception) {
            Logger::error('Referral balance order provisioning failed', [
                'order_id' => $orderId,
                'error' => $exception->getMessage(),
            ]);
        }
        $order = $this->findOrder($orderId) ?? throw new RuntimeException('Оплаченный заказ не найден.');
        $order['payment_url'] = $this->activationUrlForOrder($orderId, (string) $order['public_id']);
        return $order;
    }

    public function acceptCryptoWebhook(string $rawBody, string $signature): void
    {
        if (!$this->cryptoPay->verifyWebhook($rawBody, $signature)) {
            throw new WebhookPermanentFailure('Некорректная подпись Crypto Pay');
        }
        $update = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($update)) {
            throw new WebhookPermanentFailure('Некорректная схема Crypto Pay webhook.');
        }
        if (!isset($update['update_type']) || !is_string($update['update_type'])) {
            throw new WebhookPermanentFailure('Некорректное update_type Crypto Pay webhook.');
        }
        if ($update['update_type'] !== 'invoice_paid') {
            return;
        }
        $invoice = $this->validateCryptoPayInvoice($update);
        $externalId = (string) $invoice['invoice_id'];
        [$kind, $order] = $this->findPayableByExternal('cryptopay', $externalId);
        CorrelationContext::adopt((string) ($order['correlation_id'] ?? ''));
        $updateId = $update['update_id'] ?? hash('sha256', $rawBody);
        if (!is_scalar($updateId) || trim((string) $updateId) === '') {
            throw new WebhookPermanentFailure('Некорректная revision Crypto Pay webhook.');
        }
        $revision = mb_substr((string) $updateId, 0, 190);
        $eventKey = $this->webhookEventKey('invoice_paid', $externalId . ':' . $revision);
        $lease = $this->webhookEvents->receiveAndClaim(
            'cryptopay',
            $eventKey,
            $update,
            (string) $invoice['status'],
            $revision,
        );
        if ($lease === null) {
            return;
        }
        try {
            $this->injectWebhookFault('after_claim');
            if (in_array((string) $lease['state'], [WebhookEventService::VERIFIED, WebhookEventService::PROCESSING], true)) {
                $invoice = $this->verifiedProviderPayload($lease);
            } else {
                $this->verifyCryptoPayInvoice($invoice, $order);
                $this->webhookEvents->markVerified($lease, $invoice, (string) $invoice['status'], $revision);
            }
            $this->injectWebhookFault('after_external_verification');
            if ((string) $lease['state'] !== WebhookEventService::PROCESSING) {
                $this->webhookEvents->markProcessing($lease);
            }
            $this->completePayable($kind, $order, $invoice);
            $this->injectWebhookFault('after_db_transition');
            $this->webhookEvents->finalize($lease);
        } catch (WebhookProcessingCrash $exception) {
            throw $exception;
        } catch (WebhookPermanentFailure $exception) {
            $this->webhookEvents->fail($lease, $exception->getMessage());
            throw $exception;
        } catch (Throwable $exception) {
            $this->webhookEvents->retryable($lease, $exception->getMessage());
            throw $exception;
        }
    }

    public function acceptYooKassaWebhook(array $notification): void
    {
        $notificationEvent = $notification['event'] ?? null;
        if ($notificationEvent === 'payment_method.active') {
            $this->recurringBilling->acceptMandateWebhook($notification);
            return;
        }
        if ($notificationEvent === 'refund.succeeded') {
            // T20 owns only recurring refunds. Existing one-time refund rules
            // remain unchanged and are reconciled through the T14 process.
            $this->recurringBilling->acceptRefundWebhook($notification);
            return;
        }
        [$event, $externalId, $notificationRevision] = $this->validateYooKassaNotification($notification);
        $metadataAttemptId = null;
        if (is_array($notification['object']['metadata'] ?? null)
            && is_scalar($notification['object']['metadata']['recurring_attempt_id'] ?? null)
        ) {
            $metadataAttemptId = (string) $notification['object']['metadata']['recurring_attempt_id'];
        }
        [$kind, $order] = $this->findPayableByExternal('yookassa', $externalId, $metadataAttemptId);
        CorrelationContext::adopt((string) ($order['correlation_id'] ?? ''));
        $eventKey = $this->webhookEventKey($event, $externalId);
        $lease = $this->webhookEvents->receiveAndClaim(
            'yookassa',
            $eventKey,
            $notification,
            $event,
            $notificationRevision,
        );
        if ($lease === null) {
            return;
        }
        try {
            $this->injectWebhookFault('after_claim');
            if (in_array((string) $lease['state'], [WebhookEventService::VERIFIED, WebhookEventService::PROCESSING], true)) {
                $payment = $this->verifiedProviderPayload($lease);
            } else {
                $budget = new ProviderCallBudget();
                $budget->consume();
                $payment = $this->yooKassa->getPayment($externalId);
                $this->verifyYooKassaPayment($payment, $externalId, $order);
                if ($kind === 'recurring_renewal') {
                    $payment = self::minimizeRecurringPayment($payment);
                }
                $this->webhookEvents->markVerified(
                    $lease,
                    $payment,
                    (string) ($payment['status'] ?? ''),
                    $this->providerRevision($payment),
                );
            }
            $this->injectWebhookFault('after_external_verification');
            $providerState = (string) ($payment['status'] ?? '');
            if (!in_array($providerState, ['succeeded', 'canceled'], true)) {
                $error = 'ЮKassa provider state non-terminal: ' . $providerState;
                $this->webhookEvents->retryable($lease, $error);
                throw new WebhookRetryableFailure($error);
            }
            if ((string) $lease['state'] !== WebhookEventService::PROCESSING) {
                $this->webhookEvents->markProcessing($lease);
            }
            if ($providerState === 'succeeded') {
                if (($payment['paid'] ?? false) !== true) {
                    throw new WebhookPermanentFailure('ЮKassa succeeded payment не имеет paid=true.');
                }
                $this->completePayable($kind, $order, $payment);
            } else {
                $this->cancelPayable($kind, $order, $payment);
            }
            $this->injectWebhookFault('after_db_transition');
            $this->webhookEvents->finalize($lease);
        } catch (WebhookProcessingCrash $exception) {
            throw $exception;
        } catch (WebhookRetryableFailure $exception) {
            throw $exception;
        } catch (WebhookPermanentFailure $exception) {
            $this->webhookEvents->fail($lease, $exception->getMessage());
            throw $exception;
        } catch (Throwable $exception) {
            $this->webhookEvents->retryable($lease, $exception->getMessage());
            throw $exception;
        }
    }

    public function findOrder(int $id): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM orders WHERE id=?');
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function activePlan(int $id): array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM plans WHERE id=? AND is_active=1');
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Тариф не найден или выключен');
    }

    private function findByExternal(string $provider, string $externalId): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM orders WHERE provider=? AND external_id=?');
        $stmt->execute([$provider, $externalId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** @return array{0:string,1:array} */
    private function findPayableByExternal(string $provider, string $externalId, ?string $recurringAttemptId = null): array
    {
        $order = $this->findByExternal($provider, $externalId);
        if ($order !== null) {
            return ['subscription', $order];
        }
        $order = $this->deviceUpgrades->findByExternal($provider, $externalId);
        if ($order !== null) {
            return ['device_upgrade', $order];
        }
        $order = $this->trafficAddons->findByExternal($provider, $externalId);
        if ($order !== null) {
            return ['traffic_addon', $order];
        }
        $order = $this->renewals->findByExternal($provider, $externalId);
        if ($order !== null) {
            return ['subscription_renewal', $order];
        }
        $order = $this->catalog->findByExternal($provider, $externalId);
        if ($order !== null) {
            return ['catalog', $order];
        }
        $order = $this->recurringBilling->findAttemptForWebhook($provider, $externalId, $recurringAttemptId);
        if ($order !== null) {
            return ['recurring_renewal', $order];
        }
        throw new WebhookPermanentFailure('Оплачиваемый заказ не найден');
    }

    private function completePayable(string $kind, array $order, array $payload): void
    {
        if ($kind === 'device_upgrade') {
            $this->deviceUpgrades->complete($order, $payload);
            return;
        }
        if ($kind === 'traffic_addon') {
            $this->trafficAddons->complete($order, $payload);
            return;
        }
        if ($kind === 'subscription_renewal') {
            $this->renewals->complete($order, $payload);
            return;
        }
        if ($kind === 'catalog') {
            $this->catalog->complete($order, $payload);
            return;
        }
        if ($kind === 'recurring_renewal') {
            $this->recurringBilling->completeFromProvider($order, $payload);
            return;
        }
        $this->markPaid($order, $payload);
    }

    private function cancelPayable(string $kind, array $order, array $payload): void
    {
        if ($kind === 'recurring_renewal') {
            $this->recurringBilling->cancelFromProvider($order, $payload);
            return;
        }
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if ($kind === 'subscription') {
            Database::connection()->prepare('UPDATE orders SET status="canceled", provider_payload=? WHERE id=? AND status IN ("creating","pending")')
                ->execute([$encoded, $order['id']]);
            return;
        }
        $table = match ($kind) {
            'device_upgrade' => 'device_upgrade_orders',
            'traffic_addon' => 'traffic_addon_orders',
            'subscription_renewal' => 'subscription_renewal_orders',
            default => 'catalog_orders',
        };
        Database::connection()->prepare('UPDATE ' . $table . ' SET status="canceled",provider_payload=? WHERE public_id=? AND status IN ("creating","pending")')
            ->execute([$encoded, $order['public_id']]);
    }

    private function markPaid(array $order, array $providerPayload): void
    {
        $changed = Database::transaction(static function (PDO $pdo) use ($order, $providerPayload): bool {
            $stmt = $pdo->prepare(Database::forUpdate('SELECT * FROM orders WHERE id=?'));
            $stmt->execute([$order['id']]);
            $locked = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$locked || $locked['status'] === 'paid') {
                return false;
            }
            if (!in_array($locked['status'], ['creating', 'pending'], true)) {
                throw new RuntimeException('Заказ нельзя перевести в статус paid из ' . $locked['status']);
            }
            $pdo->prepare('UPDATE orders SET status="paid", paid_at=?, provider_payload=? WHERE id=?')
                ->execute([Database::now(), json_encode($providerPayload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $locked['id']]);
            return true;
        });

        if ($changed) {
            try {
                $this->referrals->creditPaidOrder((int) $order['id']);
            } catch (Throwable $exception) {
                Logger::warning('Failed to credit referral commission', ['order_id' => $order['id'], 'error' => $exception->getMessage()]);
            }
        }

        $this->productEvents->recordForOrderSafely(
            ProductEventTaxonomy::PAID,
            (int) $order['id'],
            'checkout',
            ['payment_mode' => 'gateway'],
        );

        // Выдача выполняется сразу после оплаты. Повторный webhook повторит
        // только незавершённую выдачу, но не создаст дубликат активной подписки.
        $this->provisioning->provisionOrder((int) $order['id']);
    }

    private function recordImmediatePaidJourney(int $orderId, string $paymentMode): void
    {
        $context = ['payment_mode' => $paymentMode];
        $this->productEvents->recordForOrderSafely(ProductEventTaxonomy::CHECKOUT_STARTED, $orderId, 'checkout', $context);
        $this->productEvents->recordForOrderSafely(ProductEventTaxonomy::PAYMENT_CREATED, $orderId, 'checkout', $context);
        $this->productEvents->recordForOrderSafely(ProductEventTaxonomy::PAID, $orderId, 'checkout', $context);
    }

    private function activationUrlForOrder(int $orderId, string $publicId): string
    {
        $stmt = Database::connection()->prepare('SELECT id FROM subscriptions WHERE source_order_id=?');
        $stmt->execute([$orderId]);
        $subscriptionId = (int) ($stmt->fetchColumn() ?: 0);
        $base = rtrim((string) Config::get('app.cabinet_url'), '/');
        return $subscriptionId > 0
            ? $base . '/cabinet/onboarding/' . $subscriptionId
            : $base . '/payment/success?order=' . rawurlencode($publicId);
    }

    /** @return array<string,mixed> */
    private function validateCryptoPayInvoice(array $update): array
    {
        $invoice = $update['payload'] ?? null;
        if (!is_array($invoice)) {
            throw new WebhookPermanentFailure('Некорректная схема Crypto Pay webhook.');
        }
        foreach (['invoice_id', 'status', 'amount'] as $field) {
            if (!isset($invoice[$field]) || !is_scalar($invoice[$field]) || trim((string) $invoice[$field]) === '') {
                throw new WebhookPermanentFailure('Некорректное поле Crypto Pay webhook: ' . $field . '.');
            }
        }
        if (preg_match('/^[A-Za-z0-9_-]{1,190}$/', (string) $invoice['invoice_id']) !== 1 || !is_numeric($invoice['amount'])) {
            throw new WebhookPermanentFailure('Некорректная схема Crypto Pay invoice.');
        }
        foreach (['asset', 'payload'] as $field) {
            if (isset($invoice[$field]) && !is_scalar($invoice[$field])) {
                throw new WebhookPermanentFailure('Некорректное поле Crypto Pay webhook: ' . $field . '.');
            }
        }
        return $invoice;
    }

    private function verifyCryptoPayInvoice(array $invoice, array $order): void
    {
        if ((string) $invoice['status'] !== 'paid') {
            throw new WebhookPermanentFailure('Crypto Pay invoice не имеет статус paid.');
        }
        if (isset($invoice['asset']) && strtoupper((string) $invoice['asset']) !== strtoupper((string) $order['currency'])) {
            throw new WebhookPermanentFailure('Валюта Crypto Pay не совпадает с заказом.');
        }
        if (abs((float) $invoice['amount'] - (float) $order['amount']) > 0.00000001) {
            throw new WebhookPermanentFailure('Сумма Crypto Pay не совпадает с заказом.');
        }
        if (($invoice['payload'] ?? '') !== '' && (string) $invoice['payload'] !== (string) $order['public_id']) {
            throw new WebhookPermanentFailure('Payload Crypto Pay не совпадает с заказом.');
        }
    }

    /** @return array{0:string,1:string,2:string} */
    private function validateYooKassaNotification(array $notification): array
    {
        $event = $notification['event'] ?? null;
        $object = $notification['object'] ?? null;
        if (!is_string($event) || !in_array($event, ['payment.succeeded', 'payment.canceled'], true) || !is_array($object)) {
            throw new WebhookPermanentFailure('Некорректная схема ЮKassa webhook.');
        }
        $externalId = $object['id'] ?? null;
        if (!is_scalar($externalId) || preg_match('/^[A-Za-z0-9_-]{1,190}$/', (string) $externalId) !== 1) {
            throw new WebhookPermanentFailure('Некорректный payment id ЮKassa webhook.');
        }
        $revision = $object['updated_at'] ?? $object['status'] ?? hash(
            'sha256',
            json_encode($notification, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );
        if (!is_scalar($revision) || trim((string) $revision) === '') {
            throw new WebhookPermanentFailure('Некорректная revision ЮKassa webhook.');
        }
        return [$event, (string) $externalId, mb_substr((string) $revision, 0, 190)];
    }

    private function verifyYooKassaPayment(array $payment, string $externalId, array $order): void
    {
        if (!is_array($payment['metadata'] ?? null) || !is_array($payment['amount'] ?? null)) {
            throw new WebhookPermanentFailure('Некорректная схема подтверждённого платежа ЮKassa.');
        }
        if ((string) ($payment['id'] ?? '') !== $externalId) {
            throw new WebhookPermanentFailure('ID подтверждённого платежа ЮKassa не совпадает с webhook.');
        }
        $metadataField = (string) ($order['metadata_field'] ?? 'order_id');
        if ((string) ($payment['metadata'][$metadataField] ?? '') !== (string) $order['public_id']) {
            throw new WebhookPermanentFailure('Metadata ЮKassa не совпадает с заказом.');
        }
        if (strtoupper((string) ($payment['amount']['currency'] ?? '')) !== strtoupper((string) ($order['currency'] ?? 'RUB'))
            || !isset($payment['amount']['value'])
            || !is_numeric($payment['amount']['value'])
            || abs((float) $payment['amount']['value'] - (float) $order['amount']) > 0.001
        ) {
            throw new WebhookPermanentFailure('Сумма или валюта ЮKassa не совпадает с заказом.');
        }
        if (!is_string($payment['status'] ?? null) || trim((string) $payment['status']) === '') {
            throw new WebhookPermanentFailure('ЮKassa не вернула provider state.');
        }
    }

    /** @param array<string,mixed> $payment @return array<string,mixed> */
    private static function minimizeRecurringPayment(array $payment): array
    {
        $safe = [];
        foreach ([
            'id',
            'status',
            'paid',
            'amount',
            'metadata',
            'created_at',
            'updated_at',
            'captured_at',
            'canceled_at',
            'cancellation_details',
            'refunded_amount',
        ] as $field) {
            if (array_key_exists($field, $payment)) {
                $safe[$field] = $payment[$field];
            }
        }
        return $safe;
    }

    /** @return array<string,mixed> */
    private function verifiedProviderPayload(array $lease): array
    {
        $payload = json_decode((string) ($lease['provider_payload'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($payload)) {
            throw new RuntimeException('Сохранённый verified provider payload повреждён.');
        }
        return $payload;
    }

    private function providerRevision(array $payment): string
    {
        foreach (['updated_at', 'captured_at', 'canceled_at', 'created_at'] as $field) {
            if (isset($payment[$field]) && is_scalar($payment[$field]) && trim((string) $payment[$field]) !== '') {
                return mb_substr((string) $payment[$field], 0, 190);
            }
        }
        return hash('sha256', json_encode($payment, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function webhookEventKey(string $event, string $identity): string
    {
        $key = $event . ':' . $identity;
        return strlen($key) <= 190 ? $key : $event . ':' . hash('sha256', $identity);
    }

    private function injectWebhookFault(string $point): void
    {
        if ($this->webhookFaultInjector !== null) {
            ($this->webhookFaultInjector)($point);
        }
    }
}
