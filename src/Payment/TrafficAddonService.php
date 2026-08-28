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

final class TrafficAddonService
{
    public const TRAFFIC = 'traffic';
    public const RESET = 'traffic_reset';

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

    public function create(array $user, int $subscriptionId, string $type, int $quantity, string $provider): array
    {
        if (!in_array($provider, ['cryptopay', 'yookassa'], true)) {
            throw new RuntimeException('Неизвестный способ оплаты.');
        }
        if (!in_array($type, [self::TRAFFIC, self::RESET], true)) {
            throw new RuntimeException('Неизвестное дополнение к тарифу.');
        }
        $quantity = $type === self::TRAFFIC ? max(1, min(100, $quantity)) : 1;
        $stmt = Database::connection()->prepare(
            'SELECT s.*,p.name plan_name,p.crypto_asset,
                    p.traffic_addon_enabled,p.traffic_package_gb,p.traffic_price_rub,p.traffic_price_crypto,
                    p.traffic_reset_enabled,p.traffic_reset_price_rub,p.traffic_reset_price_crypto
             FROM subscriptions s JOIN plans p ON p.id=s.plan_id
             WHERE s.id=? AND s.user_id=? AND s.status="active" AND s.expires_at>?'
        );
        $stmt->execute([$subscriptionId, (int) $user['id'], Database::now()]);
        $subscription = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Активная подписка не найдена.');

        if ($type === self::TRAFFIC) {
            if ((int) $subscription['traffic_addon_enabled'] !== 1 || (int) $subscription['traffic_package_gb'] < 1) {
                throw new RuntimeException('Покупка трафика недоступна для этого тарифа.');
            }
            if ((int) $subscription['traffic_gb'] === 0) {
                throw new RuntimeException('У этой подписки уже безлимитный трафик.');
            }
            $unitGb = (int) $subscription['traffic_package_gb'];
            $unitPrice = $provider === 'cryptopay' ? (float) $subscription['traffic_price_crypto'] : (float) $subscription['traffic_price_rub'];
            $title = 'Пакет трафика ' . $unitGb . ' ГБ';
            $description = 'Дополнительный трафик: ' . ($unitGb * $quantity) . ' ГБ';
        } else {
            if ((int) $subscription['traffic_reset_enabled'] !== 1 || (int) $subscription['traffic_gb'] < 1) {
                throw new RuntimeException('Платный сброс трафика недоступен для этого тарифа.');
            }
            $unitGb = 0;
            $unitPrice = $provider === 'cryptopay' ? (float) $subscription['traffic_reset_price_crypto'] : (float) $subscription['traffic_reset_price_rub'];
            $title = 'Сброс трафика';
            $description = 'Сброс счётчика трафика подписки';
        }
        if ($unitPrice <= 0) {
            throw new RuntimeException('Для этого способа не задана цена.');
        }

        $publicId = Id::uuid();
        $order = [
            'public_id' => $publicId,
            'amount' => $unitPrice * $quantity,
            'currency' => $provider === 'cryptopay' ? strtoupper((string) $subscription['crypto_asset']) : 'RUB',
            'idempotency_key' => Id::uuid(),
        ];
        Database::connection()->prepare(
            'INSERT INTO traffic_addon_orders
             (public_id,user_id,subscription_id,plan_id,addon_type,provider,quantity,unit_gb,amount,currency,status,idempotency_key,correlation_id)
             VALUES (?,?,?,?,?,?,?,?,?,? ,"creating",?,?)'
        )->execute([
            $publicId, $user['id'], $subscriptionId, $subscription['plan_id'], $type, $provider,
            $quantity, $unitGb, $order['amount'], $order['currency'], $order['idempotency_key'], CorrelationContext::ensure(),
        ]);
        $paymentPlan = [
            'id' => 0,
            'name' => $title . ' «' . (string) $subscription['plan_name'] . '»',
            'duration_days' => 0,
            'crypto_asset' => $order['currency'],
            'payment_description' => $description,
            'payment_type' => $type,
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
            Database::connection()->prepare('UPDATE traffic_addon_orders SET status="pending",external_id=?,payment_url=?,provider_payload=? WHERE public_id=?')
                ->execute([$externalId, $paymentUrl, json_encode($payment, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $publicId]);
        } catch (Throwable $exception) {
            Database::connection()->prepare('UPDATE traffic_addon_orders SET status="failed",error_message=? WHERE public_id=?')
                ->execute([$exception->getMessage(), $publicId]);
            throw $exception;
        }
        return $this->find($publicId) ?? throw new RuntimeException('Заказ дополнения не найден.');
    }

    public function findByExternal(string $provider, string $externalId): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM traffic_addon_orders WHERE provider=? AND external_id=?');
        $stmt->execute([$provider, $externalId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function complete(array $order, array $payload): void
    {
        $prepared = Database::transaction(function (PDO $pdo) use ($order, $payload): array {
            $stmt = $pdo->prepare(Database::forUpdate('SELECT * FROM traffic_addon_orders WHERE public_id=?'));
            $stmt->execute([$order['public_id']]);
            $locked = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$locked) {
                throw new RuntimeException('Заказ дополнения не найден.');
            }
            if ((string) $locked['addon_type'] === self::RESET) {
                return ['reset' => true, 'action_id' => null];
            }
            if ($locked['status'] === 'paid' && empty($locked['economic_action_id'])) {
                // Paid legacy rows predate T08 and must never be replayed as a new delta.
                return ['reset' => false, 'action_id' => null];
            }
            if (!in_array($locked['status'], ['pending', 'processing', 'paid'], true)) {
                throw new RuntimeException('Заказ нельзя завершить из статуса ' . $locked['status'] . '.');
            }
            $actionId = trim((string) ($locked['economic_action_id'] ?? ''));
            if ($actionId === '') {
                $actionId = EconomicActionService::actionId(EconomicActionService::SOURCE_TRAFFIC_ADDON, (string) $locked['public_id']);
            }
            $delta = (int) $locked['unit_gb'] * (int) $locked['quantity'];
            $applied = $this->economicActions->applyInTransaction(
                $pdo,
                $actionId,
                EconomicActionService::SOURCE_TRAFFIC_ADDON,
                (string) $locked['public_id'],
                (int) $locked['subscription_id'],
                EconomicActionService::DELTA_TRAFFIC_GB,
                $delta,
            );
            $pdo->prepare(
                'UPDATE traffic_addon_orders
                 SET status="paid",economic_action_id=?,target_traffic_gb=?,provider_payload=?,paid_at=COALESCE(paid_at,?),error_message=NULL
                 WHERE public_id=?'
            )->execute([
                $actionId,
                (int) $applied['entitlement']['traffic_gb'],
                json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                Database::now(),
                $locked['public_id'],
            ]);
            return ['reset' => false, 'action_id' => $actionId];
        });
        $actionId = $prepared['action_id'];
        if (is_string($actionId) && $actionId !== '') {
            try {
                $this->economicActions->dispatchAction($actionId);
            } catch (Throwable $exception) {
                Database::connection()->prepare('UPDATE traffic_addon_orders SET error_message=? WHERE public_id=?')
                    ->execute([mb_substr($exception->getMessage(), 0, 5000), $order['public_id']]);
                throw $exception;
            }
            return;
        }
        if ($prepared['reset']) {
            $this->completeReset($order, $payload);
        }
    }

    private function completeReset(array $order, array $payload): void
    {
        $prepared = Database::transaction(static function (PDO $pdo) use ($order, $payload): ?int {
            $stmt = $pdo->prepare(Database::forUpdate('SELECT * FROM traffic_addon_orders WHERE public_id=?'));
            $stmt->execute([$order['public_id']]);
            $locked = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$locked || $locked['status'] === 'paid') {
                return null;
            }
            if ((string) $locked['addon_type'] !== self::RESET || !in_array($locked['status'], ['pending', 'processing'], true)) {
                throw new RuntimeException('Заказ сброса трафика нельзя завершить из текущего состояния.');
            }
            $pdo->prepare('UPDATE traffic_addon_orders SET status="processing",provider_payload=?,error_message=NULL WHERE public_id=?')
                ->execute([json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $locked['public_id']]);
            return (int) $locked['subscription_id'];
        });
        if ($prepared === null) {
            return;
        }
        try {
            $this->subscriptions->resetTraffic($prepared);
        } catch (Throwable $exception) {
            Database::connection()->prepare('UPDATE traffic_addon_orders SET error_message=? WHERE public_id=?')
                ->execute([mb_substr($exception->getMessage(), 0, 5000), $order['public_id']]);
            throw $exception;
        }
        Database::connection()->prepare('UPDATE traffic_addon_orders SET status="paid",paid_at=?,error_message=NULL WHERE public_id=? AND status="processing"')
            ->execute([Database::now(), $order['public_id']]);
    }

    private function find(string $publicId): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM traffic_addon_orders WHERE public_id=?');
        $stmt->execute([$publicId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}
