<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Payment;

use PDO;
use RuntimeException;
use Throwable;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;
use Vpn\Cabinet\Operations\CorrelationContext;
use Vpn\Cabinet\Vpn\SubscriptionAdminService;

final class SubscriptionRenewalService
{
    private readonly EconomicActionService $economicActions;

    public function __construct(
        private readonly CryptoPayGateway $cryptoPay = new CryptoPayGateway(),
        private readonly YooKassaGateway $yooKassa = new YooKassaGateway(),
        private readonly SubscriptionAdminService $subscriptions = new SubscriptionAdminService(),
        private readonly PlanPeriodService $planPeriods = new PlanPeriodService(),
        ?EconomicActionService $economicActions = null,
    ) {
        $this->economicActions = $economicActions ?? new EconomicActionService(
            fn (int $subscriptionId, string $effectType): array => $this->subscriptions->syncEntitlement($subscriptionId),
        );
    }

    public function create(array $user, int $subscriptionId, string $provider, ?string $periodKey = null): array
    {
        if (!in_array($provider, ['cryptopay', 'yookassa', 'free'], true)) {
            throw new RuntimeException('Неизвестный способ оплаты.');
        }
        $stmt = Database::connection()->prepare(
            'SELECT s.id subscription_id,s.plan_id,s.status,s.expires_at,
                    p.name,p.duration_days,p.price_rub,p.price_crypto,p.crypto_asset
             FROM subscriptions s JOIN plans p ON p.id=s.plan_id
             WHERE s.id=? AND s.user_id=? AND p.is_active=1
               AND s.status IN ("active","expired")'
        );
        $stmt->execute([$subscriptionId, (int) $user['id']]);
        $subscription = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Подписка недоступна для продления.');
        $plan = [
            'id' => (int) $subscription['plan_id'],
            'duration_days' => (int) $subscription['duration_days'],
            'price_rub' => (float) $subscription['price_rub'],
            'price_crypto' => (float) $subscription['price_crypto'],
            'crypto_asset' => (string) $subscription['crypto_asset'],
        ];
        $period = $this->planPeriods->resolve($plan, PlanPeriodService::RENEWAL, $periodKey);
        if ($provider === 'free') {
            return $this->createFree($user, $subscription, $period);
        }
        if ((int) ($period['is_free'] ?? 0) === 1) {
            throw new RuntimeException('Этот срок продлевается бесплатно. Выберите бесплатное продление.');
        }
        $amount = $provider === 'cryptopay' ? (float) $period['price_crypto'] : (float) $period['price_rub'];
        $currency = $provider === 'cryptopay' ? strtoupper((string) $period['crypto_asset']) : 'RUB';
        if ($amount <= 0) {
            throw new RuntimeException('Для тарифа не настроена цена этого способа оплаты.');
        }

        $publicId = Id::uuid();
        $order = [
            'public_id' => $publicId,
            'amount' => $amount,
            'currency' => $currency,
            'idempotency_key' => Id::uuid(),
        ];
        Database::connection()->prepare(
            'INSERT INTO subscription_renewal_orders
             (public_id,user_id,subscription_id,plan_id,provider,duration_days,amount,currency,status,idempotency_key,correlation_id,expires_at)
             VALUES (?,?,?,?,?,?,?,?,"creating",?,?,?)'
        )->execute([
            $publicId,
            $user['id'],
            $subscriptionId,
            $subscription['plan_id'],
            $provider,
            $period['duration_days'],
            $amount,
            $currency,
            $order['idempotency_key'],
            CorrelationContext::ensure(),
            Database::after('+1 hour'),
        ]);
        $paymentPlan = [
            'id' => (int) $subscription['plan_id'],
            'name' => (string) $subscription['name'],
            'duration_days' => (int) $period['duration_days'],
            'crypto_asset' => (string) $period['crypto_asset'],
            'payment_description' => 'Продление DNS «' . $subscription['name'] . '» на ' . (int) $period['duration_days'] . ' дней',
            'payment_type' => 'subscription_renewal',
            'return_url' => rtrim((string) Config::get('app.cabinet_url'), '/') . '/cabinet#subscription-' . $subscriptionId,
        ];
        try {
            $payment = $provider === 'cryptopay'
                ? $this->cryptoPay->createInvoice($order, $paymentPlan)
                : $this->yooKassa->createPayment($order, $paymentPlan, $user);
            $externalId = (string) ($provider === 'cryptopay' ? ($payment['invoice_id'] ?? '') : ($payment['id'] ?? ''));
            $paymentUrl = (string) ($provider === 'cryptopay'
                ? ($payment['bot_invoice_url'] ?? $payment['web_app_invoice_url'] ?? $payment['mini_app_invoice_url'] ?? '')
                : ($payment['confirmation']['confirmation_url'] ?? ''));
            if ($externalId === '' || $paymentUrl === '') {
                throw new RuntimeException('Платежная система не вернула ссылку.');
            }
            Database::connection()->prepare(
                'UPDATE subscription_renewal_orders SET status="pending",external_id=?,payment_url=?,provider_payload=? WHERE public_id=?'
            )->execute([$externalId, $paymentUrl, json_encode($payment, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $publicId]);
        } catch (Throwable $exception) {
            Database::connection()->prepare(
                'UPDATE subscription_renewal_orders SET status="failed",error_message=? WHERE public_id=?'
            )->execute([$exception->getMessage(), $publicId]);
            throw $exception;
        }
        return $this->find($publicId) ?? throw new RuntimeException('Заказ продления не найден.');
    }

    private function createFree(array $user, array $subscription, array $period): array
    {
        if ((int) ($period['is_free'] ?? 0) !== 1) {
            throw new RuntimeException('Бесплатное продление для этого срока не включено.');
        }
        $publicId = Id::uuid();
        $paymentUrl = rtrim((string) Config::get('app.cabinet_url'), '/') . '/cabinet#subscription-' . (int) $subscription['subscription_id'];
        $payload = [
            'payment_method' => 'free',
            'paid_without_gateway' => true,
            'period_key' => (string) ($period['period_key'] ?? ''),
            'duration_days' => (int) $period['duration_days'],
        ];

        Database::transaction(static function (PDO $pdo) use ($user, $subscription, $period, $publicId, $paymentUrl, $payload): void {
            $stmt = $pdo->prepare(Database::forUpdate(
                'SELECT expires_at FROM subscriptions WHERE id=? AND user_id=? AND status IN ("active","expired")'
            ));
            $stmt->execute([(int) $subscription['subscription_id'], (int) $user['id']]);
            $expiresAt = $stmt->fetchColumn();
            if ($expiresAt === false) {
                throw new RuntimeException('Подписка недоступна для продления.');
            }
            $now = new \DateTimeImmutable('now');
            $now = $now->setTime((int) $now->format('H'), (int) $now->format('i'));
            $previous = $pdo->prepare(
                'SELECT target_expires_at FROM subscription_renewal_orders
                 WHERE subscription_id=? AND provider="free" AND status="paid" AND target_expires_at IS NOT NULL
                 ORDER BY created_at DESC LIMIT 1'
            );
            $previous->execute([(int) $subscription['subscription_id']]);
            $previousTarget = $previous->fetchColumn();
            if ($previousTarget !== false && new \DateTimeImmutable((string) $previousTarget) >= $now) {
                throw new RuntimeException('Бесплатное продление уже использовано для текущего срока подписки.');
            }
            $target = $now->modify('+' . max(1, (int) $period['duration_days']) . ' days');
            $current = new \DateTimeImmutable((string) $expiresAt);
            if ($current >= $target->modify('-5 minutes')) {
                throw new RuntimeException('Бесплатное продление уже применено: срок подписки достаточен.');
            }
            $pending = $pdo->prepare(
                'SELECT public_id FROM subscription_renewal_orders WHERE subscription_id=? AND provider="free" AND status IN ("pending","processing") LIMIT 1'
            );
            $pending->execute([(int) $subscription['subscription_id']]);
            if ($pending->fetchColumn()) {
                throw new RuntimeException('Бесплатное продление этой подписки уже выполняется.');
            }
            $pdo->prepare(
                'INSERT INTO subscription_renewal_orders
                 (public_id,user_id,subscription_id,plan_id,provider,duration_days,amount,currency,status,payment_url,idempotency_key,target_expires_at,provider_payload,expires_at)
                 VALUES (?,?,?,?,"free",?,0,"RUB","pending",?,?,?,?,?)'
            )->execute([
                $publicId,
                (int) $user['id'],
                (int) $subscription['subscription_id'],
                (int) $subscription['plan_id'],
                (int) $period['duration_days'],
                $paymentUrl,
                Id::uuid(),
                $target->format('Y-m-d H:i:s'),
                json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                Database::now(),
            ]);
            $pdo->prepare('UPDATE subscription_renewal_orders SET correlation_id=? WHERE public_id=?')
                ->execute([CorrelationContext::ensure(), $publicId]);
        });

        $order = $this->find($publicId) ?? throw new RuntimeException('Бесплатное продление не создано.');
        try {
            $this->complete($order, $payload);
        } catch (Throwable $exception) {
            Database::connection()->prepare(
                'UPDATE subscription_renewal_orders SET status="failed",error_message=? WHERE public_id=? AND status="processing"'
            )->execute([mb_substr($exception->getMessage(), 0, 5000), $publicId]);
            throw $exception;
        }
        return $this->find($publicId) ?? throw new RuntimeException('Бесплатное продление не найдено.');
    }

    public function findByExternal(string $provider, string $externalId): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM subscription_renewal_orders WHERE provider=? AND external_id=?');
        $stmt->execute([$provider, $externalId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function complete(array $order, array $payload): void
    {
        $actionId = Database::transaction(function (PDO $pdo) use ($order, $payload): ?string {
            $stmt = $pdo->prepare(Database::forUpdate('SELECT * FROM subscription_renewal_orders WHERE public_id=?'));
            $stmt->execute([$order['public_id']]);
            $locked = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$locked) {
                throw new RuntimeException('Заказ продления не найден.');
            }
            if ($locked['status'] === 'paid' && empty($locked['economic_action_id'])) {
                // Paid legacy rows predate T08 and must never be replayed as a new delta.
                return null;
            }
            if (!in_array($locked['status'], ['pending', 'processing', 'paid'], true)) {
                throw new RuntimeException('Заказ продления нельзя завершить из статуса ' . $locked['status'] . '.');
            }
            if (empty($locked['subscription_id'])) {
                throw new RuntimeException('Подписка для продления уже удалена.');
            }
            $actionId = trim((string) ($locked['economic_action_id'] ?? ''));
            if ($actionId === '') {
                $actionId = EconomicActionService::actionId(EconomicActionService::SOURCE_RENEWAL, (string) $locked['public_id']);
            }
            $applied = $this->economicActions->applyInTransaction(
                $pdo,
                $actionId,
                EconomicActionService::SOURCE_RENEWAL,
                (string) $locked['public_id'],
                (int) $locked['subscription_id'],
                EconomicActionService::DELTA_EXPIRES_DAYS,
                (int) $locked['duration_days'],
            );
            $pdo->prepare(
                'UPDATE subscription_renewal_orders
                 SET status="paid",economic_action_id=?,target_expires_at=?,provider_payload=?,paid_at=COALESCE(paid_at,?),error_message=NULL
                 WHERE public_id=?'
            )->execute([
                $actionId,
                (string) $applied['entitlement']['expires_at'],
                json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                Database::now(),
                $locked['public_id'],
            ]);
            return $actionId;
        });
        if ($actionId === null) {
            return;
        }
        try {
            $this->economicActions->dispatchAction($actionId);
        } catch (Throwable $exception) {
            Database::connection()->prepare('UPDATE subscription_renewal_orders SET error_message=? WHERE public_id=?')
                ->execute([mb_substr($exception->getMessage(), 0, 5000), $order['public_id']]);
            throw $exception;
        }
    }

    private function find(string $publicId): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM subscription_renewal_orders WHERE public_id=?');
        $stmt->execute([$publicId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}
