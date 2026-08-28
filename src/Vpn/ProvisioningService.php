<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Vpn;

use PDO;
use PDOException;
use RuntimeException;
use Throwable;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;
use Vpn\Cabinet\Core\Logger;
use Vpn\Cabinet\Domain\BotTextService;
use Vpn\Cabinet\Operations\CorrelationContext;
use Vpn\Cabinet\Product\ProductEventService;
use Vpn\Cabinet\Product\ProductEventTaxonomy;
use Vpn\Cabinet\Telegram\TelegramApi;

final class ProvisioningService
{
    public const DESIRED_ACTIVE = 'active';
    public const DESIRED_REVOKED = 'revoked';
    public const DESIRED_DELETED = 'deleted';

    public const RECONCILIATION_PENDING = 'pending';
    public const RECONCILIATION_ACTIVE = 'active';
    public const RECONCILIATION_REVOCATION_PENDING = 'revocation_pending';
    public const RECONCILIATION_REVOKED = 'revoked';

    private readonly \Closure $clientFactory;
    private readonly \Closure $clock;
    private readonly \Closure $tokenFactory;
    private readonly ?\Closure $afterRemoteEffect;

    public function __construct(
        private readonly TelegramApi $telegram = new TelegramApi(),
        ?callable $clientFactory = null,
        private readonly BotTextService $botTexts = new BotTextService(),
        ?callable $clock = null,
        ?callable $tokenFactory = null,
        ?callable $afterRemoteEffect = null,
        private readonly ProductEventService $productEvents = new ProductEventService(),
    ) {
        $this->clientFactory = $clientFactory !== null
            ? \Closure::fromCallable($clientFactory)
            : static fn (array $node): ThreeXUiClient => new ThreeXUiClient($node);
        $this->clock = $clock !== null ? \Closure::fromCallable($clock) : static fn (): int => time();
        $this->tokenFactory = $tokenFactory !== null ? \Closure::fromCallable($tokenFactory) : static fn (): string => Id::uuid();
        $this->afterRemoteEffect = $afterRemoteEffect !== null ? \Closure::fromCallable($afterRemoteEffect) : null;
    }

    public function provisionOrder(int $orderId, bool $force = false): void
    {
        $order = $this->orderDetails($orderId);
        CorrelationContext::run((string) ($order['correlation_id'] ?? ''), function () use ($orderId, $force, $order): void {
            $this->provisionOrderCorrelated($orderId, $force, $order);
        });
    }

