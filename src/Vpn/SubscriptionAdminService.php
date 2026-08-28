<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Vpn;

use PDO;
use RuntimeException;
use Throwable;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;

final class SubscriptionAdminService
{
    private readonly \Closure $clientFactory;

    public function __construct(
        private readonly ProvisioningService $provisioning = new ProvisioningService(),
        ?callable $clientFactory = null,
    )
    {
        $this->clientFactory = $clientFactory !== null
            ? \Closure::fromCallable($clientFactory)
            : static fn (array $node): object => new ThreeXUiClient($node);
    }

    public function adjustDays(int $subscriptionId, int $days): array
    {
        if ($days === 0 || abs($days) > 3650) {
            throw new RuntimeException('Изменение срока должно быть от -3650 до 3650 дней.');
        }
        $subscription = $this->find($subscriptionId);
        $currentExpiry = new \DateTimeImmutable((string) $subscription['expires_at']);
        $now = new \DateTimeImmutable('now');
        $base = $days > 0 && $currentExpiry < $now ? $now : $currentExpiry;
        $newExpiry = $base->modify(($days > 0 ? '+' : '') . $days . ' days');
        $active = $newExpiry > $now;
        Database::connection()->prepare('UPDATE subscriptions SET expires_at=?,status=?,last_error=NULL,updated_at=? WHERE id=?')
            ->execute([$newExpiry->format('Y-m-d H:i:s'), $active ? 'active' : 'expired', Database::now(), $subscriptionId]);
        $subscription['expires_at'] = $newExpiry->format('Y-m-d H:i:s');
        $subscription['status'] = $active ? 'active' : 'expired';
        $this->syncRemote($subscription, $active);
        return $this->find($subscriptionId);
    }

    public function setExpiration(int $subscriptionId, string $expiresAt): array
    {
        $expiresAt = trim($expiresAt);
        $newExpiry = \DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i', $expiresAt);
        if (!$newExpiry || $newExpiry->format('Y-m-d\\TH:i') !== $expiresAt) {
            throw new RuntimeException('Укажите корректную дату и время окончания подписки.');
        }
        $subscription = $this->find($subscriptionId);
        $active = $newExpiry > new \DateTimeImmutable('now');
        Database::connection()->prepare('UPDATE subscriptions SET expires_at=?,status=?,last_error=NULL,updated_at=? WHERE id=?')
            ->execute([$newExpiry->format('Y-m-d H:i:s'), $active ? 'active' : 'expired', Database::now(), $subscriptionId]);
        $subscription['expires_at'] = $newExpiry->format('Y-m-d H:i:s');
        $subscription['status'] = $active ? 'active' : 'expired';
        $this->syncRemote($subscription, $active);
        return $this->find($subscriptionId);
    }

    public function updateLimits(int $subscriptionId, int $deviceLimit, int $trafficGb): array
    {
        $deviceLimit = max(1, min(100, $deviceLimit));
        $trafficGb = max(0, min(100000, $trafficGb));
        Database::connection()->prepare('UPDATE subscriptions SET device_limit=?,traffic_gb=?,updated_at=? WHERE id=?')
            ->execute([$deviceLimit, $trafficGb, Database::now(), $subscriptionId]);
        $subscription = $this->find($subscriptionId);
        $this->syncRemote($subscription, $subscription['status'] === 'active' && strtotime((string) $subscription['expires_at']) > time());
        return $this->find($subscriptionId);
    }

    public function syncEntitlement(int $subscriptionId): array
    {
        $subscription = $this->find($subscriptionId);
        $this->syncRemote(
            $subscription,
            $subscription['status'] === 'active' && strtotime((string) $subscription['expires_at']) > time(),
        );
        return $this->find($subscriptionId);
    }

    public function updateDeviceLimit(int $subscriptionId, int $deviceLimit): array
    {
        $subscription = $this->find($subscriptionId);
        return $this->updateLimits($subscriptionId, $deviceLimit, (int) $subscription['traffic_gb']);
    }

