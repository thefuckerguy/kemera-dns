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

final class DeviceUpgradeService
{
    private readonly EconomicActionService $economicActions;

    public function __construct(
        private readonly CryptoPayGateway $cryptoPay = new CryptoPayGateway(),
        private readonly YooKassaGateway $yooKassa = new YooKassaGateway(),
        private readonly SubscriptionAdminService $subscriptions = new SubscriptionAdminService(),
        ?EconomicActionService $economicActions = null,
    ) {
        $this->economicActions = $economicActions ?? new EconomicActionService(
            fn (int $subscriptionId, string $effectType): array => $this->subscriptions->syncEntitlement($subscriptionId),
        );
    }

    public function create(array $user, int $subscriptionId, int $quantity, string $provider): array
    {
        if (!in_array($provider, ['cryptopay', 'yookassa'], true)) {
            throw new RuntimeException('Неизвестный способ оплаты.');
        }
        $quantity = max(1, min(50, $quantity));
        $stmt = Database::connection()->prepare(
            'SELECT s.*,p.name plan_name,p.device_addon_enabled,p.device_price_rub,p.device_price_crypto,p.crypto_asset
             FROM subscriptions s JOIN plans p ON p.id=s.plan_id
             WHERE s.id=? AND s.user_id=? AND s.status="active" AND s.expires_at>?'
        );
        $stmt->execute([$subscriptionId, (int) $user['id'], Database::now()]);
        $subscription = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Активная подписка не найдена.');
        if ((int) $subscription['device_addon_enabled'] !== 1) {
            throw new RuntimeException('Платное расширение устройств недоступно для этого тарифа.');
        }
        $targetLimit = (int) $subscription['device_limit'] + $quantity;
        if ($targetLimit > 100) {
            throw new RuntimeException('Общий лимит не может превышать 100 устройств.');
        }
        $unitPrice = $provider === 'cryptopay'
            ? (float) $subscription['device_price_crypto']
            : (float) $subscription['device_price_rub'];
        if ($unitPrice <= 0) {
            throw new RuntimeException('Для этого способа не задана цена расширения.');
        }
        $publicId = Id::uuid();
        $order = [
            'public_id' => $publicId,
            'amount' => $unitPrice * $quantity,
            'currency' => $provider === 'cryptopay' ? strtoupper((string) $subscription['crypto_asset']) : 'RUB',
            'idempotency_key' => Id::uuid(),
        ];
        Database::connection()->prepare(
            'INSERT INTO device_upgrade_orders (public_id,user_id,subscription_id,provider,quantity,target_limit,amount,currency,status,idempotency_key,correlation_id)
             VALUES (?,?,?,?,?,?,?, ?,"creating",?,?)'
        )->execute([$publicId, $user['id'], $subscriptionId, $provider, $quantity, $targetLimit, $order['amount'], $order['currency'], $order['idempotency_key'], CorrelationContext::ensure()]);
        $paymentPlan = [
            'id' => 0,
            'name' => 'Расширение устройств «' . (string) $subscription['plan_name'] . '»',
            'duration_days' => 0,
            'crypto_asset' => $order['currency'],
            'payment_description' => 'Дополнительные устройства: ' . $quantity,
            'payment_type' => 'device_upgrade',
            'return_url' => rtrim((string) Config::get('app.cabinet_url'), '/') . '/cabinet',
        ];
        try {
            $payment = $provider === 'cryptopay'
                ? $this->cryptoPay->createInvoice($order, $paymentPlan)
                : $this->yooKassa->createPayment($order, $paymentPlan, $user);
            $externalId = (string) ($provider === 'cryptopay' ? ($payment['invoice_id'] ?? '') : ($payment['id'] ?? ''));
            $paymentUrl = (string) ($provider === 'cryptopay'
                ? ($payment['bot_invoice_url'] ?? $payment['web_app_invoice_url'] ?? '')
                : ($payment['confirmation']['confirmation_url'] ?? ''));
            if ($externalId === '' || $paymentUrl === '') {
                throw new RuntimeException('Платежная система не вернула ссылку.');
            }
            Database::connection()->prepare('UPDATE device_upgrade_orders SET status="pending",external_id=?,payment_url=?,provider_payload=? WHERE public_id=?')
                ->execute([$externalId, $paymentUrl, json_encode($payment, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $publicId]);
        } catch (Throwable $exception) {
            Database::connection()->prepare('UPDATE device_upgrade_orders SET status="failed",error_message=? WHERE public_id=?')->execute([$exception->getMessage(), $publicId]);
            throw $exception;
        }
        return $this->find($publicId) ?? throw new RuntimeException('Заказ расширения не найден.');
    }

    public function findByExternal(string $provider, string $externalId): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM device_upgrade_orders WHERE provider=? AND external_id=?');
        $stmt->execute([$provider, $externalId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function complete(array $order, array $payload): void
    {
        $actionId = Database::transaction(function (PDO $pdo) use ($order, $payload): ?string {
            $stmt = $pdo->prepare(Database::forUpdate('SELECT * FROM device_upgrade_orders WHERE public_id=?'));
            $stmt->execute([$order['public_id']]);
            $locked = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$locked) {
                throw new RuntimeException('Заказ устройств не найден.');
            }
            $status = (string) $locked['status'];
            if ($status === 'paid' && empty($locked['economic_action_id'])) {
                // Paid legacy rows predate T08 and must never be replayed as a new delta.
                return null;
            }
            if (!in_array($status, ['pending', 'processing', 'paid'], true)) {
                throw new RuntimeException('Заказ устройств нельзя завершить из статуса ' . $status . '.');
            }
            $actionId = trim((string) ($locked['economic_action_id'] ?? ''));
            if ($actionId === '') {
                $actionId = EconomicActionService::actionId(EconomicActionService::SOURCE_DEVICE_UPGRADE, (string) $locked['public_id']);
            }
            $applied = $this->economicActions->applyInTransaction(
                $pdo,
                $actionId,
                EconomicActionService::SOURCE_DEVICE_UPGRADE,
                (string) $locked['public_id'],
                (int) $locked['subscription_id'],
                EconomicActionService::DELTA_DEVICE_LIMIT,
                (int) $locked['quantity'],
            );
            $pdo->prepare(
                'UPDATE device_upgrade_orders
                 SET status="paid",economic_action_id=?,target_limit=?,provider_payload=?,paid_at=COALESCE(paid_at,?),error_message=NULL
                 WHERE public_id=?'
            )->execute([
                $actionId,
                (int) $applied['entitlement']['device_limit'],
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
            Database::connection()->prepare('UPDATE device_upgrade_orders SET error_message=? WHERE public_id=?')
                ->execute([mb_substr($exception->getMessage(), 0, 5000), $order['public_id']]);
            throw $exception;
        }
    }

    private function find(string $publicId): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM device_upgrade_orders WHERE public_id=?');
        $stmt->execute([$publicId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

}