    /** @param array<string,mixed> $order */
    private function provisionOrderCorrelated(int $orderId, bool $force, array $order): void
    {
        if ($order['status'] !== 'paid') {
            throw new RuntimeException('Нельзя выдать доступ по неоплаченному заказу');
        }
        $eventOrigin = $this->eventOrigin($order);
        if ($eventOrigin !== 'admin') {
            $this->productEvents->recordForOrderSafely(
                ProductEventTaxonomy::PAID,
                $orderId,
                $eventOrigin,
                [],
                (string) ($order['paid_at'] ?? Database::now()),
            );
        }
        $subscription = Database::retryingTransaction(function (PDO $pdo) use ($orderId, $order): array {
            $lock = $pdo->prepare(Database::forUpdate('SELECT id FROM orders WHERE id=?'));
            $lock->execute([$orderId]);
            if (!$lock->fetchColumn()) {
                throw new RuntimeException('Заказ не найден');
            }
            return $this->findByOrder($orderId) ?? $this->createSubscription($order);
        });
        // A subscription plan may be changed by an administrator after the
        // original payment. The order keeps the historical purchased plan,
        // while provisioning must always follow the subscription's current
        // plan and its current node targets.
        $targets = $this->targets((int) $subscription['plan_id']);
        if ($targets === []) {
            $message = 'В тарифе не настроены активные узлы и inbound ID';
            Database::connection()->prepare('UPDATE subscriptions SET status="error",last_error=? WHERE id=?')->execute([$message, $subscription['id']]);
            throw new RuntimeException($message);
        }
        if (strtotime((string) $subscription['expires_at']) <= ($this->clock)()) {
            $this->requestRevocation((int) $subscription['id']);
            return;
        }
        Database::connection()->prepare(
            'UPDATE subscriptions
             SET status=CASE WHEN status="active" THEN status ELSE "provisioning" END,
                 revocation_pending_at=NULL,last_error=NULL
             WHERE id=?'
        )->execute([$subscription['id']]);
        $this->productEvents->recordForSubscriptionSafely(
            ProductEventTaxonomy::PROVISIONING_STARTED,
            (int) $subscription['id'],
            $eventOrigin,
            [],
            (string) ($subscription['created_at'] ?? Database::now()),
        );

        $errors = [];
        $accessIds = [];
        foreach ($targets as $target) {
            try {
                $accessIds[] = $this->prepareProvisionTarget($subscription, $order, $target, $force);
            } catch (Throwable $exception) {
                $errors[] = $target['name'] . ': ' . $exception->getMessage();
                Logger::error('DNS target provisioning failed', [
                    'subscription_id' => $subscription['id'],
                    'node_id' => $target['node_id'],
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        foreach (array_values(array_unique($accessIds)) as $accessId) {
            try {
                $this->reconcileAccess((int) $accessId, $force);
            } catch (Throwable $exception) {
                $errors[] = 'Access #' . (int) $accessId . ': ' . $exception->getMessage();
                Logger::error('DNS access reconciliation failed', [
                    'subscription_id' => $subscription['id'],
                    'access_id' => (int) $accessId,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        if ($errors !== []) {
            $errorText = implode("\n", $errors);
            Database::connection()->prepare(
                'UPDATE subscriptions SET status=CASE WHEN status="active" THEN status ELSE "error" END,last_error=? WHERE id=?'
            )->execute([$errorText, $subscription['id']]);
            throw new RuntimeException($errorText);
        }
        if ($this->finalizeActiveSubscription((int) $subscription['id'])) {
            $this->productEvents->recordForSubscriptionSafely(
                ProductEventTaxonomy::PROVISIONED,
                (int) $subscription['id'],
                $eventOrigin,
            );
        }
    }

    public function createManualSubscription(
        int $userId,
        int $planId,
        ?int $durationDays = null,
        ?int $deviceLimit = null,
        ?int $trafficGb = null,
        ?bool $showKeys = null,
        string $kind = 'manual',
    ): array {
        if (!in_array($kind, ['manual', 'demo', 'demo_auto', 'promo'], true)) {
            throw new RuntimeException('Неизвестный тип ручной подписки.');
        }
        $stmt = Database::connection()->prepare('SELECT * FROM users WHERE id=?');
        $stmt->execute([$userId]);
        if (!$stmt->fetch(PDO::FETCH_ASSOC)) {
            throw new RuntimeException('Пользователь не найден.');
        }
        $stmt = Database::connection()->prepare('SELECT * FROM plans WHERE id=?');
        $stmt->execute([$planId]);
        $plan = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Тариф не найден.');
        $durationDays = max(1, min(3650, $durationDays ?? (int) $plan['duration_days']));
        $deviceLimit = max(1, min(100, $deviceLimit ?? (int) $plan['device_limit']));
        $trafficGb = max(0, min(100000, $trafficGb ?? (int) $plan['traffic_gb']));
        $showKeys = str_starts_with($kind, 'demo') ? false : ($showKeys ?? (bool) $plan['show_keys']);
        $payload = [
            'manual' => true,
            'kind' => $kind,
            'duration_days' => $durationDays,
            'device_limit' => $deviceLimit,
            'traffic_gb' => $trafficGb,
            'show_keys' => $showKeys ? 1 : 0,
        ];
        $orderId = Database::transaction(function (PDO $pdo) use ($userId, $planId, $payload): int {
            $stmt = $pdo->prepare(
                'INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,idempotency_key,correlation_id,provider_payload,paid_at)
                 VALUES (?,?,?,"yookassa",0,"RUB","paid",?,?,?,?)'
            );
            $stmt->execute([
                Id::uuid(),
                $userId,
                $planId,
                Id::uuid(),
                CorrelationContext::ensure(),
                json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                Database::now(),
            ]);
            $orderId = (int) $pdo->lastInsertId();
            $this->createSubscription($this->orderDetails($orderId));
            return $orderId;
        });
        $this->provisionOrder($orderId);
        return $this->findByOrder($orderId) ?? throw new RuntimeException('Подписка не создана.');
    }

    /** @return array{updated:int,failed:int,errors:list<string>} */
    public function applyNodeFlow(int $nodeId): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT n.*,COALESCE(ns.vpn_flow,"") vpn_flow
             FROM vpn_nodes n LEFT JOIN vpn_node_settings ns ON ns.node_id=n.id WHERE n.id=?'
        );
        $stmt->execute([$nodeId]);
        $node = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Узел не найден');
        $flow = (string) ($node['vpn_flow'] ?? '');
        if (!in_array($flow, ['', 'xtls-rprx-vision'], true)) {
            throw new RuntimeException('Для узла выбран неподдерживаемый Flow');
        }

        $stmt = Database::connection()->prepare(
            'SELECT a.* FROM vpn_accesses a
             JOIN subscriptions s ON s.id=a.subscription_id
             WHERE a.node_id=? AND s.status="active" AND s.expires_at>? ORDER BY a.id'
        );
        $stmt->execute([$nodeId, Database::now()]);
        $clientApi = ($this->clientFactory)($node);
        $updated = 0;
        $errors = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $access) {
            $inboundIds = json_decode((string) $access['inbound_ids'], true);
            $inboundIds = is_array($inboundIds) ? array_values(array_unique(array_map('intval', $inboundIds))) : [];
            if ($inboundIds === []) {
                $errors[] = (string) $access['client_email'] . ': не сохранены inbound ID';
                continue;
            }
            try {
                $clientApi->update(
                    (string) $access['client_email'],
                    (string) $access['client_uuid'],
                    $inboundIds,
                    ['flow' => $flow]
                );
                Database::connection()->prepare('UPDATE vpn_accesses SET last_error=NULL WHERE id=?')->execute([$access['id']]);
                $updated++;
            } catch (Throwable $exception) {
                $message = mb_substr('Flow: ' . $exception->getMessage(), 0, 5000);
                Database::connection()->prepare('UPDATE vpn_accesses SET last_error=? WHERE id=?')->execute([$message, $access['id']]);
                $errors[] = (string) $access['client_email'] . ': ' . $exception->getMessage();
            }
        }
        return ['updated' => $updated, 'failed' => count($errors), 'errors' => $errors];
    }

    public function expireDue(): int
    {
        $now = $this->now();
        $sql = 'SELECT s.* FROM subscriptions s
                WHERE s.status IN ("active","provisioning","error") AND s.expires_at <= ?';
        $parameters = [$now];
        if ((bool) Config::get('recurring.enabled', false)
            && (bool) Config::get('recurring.zero_amount_binding_enabled', false)
            && strtolower((string) Config::get('recurring.provider', 'yookassa')) === 'yookassa'
        ) {
            $sql .= ' AND NOT EXISTS (
                          SELECT 1 FROM subscription_renewal_policies p
                          WHERE p.subscription_id=s.id AND p.enabled=1 AND p.grace_until>?
                      )';
            $parameters[] = $now;
        }
        $stmt = Database::connection()->prepare($sql . ' ORDER BY s.id LIMIT 100');
        $stmt->execute($parameters);
        $count = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $subscription) {
            try {
                // The local subscription is closed before any remote call. A
                // failed node therefore cannot keep the public bearer usable.
                $this->requestRevocation((int) $subscription['id']);
                $count++;
            } catch (Throwable $exception) {
                Database::connection()->prepare('UPDATE subscriptions SET last_error=? WHERE id=?')->execute([$exception->getMessage(), $subscription['id']]);
                Logger::error('Failed to expire subscription', ['subscription_id' => $subscription['id'], 'error' => $exception->getMessage()]);
            }
        }
        return $count;
    }

    public function retrySubscription(int $subscriptionId): void
    {
        $stmt = Database::connection()->prepare('SELECT source_order_id FROM subscriptions WHERE id=?');
        $stmt->execute([$subscriptionId]);
        $orderId = (int) ($stmt->fetchColumn() ?: 0);
        if ($orderId < 1) {
            throw new RuntimeException('Подписка не найдена');
        }
        $this->provisionOrder($orderId, true);
    }

    /**
     * Marks every access of the subscription for a verified remote revoke.
     * The access rows themselves are the durable jobs; a failed or crashed
     * worker leaves desired_version > applied_version for cron reconciliation.
     */
    public function requestRevocation(int $subscriptionId, bool $deleteRemote = false): bool
    {
        $desiredState = $deleteRemote ? self::DESIRED_DELETED : self::DESIRED_REVOKED;
        $now = $this->now();
        $accessIds = Database::transaction(function (PDO $pdo) use ($subscriptionId, $desiredState, $now): array {
            $subscriptionStmt = $pdo->prepare(Database::forUpdate('SELECT id FROM subscriptions WHERE id=?'));
            $subscriptionStmt->execute([$subscriptionId]);
            if (!$subscriptionStmt->fetchColumn()) {
                throw new RuntimeException('Подписка не найдена');
            }
            $accessStmt = $pdo->prepare(Database::forUpdate('SELECT * FROM vpn_accesses WHERE subscription_id=? ORDER BY id'));
            $accessStmt->execute([$subscriptionId]);
            $accesses = $accessStmt->fetchAll(PDO::FETCH_ASSOC);
            $pdo->prepare(
                'UPDATE subscriptions
                 SET status="expired",revocation_pending_at=?,last_error=NULL,updated_at=?
                 WHERE id=?'
            )->execute([$accesses === [] ? null : $now, $now, $subscriptionId]);
            foreach ($accesses as $access) {
                $changed = (string) ($access['desired_state'] ?? '') !== $desiredState;
                $version = max((int) ($access['desired_version'] ?? 0), (int) ($access['applied_version'] ?? 0));
                if ($changed) {
                    $version++;
                }
                $fingerprint = hash('sha256', $desiredState . ':' . (string) ($access['remote_idempotency_key'] ?: $access['client_uuid']));
                $terminal = !$changed
                    && (int) ($access['applied_version'] ?? 0) >= $version
                    && (string) ($access['reconciliation_state'] ?? '') === self::RECONCILIATION_REVOKED;
                if ($terminal) {
                    continue;
                }
                $pdo->prepare(
                    'UPDATE vpn_accesses
                     SET desired_state=?,desired_version=?,desired_payload=NULL,desired_fingerprint=?,
                         reconciliation_state=?,status="pending",attempt=0,last_error=NULL,next_attempt_at=?,updated_at=?
                     WHERE id=?'
                )->execute([
                    $desiredState,
                    $version,
                    $fingerprint,
                    self::RECONCILIATION_REVOCATION_PENDING,
                    $now,
                    $now,
                    (int) $access['id'],
                ]);
            }
            return array_map('intval', array_column($accesses, 'id'));
        });
        @unlink(BASE_PATH . '/storage/cache/subscription-' . $subscriptionId . '.txt');

        $errors = [];
        foreach ($accessIds as $accessId) {
            try {
                $this->reconcileAccess($accessId, true);
            } catch (Throwable $exception) {
                $errors[] = 'Access #' . $accessId . ': ' . $exception->getMessage();
            }
        }
        $complete = $this->finalizeRevocation($subscriptionId);
        if ($errors !== []) {
            $message = implode('; ', $errors);
            Database::connection()->prepare('UPDATE subscriptions SET last_error=? WHERE id=?')->execute([$message, $subscriptionId]);
            throw new RuntimeException($message);
        }
        return $complete;
    }

    /** @return array{processed:int,applied:int,failed:int,busy:int,stale:int,pending:int} */
    public function reconcilePending(int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        $now = $this->now();
        $stmt = Database::connection()->prepare(
            'SELECT a.id,o.correlation_id FROM vpn_accesses a
             JOIN subscriptions s ON s.id=a.subscription_id
             JOIN orders o ON o.id=s.source_order_id
             WHERE a.desired_version>a.applied_version
               AND (a.next_attempt_at IS NULL OR a.next_attempt_at<=?)
               AND (a.lease_until IS NULL OR a.lease_until<=?)
             ORDER BY a.next_attempt_at,a.id LIMIT ' . $limit
        );
        $stmt->execute([$now, $now]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $result = ['processed' => 0, 'applied' => 0, 'failed' => 0, 'busy' => 0, 'stale' => 0, 'pending' => 0];
        foreach ($rows as $row) {
            $accessId = (int) $row['id'];
            CorrelationContext::run((string) ($row['correlation_id'] ?? ''), function () use ($accessId, &$result): void {
                $result['processed']++;
                try {
                    $status = $this->reconcileAccess($accessId);
                    if (array_key_exists($status, $result)) {
                        $result[$status]++;
                    }
                } catch (Throwable $exception) {
                    $result['failed']++;
                    Logger::error('VPN access reconciliation retry failed', ['access_id' => $accessId, 'error' => $exception->getMessage()]);
                }
            });
        }
        $result['pending'] = (int) Database::connection()->query(
            'SELECT COUNT(*) FROM vpn_accesses WHERE desired_version>applied_version'
        )->fetchColumn();
        $pendingSubscriptions = Database::connection()->query(
            'SELECT id FROM subscriptions WHERE revocation_pending_at IS NOT NULL ORDER BY id LIMIT 500'
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach (array_map('intval', $pendingSubscriptions) as $subscriptionId) {
            $this->finalizeRevocation($subscriptionId);
        }
        return $result;
    }

    /** @return 'applied'|'busy'|'current'|'stale' */
    public function reconcileAccess(int $accessId, bool $force = false): string
    {
        $access = $this->claimAccess($accessId, $force);
        if ($access === null) {
            return 'current';
        }
        if (($access['_claim'] ?? '') === 'busy') {
            return 'busy';
        }

        return CorrelationContext::run((string) ($access['correlation_id'] ?? ''), function () use ($access): string {
            return $this->reconcileClaimedAccess($access);
        });
    }

    /** @param array<string,mixed> $access @return 'applied'|'stale' */
    private function reconcileClaimedAccess(array $access): string
    {
        $desiredState = (string) $access['desired_state'];
        try {
            if (!in_array($desiredState, [self::DESIRED_ACTIVE, self::DESIRED_REVOKED, self::DESIRED_DELETED], true)) {
                throw new RuntimeException('Неизвестное desired state VPN access');
            }
            $result = $desiredState === self::DESIRED_ACTIVE
                ? $this->performProvision($access)
                : $this->performRevocation($access, $desiredState === self::DESIRED_DELETED);
        } catch (Throwable $exception) {
            $this->markAttemptFailed($access, $exception);
            throw $exception;
        }

        // Test/fault-injection hook deliberately runs outside the catch block:
        // an exception here models a process crash and leaves the lease intact.
        if ($this->afterRemoteEffect !== null) {
            ($this->afterRemoteEffect)($access, $result);
        }

        $applied = $desiredState === self::DESIRED_ACTIVE
            ? $this->finalizeProvisionedAccess($access, $result)
            : $this->finalizeRevokedAccess($access);
        if (!$applied) {
            $this->releaseStaleLease($access);
            return 'stale';
        }
        if ($desiredState === self::DESIRED_ACTIVE) {
            $this->finalizeActiveSubscription((int) $access['subscription_id']);
        } else {
            $this->finalizeRevocation((int) $access['subscription_id']);
        }
        return 'applied';
    }

    private function prepareProvisionTarget(array $subscription, array $order, array $target, bool $force): int
    {
        $inboundIds = json_decode((string) $target['inbound_ids'], true);
        $inboundIds = is_array($inboundIds)
            ? array_values(array_unique(array_filter(array_map('intval', $inboundIds), static fn (int $id): bool => $id > 0)))
            : [];
        sort($inboundIds);
        if ($inboundIds === []) {
            throw new RuntimeException('Пустой список inbound ID');
        }

        $access = Database::retryingTransaction(function (PDO $pdo) use ($subscription, $order, $target, $inboundIds): array {
            $stmt = $pdo->prepare(Database::forUpdate('SELECT * FROM vpn_accesses WHERE subscription_id=? AND node_id=?'));
            $stmt->execute([(int) $subscription['id'], (int) $target['node_id']]);
            $access = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($access === null) {
                $uuid = Id::uuid();
                $email = self::uniqueClientEmail(
                    $pdo,
                    (int) $target['node_id'],
                    (int) $subscription['id'],
                    self::clientName($order),
                );
                $insert = Database::isSqlite()
                    ? 'INSERT INTO vpn_accesses
                       (subscription_id,node_id,client_email,client_uuid,sub_id,inbound_ids,status,remote_idempotency_key,next_attempt_at)
                       VALUES (?,?,?,?,?,?,"pending",?,?) ON CONFLICT(subscription_id,node_id) DO NOTHING'
                    : 'INSERT INTO vpn_accesses
                       (subscription_id,node_id,client_email,client_uuid,sub_id,inbound_ids,status,remote_idempotency_key,next_attempt_at)
                       VALUES (?,?,?,?,?,?,"pending",?,?)
                       ON DUPLICATE KEY UPDATE subscription_id=VALUES(subscription_id)';
                $pdo->prepare($insert)->execute([
                    (int) $subscription['id'],
                    (int) $target['node_id'],
                    $email,
                    $uuid,
                    bin2hex(random_bytes(8)),
                    json_encode($inboundIds, JSON_THROW_ON_ERROR),
                    $uuid,
                    $this->now(),
                ]);
                $stmt->execute([(int) $subscription['id'], (int) $target['node_id']]);
                $access = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('VPN access не создан');
            }
            if (trim((string) ($access['remote_idempotency_key'] ?? '')) === '') {
                $pdo->prepare('UPDATE vpn_accesses SET remote_idempotency_key=? WHERE id=?')
                    ->execute([(string) $access['client_uuid'], (int) $access['id']]);
                $access['remote_idempotency_key'] = (string) $access['client_uuid'];
            }
            return $access;
        });

        $safeEmail = self::clientName(['first_name' => (string) $access['client_email'], 'user_id' => $order['user_id']]);
        if ($safeEmail !== (string) $access['client_email'] && (string) $access['status'] !== 'active') {
            $safeEmail = self::uniqueClientEmail(
                Database::connection(),
                (int) $target['node_id'],
                (int) $subscription['id'],
                $safeEmail,
            );
            Database::connection()->prepare(
                'UPDATE vpn_accesses SET client_email=?,remote_subscription_url=NULL,raw_links=NULL,remote_payload=NULL WHERE id=?'
            )->execute([$safeEmail, (int) $access['id']]);
            $access['client_email'] = $safeEmail;
        }

        $client = [
            'id' => (string) $access['client_uuid'],
            'password' => (string) $access['client_uuid'],
            'auth' => (string) $access['client_uuid'],
            'email' => (string) $access['client_email'],
            'subId' => (string) $access['sub_id'],
            'flow' => (string) ($target['vpn_flow'] ?? ''),
            'totalGB' => (int) $subscription['traffic_gb'] > 0 ? (int) $subscription['traffic_gb'] * 1073741824 : 0,
            'expiryTime' => strtotime((string) $subscription['expires_at']) * 1000,
            'limitIp' => (int) $subscription['device_limit'],
            'limitHwid' => (int) $subscription['device_limit'],
            'tgId' => (int) $order['telegram_id'] > 0 ? (int) $order['telegram_id'] : 0,
            'enable' => true,
            'reset' => 0,
            // client_uuid is the actual remote idempotency identity. The same
            // value in the comment makes manual 3X-UI reconciliation traceable.
            'comment' => 'VPN Cabinet access ' . (string) $access['remote_idempotency_key'],
        ];
        $desiredPayload = self::encodeDesiredPayload(['client' => $client, 'inbound_ids' => $inboundIds]);
        $fingerprint = hash('sha256', $desiredPayload);
        $now = $this->now();

        return Database::retryingTransaction(function (PDO $pdo) use ($access, $desiredPayload, $fingerprint, $inboundIds, $force, $now): int {
            $stmt = $pdo->prepare(Database::forUpdate('SELECT * FROM vpn_accesses WHERE id=?'));
            $stmt->execute([(int) $access['id']]);
            $current = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('VPN access не найден');
            $currentFingerprint = self::desiredPayloadFingerprint((string) ($current['desired_payload'] ?? ''));
            $changed = (string) ($current['desired_state'] ?? '') !== self::DESIRED_ACTIVE
                || !hash_equals($currentFingerprint, $fingerprint);
            if ($changed) {
                $version = max((int) ($current['desired_version'] ?? 0), (int) ($current['applied_version'] ?? 0)) + 1;
                $legacyStatus = (string) $current['status'] === 'active' ? 'active' : 'pending';
                $pdo->prepare(
                    'UPDATE vpn_accesses
                     SET inbound_ids=?,desired_state=?,desired_version=?,desired_payload=?,desired_fingerprint=?,
                         reconciliation_state=?,status=?,attempt=0,last_error=NULL,next_attempt_at=?,updated_at=?
                     WHERE id=?'
                )->execute([
                    json_encode($inboundIds, JSON_THROW_ON_ERROR),
                    self::DESIRED_ACTIVE,
                    $version,
                    $desiredPayload,
                    $fingerprint,
                    self::RECONCILIATION_PENDING,
                    $legacyStatus,
                    $now,
                    $now,
                    (int) $current['id'],
                ]);
            } elseif ($force) {
                // An explicit administrator/queue retry also repairs a client
                // removed out-of-band. The stable remote UUID keeps this safe,
                // while a new desired version fences an older response.
                $version = max((int) $current['desired_version'], (int) $current['applied_version']) + 1;
                $legacyStatus = (string) $current['status'] === 'active' ? 'active' : 'pending';
                $pdo->prepare(
                    'UPDATE vpn_accesses
                     SET desired_version=?,reconciliation_state=?,status=?,attempt=0,last_error=NULL,next_attempt_at=?,updated_at=?
                     WHERE id=?'
                )->execute([
                    $version,
                    self::RECONCILIATION_PENDING,
                    $legacyStatus,
                    $now,
                    $now,
                    (int) $current['id'],
                ]);
            }
            return (int) $current['id'];
        });
    }

    private function claimAccess(int $accessId, bool $force): ?array
    {
        $now = $this->now();
        $leaseToken = (string) ($this->tokenFactory)();
        if ($leaseToken === '' || strlen($leaseToken) > 96) {
            throw new RuntimeException('Некорректный lease token VPN access');
        }
        $leaseUntil = date('Y-m-d H:i:s', ($this->clock)() + 120);
        return Database::retryingTransaction(function (PDO $pdo) use ($accessId, $force, $now, $leaseToken, $leaseUntil): ?array {
            $stmt = $pdo->prepare(Database::forUpdate(
                'SELECT a.*,a.id access_id,n.name node_name,n.base_url,n.api_mode,n.api_token_encrypted,
                        n.username_encrypted,n.password_encrypted,n.credential_authority,n.auth_state,
                        n.verify_tls,n.tls_ca_file,n.subscription_url_template,n.is_active node_is_active,
                        o.correlation_id
                 FROM vpn_accesses a
                 JOIN vpn_nodes n ON n.id=a.node_id
                 JOIN subscriptions s ON s.id=a.subscription_id
                 JOIN orders o ON o.id=s.source_order_id
                 WHERE a.id=?'
            ));
            $stmt->execute([$accessId]);
            $access = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$access || (int) $access['applied_version'] >= (int) $access['desired_version']) {
                return null;
            }
            if (!empty($access['lease_token']) && (string) ($access['lease_until'] ?? '') > $now) {
                $access['_claim'] = 'busy';
                return $access;
            }
            if (!$force && !empty($access['next_attempt_at']) && (string) $access['next_attempt_at'] > $now) {
                return null;
            }
            $claim = $pdo->prepare(
                'UPDATE vpn_accesses
                 SET lease_token=?,lease_until=?,attempt=attempt+1,last_error=NULL,updated_at=?
                 WHERE id=? AND desired_version>applied_version AND (lease_until IS NULL OR lease_until<=?)'
            );
            $claim->execute([$leaseToken, $leaseUntil, $now, $accessId, $now]);
            if ($claim->rowCount() !== 1) {
                $access['_claim'] = 'busy';
                return $access;
            }
            $stmt->execute([$accessId]);
            $claimed = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('VPN access lease потерян');
            $claimed['_claim'] = 'claimed';
            return $claimed;
        });
    }

    /** @return array<string,mixed> */
    private function performProvision(array $access): array
    {
        $desired = json_decode((string) ($access['desired_payload'] ?? ''), true);
        $client = is_array($desired['client'] ?? null) ? $desired['client'] : null;
        $inboundIds = is_array($desired['inbound_ids'] ?? null)
            ? array_values(array_unique(array_filter(array_map('intval', $desired['inbound_ids']), static fn (int $id): bool => $id > 0)))
            : [];
        if ($client === null || $inboundIds === []) {
            throw new RuntimeException('Некорректное desired payload VPN access');
        }
        $clientApi = ($this->clientFactory)($access);
        $remote = $clientApi->provision($client, $inboundIds);
        $actualSubId = trim((string) ($remote['verified']['client']['subId'] ?? $client['subId'] ?? ''));
        if ($actualSubId === '' || strlen($actualSubId) > 64) {
            $actualSubId = (string) ($client['subId'] ?? $access['sub_id']);
        }
        $client['subId'] = $actualSubId;

        $rawLinks = method_exists($clientApi, 'clientLinks')
            ? (array) $clientApi->clientLinks((string) $access['client_email'], $actualSubId)
            : [];
        $rawLinks = array_values(array_unique(array_filter(array_map(
            static fn (mixed $link): string => trim((string) $link),
            $rawLinks,
        ), static fn (string $link): bool => preg_match('#^(vless|vmess|trojan|ss|hysteria2?|tuic|wireguard)://#i', $link) === 1)));
        $remoteUrls = [];
        $remoteUrl = '';
        $lastFetchError = null;
        if ($rawLinks === []) {
            if (method_exists($clientApi, 'subscriptionUrls')) {
                $remoteUrls = (array) $clientApi->subscriptionUrls($actualSubId, (string) $access['client_email']);
            } elseif (method_exists($clientApi, 'subscriptionUrl')) {
                $candidate = (string) ($clientApi->subscriptionUrl($actualSubId, (string) $access['client_email']) ?? '');
                if ($candidate !== '') {
                    $remoteUrls[] = $candidate;
                }
            }
            $remoteUrls = array_values(array_unique(array_filter(array_map(
                static fn (mixed $url): string => trim((string) $url),
                $remoteUrls,
            ))));
            if ($remoteUrls === []) {
                throw new RuntimeException('Клиент создан в 3X-UI, но API прямых ссылок пуст и URL подписки не определён. Обновите 3X-UI либо включите Subscription server');
            }
            foreach ($remoteUrls as $candidateUrl) {
                for ($attempt = 1; $attempt <= 4; $attempt++) {
                    try {
                        $rawLinks = self::extractLinks($clientApi->fetchPublicSubscription($candidateUrl));
                        if ($rawLinks !== []) {
                            $remoteUrl = $candidateUrl;
                            break 2;
                        }
                        $lastFetchError = new RuntimeException('3X-UI вернул пустую подписку');
                    } catch (Throwable $exception) {
                        $lastFetchError = $exception;
                        if (str_contains($exception->getMessage(), 'HTTP 404')) {
                            break;
                        }
                    }
                    if ($attempt < 4) {
                        usleep(250000 * (2 ** ($attempt - 1)));
                    }
                }
            }
        }
        if ($rawLinks === []) {
            throw new RuntimeException('Клиент создан в 3X-UI, но узел не вернул ключи по sub-ссылке: ' . ($lastFetchError?->getMessage() ?? 'пустой ответ'));
        }
        $desired['client'] = $client;
        return [
            'sub_id' => $actualSubId,
            'remote_subscription_url' => $remoteUrl !== '' ? $remoteUrl : null,
            'raw_links' => json_encode($rawLinks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'remote_payload' => json_encode($remote, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'desired_payload' => self::encodeDesiredPayload($desired),
        ];
    }

    /** @return array{revoked:bool} */
    private function performRevocation(array $access, bool $deleteRemote): array
    {
        $clientApi = ($this->clientFactory)($access);
        $inboundIds = json_decode((string) $access['inbound_ids'], true);
        $inboundIds = is_array($inboundIds) ? $inboundIds : [];
        if ($deleteRemote) {
            $clientApi->delete((string) $access['client_email'], (string) $access['client_uuid'], $inboundIds);
        } else {
            $clientApi->disable((string) $access['client_email'], (string) $access['client_uuid'], $inboundIds);
        }
        return ['revoked' => true];
    }

    private function finalizeProvisionedAccess(array $access, array $result): bool
    {
        $desiredPayload = (string) $result['desired_payload'];
        $stmt = Database::connection()->prepare(
            'UPDATE vpn_accesses
             SET sub_id=?,remote_subscription_url=?,raw_links=?,remote_payload=?,desired_payload=?,
                 desired_fingerprint=?,status="active",reconciliation_state=?,applied_version=?,
                 lease_token=NULL,lease_until=NULL,next_attempt_at=NULL,last_error=NULL,updated_at=?
             WHERE id=? AND lease_token=? AND desired_version=? AND desired_state=?'
        );
        $stmt->execute([
            (string) $result['sub_id'],
            $result['remote_subscription_url'],
            (string) $result['raw_links'],
            (string) $result['remote_payload'],
            $desiredPayload,
            hash('sha256', $desiredPayload),
            self::RECONCILIATION_ACTIVE,
            (int) $access['desired_version'],
            $this->now(),
            (int) $access['access_id'],
            (string) $access['lease_token'],
            (int) $access['desired_version'],
            self::DESIRED_ACTIVE,
        ]);
        return $stmt->rowCount() === 1;
    }

    private function finalizeRevokedAccess(array $access): bool
    {
        $stmt = Database::connection()->prepare(
            'UPDATE vpn_accesses
             SET status="disabled",reconciliation_state=?,applied_version=?,raw_links=NULL,remote_subscription_url=NULL,
                 lease_token=NULL,lease_until=NULL,next_attempt_at=NULL,last_error=NULL,updated_at=?
             WHERE id=? AND lease_token=? AND desired_version=? AND desired_state IN (?,?)'
        );
        $stmt->execute([
            self::RECONCILIATION_REVOKED,
            (int) $access['desired_version'],
            $this->now(),
            (int) $access['access_id'],
            (string) $access['lease_token'],
            (int) $access['desired_version'],
            self::DESIRED_REVOKED,
            self::DESIRED_DELETED,
        ]);
        return $stmt->rowCount() === 1;
    }

    private function markAttemptFailed(array $access, Throwable $exception): void
    {
        $attempt = max(1, (int) $access['attempt']);
        $delay = min(1800, 2 ** min(10, $attempt));
        $nextAttempt = date('Y-m-d H:i:s', ($this->clock)() + $delay);
        $desiredActive = (string) $access['desired_state'] === self::DESIRED_ACTIVE;
        $status = $desiredActive && (string) $access['status'] === 'active' ? 'active' : ($desiredActive ? 'error' : 'pending');
        $reconciliation = $desiredActive ? self::RECONCILIATION_PENDING : self::RECONCILIATION_REVOCATION_PENDING;
        $stmt = Database::connection()->prepare(
            'UPDATE vpn_accesses
             SET status=?,reconciliation_state=?,lease_token=NULL,lease_until=NULL,last_error=?,next_attempt_at=?,updated_at=?
             WHERE id=? AND lease_token=? AND desired_version=?'
        );
        $stmt->execute([
            $status,
            $reconciliation,
            mb_substr($exception->getMessage(), 0, 5000),
            $nextAttempt,
            $this->now(),
            (int) $access['access_id'],
            (string) $access['lease_token'],
            (int) $access['desired_version'],
        ]);
    }

    private function releaseStaleLease(array $access): void
    {
        Database::connection()->prepare(
            'UPDATE vpn_accesses SET lease_token=NULL,lease_until=NULL,next_attempt_at=?,updated_at=? WHERE id=? AND lease_token=?'
        )->execute([$this->now(), $this->now(), (int) $access['access_id'], (string) $access['lease_token']]);
    }

    private function finalizeActiveSubscription(int $subscriptionId): bool
    {
        $stmt = Database::connection()->prepare('SELECT * FROM subscriptions WHERE id=?');
        $stmt->execute([$subscriptionId]);
        $subscription = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!$subscription || (string) $subscription['status'] === 'expired' || strtotime((string) $subscription['expires_at']) <= ($this->clock)()) {
            return false;
        }
        $targets = $this->targets((int) $subscription['plan_id']);
        if ($targets === []) {
            return false;
        }
        $accessStmt = Database::connection()->prepare('SELECT * FROM vpn_accesses WHERE subscription_id=?');
        $accessStmt->execute([$subscriptionId]);
        $accesses = [];
        $accessRows = $accessStmt->fetchAll(PDO::FETCH_ASSOC);
        $accessStmt->closeCursor();
        foreach ($accessRows as $access) {
            $accesses[(int) $access['node_id']] = $access;
        }
        foreach ($targets as $target) {
            $access = $accesses[(int) $target['node_id']] ?? null;
            if (
                $access === null
                || (string) $access['desired_state'] !== self::DESIRED_ACTIVE
                || (string) $access['reconciliation_state'] !== self::RECONCILIATION_ACTIVE
                || (int) $access['applied_version'] < (int) $access['desired_version']
            ) {
                return false;
            }
        }

        $notify = $this->finalizeTransaction(function (PDO $pdo) use ($subscriptionId): bool {
            $lock = $pdo->prepare(Database::forUpdate('SELECT status,expires_at,ready_notified_at FROM subscriptions WHERE id=?'));
            $lock->execute([$subscriptionId]);
            $current = $lock->fetch(PDO::FETCH_ASSOC);
            if (!$current || (string) $current['status'] === 'expired' || strtotime((string) $current['expires_at']) <= ($this->clock)()) {
                return false;
            }
            $now = $this->now();
            $pdo->prepare(
                'UPDATE subscriptions
                 SET status="active",provisioned_at=COALESCE(provisioned_at,?),last_error=NULL,revocation_pending_at=NULL,updated_at=?
                 WHERE id=?'
            )->execute([$now, $now, $subscriptionId]);
            if (!empty($current['ready_notified_at'])) {
                return false;
            }
            $claimed = $pdo->prepare('UPDATE subscriptions SET ready_notified_at=? WHERE id=? AND ready_notified_at IS NULL');
            $claimed->execute([$now, $subscriptionId]);
            return $claimed->rowCount() === 1;
        });
        @unlink(BASE_PATH . '/storage/cache/subscription-' . $subscriptionId . '.txt');
        if ($notify) {
            $this->notifyReady($subscriptionId);
        }
        return true;
    }

    private function finalizeRevocation(int $subscriptionId): bool
    {
        return $this->finalizeTransaction(function (PDO $pdo) use ($subscriptionId): bool {
            $lock = $pdo->prepare(Database::forUpdate('SELECT id,revocation_pending_at FROM subscriptions WHERE id=?'));
            $lock->execute([$subscriptionId]);
            $subscription = $lock->fetch(PDO::FETCH_ASSOC);
            if (!$subscription) {
                return false;
            }
            $pending = $pdo->prepare(
                'SELECT COUNT(*) FROM vpn_accesses
                 WHERE subscription_id=?
                   AND (desired_state NOT IN (?,?) OR reconciliation_state<>? OR applied_version<desired_version)'
            );
            $pending->execute([
                $subscriptionId,
                self::DESIRED_REVOKED,
                self::DESIRED_DELETED,
                self::RECONCILIATION_REVOKED,
            ]);
            if ((int) $pending->fetchColumn() > 0) {
                return false;
            }
            $pdo->prepare(
                'UPDATE subscriptions SET status="expired",revocation_pending_at=NULL,last_error=NULL,updated_at=? WHERE id=?'
            )->execute([$this->now(), $subscriptionId]);
            return true;
        });
    }

    private function finalizeTransaction(callable $callback): mixed
    {
        $attempt = 0;
        while (true) {
            try {
                return Database::transaction($callback);
            } catch (PDOException $exception) {
                $attempt++;
                $sqliteBusy = Database::isSqlite()
                    && str_contains(strtolower($exception->getMessage()), 'database is locked');
                $mysqlConcurrency = !Database::isSqlite()
                    && Database::isRetryableMysqlConcurrencyError($exception);
                if ($attempt > 3 || (!$sqliteBusy && !$mysqlConcurrency)) {
                    throw $exception;
                }
                // Conditional finalizers are database-only and safe to retry
                // after SQLite busy or an InnoDB deadlock/lock timeout.
                usleep(25000 * $attempt);
            }
        }
    }

    private function createSubscription(array $order): array
    {
        $providerPayload = json_decode((string) ($order['provider_payload'] ?? ''), true);
        if (is_array($providerPayload) && ($providerPayload['manual'] ?? false) === true) {
            $order['duration_days'] = max(1, min(3650, (int) ($providerPayload['duration_days'] ?? $order['duration_days'])));
            $order['device_limit'] = max(1, min(100, (int) ($providerPayload['device_limit'] ?? $order['device_limit'])));
            $order['traffic_gb'] = max(0, min(100000, (int) ($providerPayload['traffic_gb'] ?? $order['traffic_gb'])));
            $order['show_keys'] = !empty($providerPayload['show_keys']) ? 1 : 0;
        }
        $starts = new \DateTimeImmutable('now');
        $expires = $starts->modify('+' . (int) $order['duration_days'] . ' days');
        $stmt = Database::connection()->prepare(
            'INSERT INTO subscriptions (user_id, plan_id, source_order_id, status, subscription_token, device_limit, traffic_gb, show_keys, starts_at, expires_at)
             VALUES (?, ?, ?, "provisioning", ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $order['user_id'],
            $order['plan_id'],
            $order['id'],
            Id::token(16),
            $order['device_limit'],
            $order['traffic_gb'],
            $order['show_keys'],
            $starts->format('Y-m-d H:i:s'),
            $expires->format('Y-m-d H:i:s'),
        ]);
        return $this->findByOrder((int) $order['id']) ?? throw new RuntimeException('Подписка не создана');
    }

    private function orderDetails(int $orderId): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT o.*, p.name AS plan_name, COALESCE(opp.duration_days,p.duration_days) duration_days, p.device_limit, p.traffic_gb, p.show_keys,
                    u.telegram_id, u.first_name, u.last_name, u.username, u.email user_email
             FROM orders o JOIN plans p ON p.id=o.plan_id JOIN users u ON u.id=o.user_id
             LEFT JOIN order_plan_periods opp ON opp.order_id=o.id WHERE o.id=?'
        );
        $stmt->execute([$orderId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Заказ не найден');
    }

    /** @param array<string,mixed> $order */
    private function eventOrigin(array $order): string
    {
        $payload = json_decode((string) ($order['provider_payload'] ?? ''), true);
        if (is_array($payload) && ($payload['manual'] ?? false) === true) {
            return 'admin';
        }
        return 'checkout';
    }

    private function findByOrder(int $orderId): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM subscriptions WHERE source_order_id=?');
        $stmt->execute([$orderId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function targets(int $planId): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT pt.node_id,pt.inbound_ids,n.*,COALESCE(ns.vpn_flow,"") vpn_flow
             FROM plan_targets pt JOIN vpn_nodes n ON n.id=pt.node_id
             LEFT JOIN vpn_node_settings ns ON ns.node_id=n.id
             WHERE pt.plan_id=? AND n.is_active=1 ORDER BY n.id'
        );
        $stmt->execute([$planId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function clientName(array $order): string
    {
        $name = trim((string) ($order['first_name'] ?? '') . ' ' . (string) ($order['last_name'] ?? ''));
        if ($name === '') {
            $name = trim((string) ($order['username'] ?? ''));
        }
        if ($name === '') {
            $name = trim((string) ($order['user_email'] ?? ''));
        }
        if ($name === '') {
            $name = 'Клиент #' . (int) $order['user_id'];
        }
        $name = preg_replace('~[\\\\/\s\x00-\x1F\x7F]+~u', '_', $name) ?? '';
        $name = preg_replace('/_+/u', '_', trim($name, '_')) ?? '';
        if ($name === '') {
            $name = 'client_' . max(1, (int) ($order['user_id'] ?? 0));
        }
        return mb_substr($name, 0, 190);
    }

    private static function uniqueClientEmail(PDO $pdo, int $nodeId, int $subscriptionId, string $preferred): string
    {
        $collision = $pdo->prepare('SELECT 1 FROM vpn_accesses WHERE node_id=? AND client_email=? AND subscription_id!=? LIMIT 1');
        $collision->execute([$nodeId, $preferred, $subscriptionId]);
        if (!$collision->fetchColumn()) {
            return $preferred;
        }
        $suffix = '_sub_' . $subscriptionId;
        return mb_substr($preferred, 0, 190 - mb_strlen($suffix)) . $suffix;
    }

    /** @param array<string,mixed> $payload */
    private static function encodeDesiredPayload(array $payload): string
    {
        return json_encode(
            self::canonicalDesiredValue($payload),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }

    private static function desiredPayloadFingerprint(string $payload): string
    {
        if ($payload === '') {
            return '';
        }
        $decoded = json_decode($payload, true);
        if (!is_array($decoded)) {
            return '';
        }
        return hash('sha256', self::encodeDesiredPayload($decoded));
    }

    private static function canonicalDesiredValue(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(self::canonicalDesiredValue(...), $value);
        }
        ksort($value, SORT_STRING);
        foreach ($value as $key => $item) {
            $value[$key] = self::canonicalDesiredValue($item);
        }
        return $value;
    }

    private function now(): string
    {
        return date('Y-m-d H:i:s', (int) ($this->clock)());
    }

    private function notifyReady(int $subscriptionId): void
    {
        $stmt = Database::connection()->prepare(
            'SELECT s.*, p.name AS plan_name, u.telegram_id FROM subscriptions s JOIN plans p ON p.id=s.plan_id JOIN users u ON u.id=s.user_id WHERE s.id=?'
        );
        $stmt->execute([$subscriptionId]);
        $subscription = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$subscription) {
            return;
        }
        $url = rtrim((string) Config::get('app.subscription_url'), '/') . '/s/' . $subscription['subscription_token'];
        $text = $this->botTexts->render('access_ready', [
            'plan' => self::e($subscription['plan_name']),
            'expires' => date('d.m.Y H:i', strtotime((string) $subscription['expires_at'])),
            'devices' => (int) $subscription['device_limit'],
            'url' => self::e($url),
        ]);
        try {
            $this->telegram->sendMessage((int) $subscription['telegram_id'], $text, [
                'inline_keyboard' => [[['text' => $this->botTexts->render('button_open_subscription_page'), 'url' => $url . '/view']]],
            ]);
        } catch (Throwable $exception) {
            Logger::warning('DNS access is ready, but Telegram notification failed', [
                'subscription_id' => $subscriptionId,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /** @return list<string> */
    public static function extractLinks(string $payload): array
    {
        $trimmed = trim($payload);
        $decoded = base64_decode(str_replace(["\r", "\n", ' '], '', $trimmed), true);
        if ($decoded !== false && str_contains($decoded, '://')) {
            $trimmed = $decoded;
        }
        $links = [];
        foreach (preg_split('/\R+/', $trimmed) ?: [] as $line) {
            $line = trim($line);
            if (preg_match('#^(vless|vmess|trojan|ss|hysteria2?|tuic|wireguard)://#i', $line)) {
                $links[] = $line;
            }
        }
        return array_values(array_unique($links));
    }

    private static function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