    public function resetTraffic(int $subscriptionId): array
    {
        $subscription = $this->find($subscriptionId);
        $stmt = Database::connection()->prepare(
            'SELECT a.*,a.id access_id,n.name node_name,n.base_url,n.api_mode,n.api_token_encrypted,n.username_encrypted,n.password_encrypted,n.credential_authority,n.auth_state,n.verify_tls,n.tls_ca_file,n.subscription_url_template
             FROM vpn_accesses a JOIN vpn_nodes n ON n.id=a.node_id WHERE a.subscription_id=?'
        );
        $stmt->execute([$subscriptionId]);
        $accesses = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($accesses === []) {
            throw new RuntimeException('У подписки нет выданных доступов 3X-UI.');
        }
        $errors = [];
        foreach ($accesses as $access) {
            try {
                ($this->clientFactory)($access)->resetTraffic(
                    (string) $access['client_email'],
                    json_decode((string) $access['inbound_ids'], true) ?: [],
                );
                Database::connection()->prepare('UPDATE vpn_connection_activity SET upload_bytes=0,download_bytes=0,synced_at=? WHERE access_id=?')
                    ->execute([Database::now(), (int) $access['access_id']]);
            } catch (Throwable $exception) {
                $errors[] = (string) $access['node_name'] . ': ' . $exception->getMessage();
            }
        }
        if ($errors !== []) {
            throw new RuntimeException('Трафик не сброшен на всех узлах: ' . implode('; ', $errors));
        }
        @unlink(BASE_PATH . '/storage/cache/subscription-' . $subscriptionId . '.txt');
        return $subscription;
    }

    public function changePlan(int $subscriptionId, int $planId): array
    {
        $subscription = $this->find($subscriptionId);
        $stmt = Database::connection()->prepare(
            'SELECT p.*,COUNT(n.id) target_count
             FROM plans p
             LEFT JOIN plan_targets pt ON pt.plan_id=p.id
             LEFT JOIN vpn_nodes n ON n.id=pt.node_id AND n.is_active=1
             WHERE p.id=? AND p.is_active=1 GROUP BY p.id'
        );
        $stmt->execute([$planId]);
        $plan = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Активный тариф не найден.');
        if ((int) $plan['target_count'] < 1) {
            throw new RuntimeException('В выбранном тарифе нет активных узлов.');
        }

        $active = strtotime((string) $subscription['expires_at']) > time()
            && in_array((string) $subscription['status'], ['active', 'provisioning', 'error'], true);
        if ((int) $subscription['plan_id'] !== $planId) {
            // Do not switch the local plan while the old remote access cannot
            // be revoked: otherwise a retry could leave two usable tariffs.
            $this->deleteRemoteAccesses($subscriptionId);
            Database::transaction(static function (PDO $pdo) use ($subscriptionId, $planId, $plan, $active): void {
                $pdo->prepare('DELETE FROM device_registrations WHERE subscription_id=?')->execute([$subscriptionId]);
                $pdo->prepare('DELETE FROM vpn_accesses WHERE subscription_id=?')->execute([$subscriptionId]);
                $pdo->prepare(
                    'UPDATE subscriptions
                     SET plan_id=?,device_limit=?,traffic_gb=?,show_keys=?,status=?,provisioned_at=NULL,last_error=NULL,updated_at=?
                     WHERE id=?'
                )->execute([
                    $planId,
                    max(1, min(100, (int) $plan['device_limit'])),
                    max(0, min(100000, (int) $plan['traffic_gb'])),
                    !empty($plan['show_keys']) ? 1 : 0,
                    $active ? 'provisioning' : 'expired',
                    Database::now(),
                    $subscriptionId,
                ]);
            });
            @unlink(BASE_PATH . '/storage/cache/subscription-' . $subscriptionId . '.txt');
        } else {
            Database::connection()->prepare(
                'UPDATE subscriptions SET device_limit=?,traffic_gb=?,show_keys=?,last_error=NULL,updated_at=? WHERE id=?'
            )->execute([
                max(1, min(100, (int) $plan['device_limit'])),
                max(0, min(100000, (int) $plan['traffic_gb'])),
                !empty($plan['show_keys']) ? 1 : 0,
                Database::now(),
                $subscriptionId,
            ]);
        }
        Database::connection()->prepare('DELETE FROM subscription_traffic_reset_state WHERE subscription_id=?')
            ->execute([$subscriptionId]);

        if ($active) {
            // Force provisioning also makes a retried queue job idempotent:
            // partially created targets are verified and completed.
            $this->provisioning->retrySubscription($subscriptionId);
        }
        return $this->find($subscriptionId);
    }

