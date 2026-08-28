<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Domain;

use PDO;
use RuntimeException;
use Throwable;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;
use Vpn\Cabinet\Payment\EconomicActionService;
use Vpn\Cabinet\Operations\CorrelationContext;
use Vpn\Cabinet\Vpn\ProvisioningService;
use Vpn\Cabinet\Vpn\SubscriptionAdminService;

final class PromoCodeService
{
    private readonly EconomicActionService $economicActions;

    public function __construct(
        private readonly ProvisioningService $provisioning = new ProvisioningService(),
        private readonly SubscriptionAdminService $subscriptions = new SubscriptionAdminService(),
        ?EconomicActionService $economicActions = null,
    ) {
        $this->economicActions = $economicActions ?? new EconomicActionService(
            fn (int $subscriptionId, string $effectType): array => $this->subscriptions->syncEntitlement($subscriptionId),
        );
    }

    public function createBatch(
        int $adminId,
        int $planId,
        int $durationDays,
        int $count = 1,
        int $maxUses = 1,
        ?string $expiresAt = null,
        ?string $customCode = null,
    ): array {
        $durationDays = max(1, min(3650, $durationDays));
        $count = max(1, min(100, $count));
        $maxUses = max(1, min(10000, $maxUses));
        $plan = $this->plan($planId);
        $expiresAt = trim((string) $expiresAt);
        if ($expiresAt !== '') {
            $timestamp = strtotime($expiresAt);
            if ($timestamp === false || $timestamp <= time()) {
                throw new RuntimeException('Срок активации промокода должен быть в будущем.');
            }
            $expiresAt = date('Y-m-d H:i:s', $timestamp);
        } else {
            $expiresAt = null;
        }
        $customCode = self::normalize((string) $customCode);
        if ($customCode !== '' && $count !== 1) {
            throw new RuntimeException('Свой код можно задать только при генерации одного промокода.');
        }
        if ($customCode !== '' && !preg_match('/^[A-Z0-9_-]{4,32}$/', $customCode)) {
            throw new RuntimeException('Промокод: 4–32 латинских символа, цифры, _ или -.');
        }

        $codes = [];
        $stmt = Database::connection()->prepare(
            'INSERT INTO promo_codes (code,plan_id,duration_days,max_uses,is_active,expires_at,created_by) VALUES (?,?,?,?,1,?,?)'
        );
        for ($index = 0; $index < $count; $index++) {
            for ($attempt = 0; $attempt < 8; $attempt++) {
                $code = $customCode !== '' ? $customCode : 'DNS-' . strtoupper(bin2hex(random_bytes(5)));
                try {
                    $stmt->execute([$code, $plan['id'], $durationDays, $maxUses, $expiresAt, $adminId]);
                    $codes[] = $code;
                    break;
                } catch (\PDOException $exception) {
                    if ($customCode !== '' || (string) $exception->getCode() !== '23000') {
                        throw $exception;
                    }
                }
            }
        }
        if (count($codes) !== $count) {
            throw new RuntimeException('Не удалось создать все промокоды.');
        }
        return $codes;
    }

    public function preview(array $user, string $rawCode): array
    {
        $code = self::normalize($rawCode);
        if ($code === '') {
            throw new RuntimeException('Введите промокод.');
        }
        $stmt = Database::connection()->prepare(
            'SELECT c.*,p.name plan_name,p.device_limit,p.traffic_gb,p.show_keys
             FROM promo_codes c JOIN plans p ON p.id=c.plan_id WHERE c.code=?'
        );
        $stmt->execute([$code]);
        $promo = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertAvailable($promo ?: null, $code, (int) $user['id']);
        $subscriptions = Database::connection()->prepare(
            'SELECT s.id,s.status,s.expires_at,COALESCE(NULLIF(sn.display_name,""),p.name) display_name
             FROM subscriptions s JOIN plans p ON p.id=s.plan_id
             LEFT JOIN subscription_names sn ON sn.subscription_id=s.id AND sn.user_id=s.user_id
             WHERE s.user_id=? AND s.plan_id=? AND s.status IN ("active","expired") ORDER BY s.id DESC'
        );
        $subscriptions->execute([(int) $user['id'], (int) $promo['plan_id']]);
        $promo['code'] = $code;
        $promo['subscriptions'] = $subscriptions->fetchAll(PDO::FETCH_ASSOC);
        return $promo;
    }