    public function rotateAccess(int $subscriptionId): array
    {
        $subscription = $this->find($subscriptionId);
        $this->deleteRemoteAccesses($subscriptionId);
        Database::transaction(static function (PDO $pdo) use ($subscriptionId): void {
            $pdo->prepare('DELETE FROM device_registrations WHERE subscription_id=?')->execute([$subscriptionId]);
            $pdo->prepare('DELETE FROM vpn_accesses WHERE subscription_id=?')->execute([$subscriptionId]);
            $pdo->prepare('UPDATE subscriptions SET subscription_token=?,status="provisioning",provisioned_at=NULL,last_error=NULL,updated_at=? WHERE id=?')
                ->execute([Id::token(16), Database::now(), $subscriptionId]);
        });
        @unlink(BASE_PATH . '/storage/cache/subscription-' . $subscriptionId . '.txt');
        $this->provisioning->retrySubscription($subscriptionId);
        return $this->find($subscriptionId);
    }

    public function deleteSubscription(int $subscriptionId): int
    {
        $subscription = $this->find($subscriptionId);
        $planName = $this->planName((int) $subscription['plan_id']);
        $this->deleteRemoteAccesses($subscriptionId);
        Database::transaction(static function (PDO $pdo) use ($subscription, $subscriptionId, $planName): void {
            self::saveTombstone($pdo, (string) $subscription['subscription_token'], $planName);
            $pdo->prepare('DELETE FROM device_upgrade_orders WHERE subscription_id=?')->execute([$subscriptionId]);
            $pdo->prepare('DELETE FROM traffic_addon_orders WHERE subscription_id=?')->execute([$subscriptionId]);
            $pdo->prepare('DELETE FROM subscription_traffic_reset_state WHERE subscription_id=?')->execute([$subscriptionId]);
            $pdo->prepare('UPDATE subscription_renewal_orders SET subscription_id=NULL WHERE subscription_id=?')->execute([$subscriptionId]);
            $pdo->prepare('DELETE FROM subscription_names WHERE subscription_id=?')->execute([$subscriptionId]);
            $pdo->prepare('DELETE FROM subscriptions WHERE id=?')->execute([$subscriptionId]);
        });
        @unlink(BASE_PATH . '/storage/cache/subscription-' . $subscriptionId . '.txt');
        return (int) $subscription['user_id'];
    }