    public function redeem(array $user, string $rawCode, string $action = 'new', ?int $subscriptionId = null): array
    {
        $code = self::normalize($rawCode);
        if ($code === '') {
            throw new RuntimeException('Введите промокод.');
        }
        if (!in_array($action, ['new', 'extend'], true)) {
            throw new RuntimeException('Выберите, как применить промокод.');
        }
        $result = Database::transaction(function (PDO $pdo) use ($user, $code, $action, $subscriptionId): array {
            $stmt = $pdo->prepare(Database::forUpdate(
                'SELECT c.*,p.name plan_name,p.device_limit,p.traffic_gb,p.show_keys
                 FROM promo_codes c JOIN plans p ON p.id=c.plan_id WHERE c.code=?'
            ));
            $stmt->execute([$code]);
            $promo = $stmt->fetch(PDO::FETCH_ASSOC);
            $this->assertAvailable($promo ?: null, $code, (int) $user['id'], $pdo);

            $targetSubscription = null;
            $targetExpiresAt = null;
            if ($action === 'extend') {
                if (($subscriptionId ?? 0) < 1) {
                    throw new RuntimeException('Выберите подписку для продления.');
                }
                $subscription = $pdo->prepare(Database::forUpdate(
                    'SELECT s.*,COALESCE(NULLIF(sn.display_name,""),p.name) display_name
                     FROM subscriptions s JOIN plans p ON p.id=s.plan_id
                     LEFT JOIN subscription_names sn ON sn.subscription_id=s.id AND sn.user_id=s.user_id
                     WHERE s.id=? AND s.user_id=? AND s.plan_id=? AND s.status IN ("active","expired")'
                ));
                $subscription->execute([$subscriptionId, (int) $user['id'], (int) $promo['plan_id']]);
                $targetSubscription = $subscription->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Выбранная подписка не подходит для этого промокода.');
                $currentExpiry = new \DateTimeImmutable((string) $targetSubscription['expires_at']);
                $now = new \DateTimeImmutable('now');
                $base = $currentExpiry > $now ? $currentExpiry : $now;
                $targetExpiresAt = $base->modify('+' . max(1, (int) $promo['duration_days']) . ' days')->format('Y-m-d H:i:s');
            }
            $payload = [
                'manual' => true,
                'kind' => 'promo',
                'promo_code' => $code,
                'promo_action' => $action,
                'subscription_id' => $targetSubscription ? (int) $targetSubscription['id'] : null,
                'target_expires_at' => $targetExpiresAt,
                'duration_days' => (int) $promo['duration_days'],
                'device_limit' => (int) $promo['device_limit'],
                'traffic_gb' => (int) $promo['traffic_gb'],
                'show_keys' => (int) $promo['show_keys'],
            ];
            $stmt = $pdo->prepare(
                'INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,correlation_id,provider_payload,paid_at)
                 VALUES (?,?,?,"yookassa",0,"RUB","paid",?,?,?,?)'
            );
            $stmt->execute([
                Id::uuid(),
                (int) $user['id'],
                (int) $promo['plan_id'],
                Id::uuid(),
                CorrelationContext::ensure(),
                json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                Database::now(),
            ]);
            $orderId = (int) $pdo->lastInsertId();
            $pdo->prepare('INSERT INTO promo_redemptions (promo_code,user_id,order_id,subscription_id,status) VALUES (?,?,?,?,"processing")')
                ->execute([$code, (int) $user['id'], $orderId, $targetSubscription ? (int) $targetSubscription['id'] : null]);
            $pdo->prepare('UPDATE promo_codes SET used_count=used_count+1 WHERE code=?')->execute([$code]);
            $actionId = null;
            $entitlement = null;
            if ($action === 'extend') {
                $actionId = EconomicActionService::actionId(EconomicActionService::SOURCE_PROMO, $orderId);
                $applied = $this->economicActions->applyInTransaction(
                    $pdo,
                    $actionId,
                    EconomicActionService::SOURCE_PROMO,
                    $orderId,
                    (int) $targetSubscription['id'],
                    EconomicActionService::DELTA_EXPIRES_DAYS,
                    (int) $promo['duration_days'],
                );
                $entitlement = $applied['entitlement'];
                $payload['target_expires_at'] = (string) $entitlement['expires_at'];
                $payload['economic_action_id'] = $actionId;
                $pdo->prepare('UPDATE orders SET provider_payload=? WHERE id=?')
                    ->execute([json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $orderId]);
                $pdo->prepare('UPDATE promo_redemptions SET economic_action_id=? WHERE promo_code=? AND user_id=?')
                    ->execute([$actionId, $code, (int) $user['id']]);
            }
            return [
                'order_id' => $orderId,
                'promo' => $promo,
                'action' => $action,
                'subscription' => $targetSubscription,
                'entitlement' => $entitlement,
                'economic_action_id' => $actionId,
            ];
        });

        try {
            if ($result['action'] === 'extend') {
                if (!$this->economicActions->dispatchAction((string) $result['economic_action_id'])) {
                    throw new RuntimeException('Синхронизация entitlement поставлена в очередь.');
                }
                $subscription = $result['entitlement'];
                $subscription['display_name'] = (string) $result['subscription']['display_name'];
            } else {
                $this->provisioning->provisionOrder((int) $result['order_id']);
                $stmt = Database::connection()->prepare('SELECT * FROM subscriptions WHERE source_order_id=?');
                $stmt->execute([(int) $result['order_id']]);
                $subscription = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Подписка по промокоду не создана.');
            }
            Database::connection()->prepare('UPDATE promo_redemptions SET subscription_id=?,status="active",error_message=NULL WHERE promo_code=? AND user_id=?')
                ->execute([(int) $subscription['id'], $code, (int) $user['id']]);
            $subscription['plan_name'] = $result['promo']['plan_name'];
            $subscription['promo_action'] = $result['action'];
            return $subscription;
        } catch (Throwable $exception) {
            Database::connection()->prepare('UPDATE promo_redemptions SET status="error",error_message=? WHERE promo_code=? AND user_id=?')
                ->execute([mb_substr($exception->getMessage(), 0, 5000), $code, (int) $user['id']]);
            throw new RuntimeException('Промокод принят, но выдача DNS не завершена: ' . $exception->getMessage(), 0, $exception);
        }
    }

    public function toggle(string $code): void
    {
        Database::connection()->prepare('UPDATE promo_codes SET is_active=CASE WHEN is_active=1 THEN 0 ELSE 1 END WHERE code=? AND is_active IN (0,1)')
            ->execute([self::normalize($code)]);
    }

    /** @return array{archived:bool,redemptions:int} */
    public function delete(string $code): array
    {
        $code = self::normalize($code);
        return Database::transaction(static function (PDO $pdo) use ($code): array {
            $stmt = $pdo->prepare(Database::forUpdate('SELECT code FROM promo_codes WHERE code=?'));
            $stmt->execute([$code]);
            if (!$stmt->fetchColumn()) {
                throw new RuntimeException('Промокод не найден.');
            }
            $redemptions = $pdo->prepare('SELECT COUNT(*) FROM promo_redemptions WHERE promo_code=?');
            $redemptions->execute([$code]);
            $count = (int) $redemptions->fetchColumn();
            if ($count > 0) {
                $pdo->prepare('UPDATE promo_codes SET is_active=-1 WHERE code=?')->execute([$code]);
                return ['archived' => true, 'redemptions' => $count];
            }
            $pdo->prepare('DELETE FROM promo_codes WHERE code=?')->execute([$code]);
            return ['archived' => false, 'redemptions' => 0];
        });
    }

    public function all(): array
    {
        $promoCodes = Database::connection()->query(
            'SELECT c.*,p.name plan_name,
                    (SELECT COUNT(*) FROM promo_redemptions r WHERE r.promo_code=c.code AND r.status="active") active_redemptions
             FROM promo_codes c JOIN plans p ON p.id=c.plan_id ORDER BY c.created_at DESC,c.code'
        )->fetchAll(PDO::FETCH_ASSOC);
        $redemptions = Database::connection()->query(
            'SELECT r.*,u.telegram_id,u.username,u.first_name,u.last_name,u.email,
                    COALESCE(NULLIF(sn.display_name,""),p.name) subscription_name
             FROM promo_redemptions r JOIN users u ON u.id=r.user_id
             LEFT JOIN subscriptions s ON s.id=r.subscription_id
             LEFT JOIN plans p ON p.id=s.plan_id
             LEFT JOIN subscription_names sn ON sn.subscription_id=s.id AND sn.user_id=s.user_id
             ORDER BY r.redeemed_at DESC,u.id'
        )->fetchAll(PDO::FETCH_ASSOC);
        $byCode = [];
        foreach ($redemptions as $redemption) {
            $byCode[(string) $redemption['promo_code']][] = $redemption;
        }
        foreach ($promoCodes as &$promoCode) {
            $promoCode['redemptions'] = $byCode[(string) $promoCode['code']] ?? [];
        }
        unset($promoCode);
        return $promoCodes;
    }

    private function assertAvailable(?array $promo, string $code, int $userId, ?PDO $pdo = null): void
    {
        if (!$promo || (int) $promo['is_active'] !== 1) {
            throw new RuntimeException('Промокод не найден или выключен.');
        }
        if ($promo['expires_at'] !== null && strtotime((string) $promo['expires_at']) < time()) {
            throw new RuntimeException('Срок активации промокода истёк.');
        }
        if ((int) $promo['used_count'] >= (int) $promo['max_uses']) {
            throw new RuntimeException('Лимит активаций промокода исчерпан.');
        }
        $used = ($pdo ?? Database::connection())->prepare('SELECT 1 FROM promo_redemptions WHERE promo_code=? AND user_id=?');
        $used->execute([$code, $userId]);
        if ($used->fetchColumn()) {
            throw new RuntimeException('Вы уже активировали этот промокод.');
        }
    }

    private function plan(int $planId): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT p.*,(SELECT COUNT(*) FROM plan_targets pt WHERE pt.plan_id=p.id) target_count FROM plans p WHERE p.id=?'
        );
        $stmt->execute([$planId]);
        $plan = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Тариф не найден.');
        if ((int) $plan['target_count'] < 1) {
            throw new RuntimeException('В тарифе не выбраны серверы.');
        }
        return $plan;
    }

    private static function normalize(string $code): string
    {
        return strtoupper(trim($code));
    }
}