    public function deleteUser(int $userId): void
    {
        $exists = Database::connection()->prepare('SELECT id FROM users WHERE id=?');
        $exists->execute([$userId]);
        if (!$exists->fetchColumn()) {
            throw new RuntimeException('Клиент не найден.');
        }
        $subscriptions = Database::connection()->prepare(
            'SELECT s.id,s.subscription_token,p.name AS plan_name
             FROM subscriptions s JOIN plans p ON p.id=s.plan_id WHERE s.user_id=? ORDER BY s.id'
        );
        $subscriptions->execute([$userId]);
        $subscriptionRows = $subscriptions->fetchAll(PDO::FETCH_ASSOC);
        $subscriptionIds = array_map(static fn (array $row): int => (int) $row['id'], $subscriptionRows);
        foreach ($subscriptionIds as $subscriptionId) {
            $this->deleteRemoteAccesses($subscriptionId);
        }
        Database::transaction(static function (PDO $pdo) use ($userId, $subscriptionRows): void {
            foreach ($subscriptionRows as $subscription) {
                self::saveTombstone($pdo, (string) $subscription['subscription_token'], (string) $subscription['plan_name']);
            }
            $pdo->prepare('DELETE FROM catalog_orders WHERE user_id=?')->execute([$userId]);
            $pdo->prepare('DELETE FROM device_upgrade_orders WHERE user_id=?')->execute([$userId]);
            $pdo->prepare('DELETE FROM traffic_addon_orders WHERE user_id=?')->execute([$userId]);
            $pdo->prepare('DELETE FROM subscription_renewal_orders WHERE user_id=?')->execute([$userId]);
            $pdo->prepare('DELETE FROM subscription_names WHERE user_id=?')->execute([$userId]);
            $pdo->prepare('DELETE FROM subscriptions WHERE user_id=?')->execute([$userId]);
            // Subscription deletion cascades T20 policies, attempts, financial
            // events and notification rows. Remove the now-unreferenced
            // mandates before the existing hard user delete reaches its
            // fail-closed user foreign key.
            $pdo->prepare('DELETE FROM recurring_mandates WHERE user_id=?')->execute([$userId]);
            $pdo->prepare('DELETE FROM tickets WHERE user_id=?')->execute([$userId]);
            $pdo->prepare('DELETE FROM order_plan_periods WHERE order_id IN (SELECT id FROM orders WHERE user_id=?)')->execute([$userId]);
            $pdo->prepare('DELETE FROM orders WHERE user_id=?')->execute([$userId]);
            $pdo->prepare('DELETE FROM users WHERE id=?')->execute([$userId]);
        });
        foreach ($subscriptionIds as $subscriptionId) {
            @unlink(BASE_PATH . '/storage/cache/subscription-' . $subscriptionId . '.txt');
        }
    }

    private function find(int $subscriptionId): array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM subscriptions WHERE id=?');
        $stmt->execute([$subscriptionId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Подписка не найдена.');
    }

    private function planName(int $planId): string
    {
        $stmt = Database::connection()->prepare('SELECT name FROM plans WHERE id=?');
        $stmt->execute([$planId]);
        return (string) ($stmt->fetchColumn() ?: 'DNS');
    }

    private static function saveTombstone(PDO $pdo, string $token, string $planName): void
    {
        $sql = Database::isSqlite()
            ? 'INSERT INTO subscription_tombstones (subscription_token,plan_name,deleted_at) VALUES (?,?,?) ON CONFLICT(subscription_token) DO UPDATE SET plan_name=excluded.plan_name,deleted_at=excluded.deleted_at'
            : 'INSERT INTO subscription_tombstones (subscription_token,plan_name,deleted_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE plan_name=VALUES(plan_name),deleted_at=VALUES(deleted_at)';
        $pdo->prepare($sql)->execute([$token, mb_substr($planName, 0, 190), Database::now()]);
    }

    private function syncRemote(array $subscription, bool $enable): void
    {
        $accesses = Database::connection()->prepare('SELECT COUNT(*) FROM vpn_accesses WHERE subscription_id=?');
        $accesses->execute([(int) $subscription['id']]);
        if ((int) $accesses->fetchColumn() === 0) {
            return;
        }
        if ($enable) {
            $this->provisioning->retrySubscription((int) $subscription['id']);
        } else {
            $this->provisioning->requestRevocation((int) $subscription['id']);
        }
    }

    private function deleteRemoteAccesses(int $subscriptionId): void
    {
        if (!$this->provisioning->requestRevocation($subscriptionId, true)) {
            throw new RuntimeException('Удаление клиентов 3X-UI ожидает завершения активного lease. Повторите действие позже.');
        }
    }
}
