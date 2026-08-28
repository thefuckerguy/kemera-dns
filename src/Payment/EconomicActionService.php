<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Payment;

use Closure;
use DateTimeImmutable;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;
use Vpn\Cabinet\Core\Logger;
use Vpn\Cabinet\Operations\CorrelationContext;
use Vpn\Cabinet\Vpn\SubscriptionAdminService;

final class EconomicActionService
{
    public const SOURCE_DEVICE_UPGRADE = 'device_upgrade';
    public const SOURCE_TRAFFIC_ADDON = 'traffic_addon';
    public const SOURCE_RENEWAL = 'subscription_renewal';
    public const SOURCE_PROMO = 'promo';

    public const DELTA_DEVICE_LIMIT = 'device_limit';
    public const DELTA_TRAFFIC_GB = 'traffic_gb';
    public const DELTA_EXPIRES_DAYS = 'expires_days';

    public const STATUS_PENDING = 'pending';
    public const STATUS_APPLIED = 'applied';

    private const EFFECT_SYNC_ENTITLEMENT = 'sync_entitlement';
    private const OUTBOX_STALE_SECONDS = 600;

    private readonly Closure $synchronizer;

    /** @param callable(int,string):void|null $synchronizer */
    public function __construct(?callable $synchronizer = null)
    {
        $this->synchronizer = $synchronizer !== null
            ? Closure::fromCallable($synchronizer)
            : static function (int $subscriptionId, string $effectType): void {
                if ($effectType !== self::EFFECT_SYNC_ENTITLEMENT) {
                    throw new RuntimeException('Unknown economic action outbox effect.');
                }
                (new SubscriptionAdminService())->syncEntitlement($subscriptionId);
            };
    }

    public static function actionId(string $sourceType, string|int $sourceOrderId): string
    {
        $sourceOrderId = trim((string) $sourceOrderId);
        if ($sourceOrderId === '') {
            throw new RuntimeException('Economic action source order id is required.');
        }
        $actionId = $sourceType . ':' . $sourceOrderId;
        if (strlen($actionId) > 96) {
            throw new RuntimeException('Economic action id is too long.');
        }
        return $actionId;
    }

    /** @return array{action:array,entitlement:array,created:bool} */
    public function apply(
        string $actionId,
        string $sourceType,
        string|int $sourceOrderId,
        int $subscriptionId,
        string $deltaType,
        int $deltaValue,
    ): array {
        return Database::retryingTransaction(fn (PDO $pdo): array => $this->applyInTransaction(
            $pdo,
            $actionId,
            $sourceType,
            $sourceOrderId,
            $subscriptionId,
            $deltaType,
            $deltaValue,
        ));
    }

    /** @return array{action:array,entitlement:array,created:bool} */
    public function applyInTransaction(
        PDO $pdo,
        string $actionId,
        string $sourceType,
        string|int $sourceOrderId,
        int $subscriptionId,
        string $deltaType,
        int $deltaValue,
    ): array {
        $sourceOrderId = trim((string) $sourceOrderId);
        $this->assertInput($actionId, $sourceType, $sourceOrderId, $subscriptionId, $deltaType, $deltaValue);

        $existing = $pdo->prepare(Database::forUpdate(
            'SELECT * FROM economic_actions WHERE action_id=? OR (source_type=? AND source_order_id=?) LIMIT 1'
        ));
        $existing->execute([$actionId, $sourceType, $sourceOrderId]);
        $action = $existing->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($action !== null) {
            $this->assertSameAction($action, $actionId, $sourceType, $sourceOrderId, $subscriptionId, $deltaType, $deltaValue);
            if ((string) $action['status'] === self::STATUS_APPLIED) {
                $entitlement = $this->subscription($pdo, $subscriptionId, false);
                $this->ensureOutbox($pdo, $action, (int) $action['entitlement_version']);
                return ['action' => $action, 'entitlement' => $entitlement, 'created' => false];
            }
            if ((string) $action['status'] !== self::STATUS_PENDING) {
                throw new RuntimeException('Economic action has unsupported status ' . (string) $action['status'] . '.');
            }
        } else {
            try {
                $pdo->prepare(
                    'INSERT INTO economic_actions
                     (action_id,source_type,source_order_id,subscription_id,delta_type,delta_value,status,correlation_id,created_at)
                     VALUES (?,?,?,?,?,?,?,?,?)'
                )->execute([
                    $actionId,
                    $sourceType,
                    $sourceOrderId,
                    $subscriptionId,
                    $deltaType,
                    $deltaValue,
                    self::STATUS_PENDING,
                    CorrelationContext::ensure(),
                    Database::now(),
                ]);
                $action = [
                    'action_id' => $actionId,
                    'source_type' => $sourceType,
                    'source_order_id' => $sourceOrderId,
                    'subscription_id' => $subscriptionId,
                    'delta_type' => $deltaType,
                    'delta_value' => $deltaValue,
                    'status' => self::STATUS_PENDING,
                    'correlation_id' => CorrelationContext::ensure(),
                ];
            } catch (PDOException $exception) {
                if ((string) $exception->getCode() !== '23000') {
                    throw $exception;
                }
                $retry = $pdo->prepare(Database::forUpdate(
                    'SELECT * FROM economic_actions WHERE action_id=? OR (source_type=? AND source_order_id=?) LIMIT 1'
                ));
                $retry->execute([$actionId, $sourceType, $sourceOrderId]);
                $action = $retry->fetch(PDO::FETCH_ASSOC) ?: throw $exception;
                $this->assertSameAction($action, $actionId, $sourceType, $sourceOrderId, $subscriptionId, $deltaType, $deltaValue);
                if ((string) $action['status'] === self::STATUS_APPLIED) {
                    $entitlement = $this->subscription($pdo, $subscriptionId, false);
                    $this->ensureOutbox($pdo, $action, (int) $action['entitlement_version']);
                    return ['action' => $action, 'entitlement' => $entitlement, 'created' => false];
                }
            }
        }

        $before = $this->subscription($pdo, $subscriptionId, true);
        $this->applyDelta($pdo, $before, $deltaType, $deltaValue);
        $entitlement = $this->subscription($pdo, $subscriptionId, false);
        $version = (int) $entitlement['entitlement_version'];
        $appliedAt = Database::now();
        $updated = $pdo->prepare(
            'UPDATE economic_actions
             SET status=?,entitlement_version=?,applied_at=?
             WHERE action_id=? AND status=?'
        );
        $updated->execute([self::STATUS_APPLIED, $version, $appliedAt, $actionId, self::STATUS_PENDING]);
        if ($updated->rowCount() !== 1) {
            throw new RuntimeException('Economic action was not finalized atomically.');
        }
        $action['status'] = self::STATUS_APPLIED;
        $action['entitlement_version'] = $version;
        $action['applied_at'] = $appliedAt;
        $this->ensureOutbox($pdo, $action, $version);
        return ['action' => $action, 'entitlement' => $entitlement, 'created' => true];
    }

    public function dispatchAction(string $actionId): bool
    {
        $stmt = Database::connection()->prepare('SELECT subscription_id,status FROM economic_actions WHERE action_id=?');
        $stmt->execute([$actionId]);
        $action = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$action || (string) $action['status'] !== self::STATUS_APPLIED) {
            return false;
        }
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $status = $this->outboxStatus($actionId);
            if ($status === 'done') {
                return true;
            }
            if (!$this->processNext((int) $action['subscription_id'])) {
                return false;
            }
        }
        throw new RuntimeException('Economic action outbox ordering limit exceeded.');
    }

    public function processPending(int $maxActions = 50): int
    {
        $processed = 0;
        while ($processed < max(1, min(500, $maxActions)) && $this->processNext(null)) {
            $processed++;
        }
        return $processed;
    }

    /** @return list<array<string,mixed>> */
    public function pendingActions(int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        return Database::connection()->query(
            'SELECT * FROM economic_actions WHERE status="pending" ORDER BY created_at,action_id LIMIT ' . $limit
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    private function processNext(?int $subscriptionId): bool
    {
        $claimed = Database::transaction(function (PDO $pdo) use ($subscriptionId): ?array {
            $parameters = [Database::after('-' . self::OUTBOX_STALE_SECONDS . ' seconds')];
            $scope = '';
            if ($subscriptionId !== null) {
                $scope = ' AND subscription_id=?';
                $parameters[] = $subscriptionId;
            }
            $pdo->prepare(
                'UPDATE economic_action_outbox
                 SET status="pending",lock_token=NULL,locked_at=NULL
                 WHERE status="processing" AND locked_at<?' . $scope
            )->execute($parameters);

            $whereSubscription = '';
            $selectParameters = [Database::now()];
            if ($subscriptionId !== null) {
                $whereSubscription = ' AND o.subscription_id=?';
                $selectParameters[] = $subscriptionId;
            }
            $stmt = $pdo->prepare(Database::forUpdate(
                'SELECT o.* FROM economic_action_outbox o
                 WHERE o.status="pending" AND o.available_at<=?' . $whereSubscription . '
                   AND NOT EXISTS (
                       SELECT 1 FROM economic_action_outbox prior
                       WHERE prior.subscription_id=o.subscription_id
                         AND prior.entitlement_version<o.entitlement_version
                         AND prior.status<>"done"
                   )
                 ORDER BY o.subscription_id,o.entitlement_version LIMIT 1'
            ));
            $stmt->execute($selectParameters);
            $outbox = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$outbox) {
                return null;
            }
            $token = Id::uuid();
            $claim = $pdo->prepare(
                'UPDATE economic_action_outbox
                 SET status="processing",attempts=attempts+1,lock_token=?,locked_at=?,last_error=NULL
                 WHERE action_id=? AND status="pending"'
            );
            $claim->execute([$token, Database::now(), $outbox['action_id']]);
            if ($claim->rowCount() !== 1) {
                return null;
            }
            $outbox['lock_token'] = $token;
            $outbox['attempts'] = (int) $outbox['attempts'] + 1;
            return $outbox;
        });
        if ($claimed === null) {
            return false;
        }

        try {
            return CorrelationContext::run((string) ($claimed['correlation_id'] ?? ''), function () use ($claimed): bool {
                ($this->synchronizer)((int) $claimed['subscription_id'], (string) $claimed['effect_type']);
                $done = Database::connection()->prepare(
                    'UPDATE economic_action_outbox
                     SET status="done",lock_token=NULL,locked_at=NULL,last_error=NULL,applied_at=?
                     WHERE action_id=? AND status="processing" AND lock_token=?'
                );
                $done->execute([Database::now(), $claimed['action_id'], $claimed['lock_token']]);
                if ($done->rowCount() !== 1) {
                    throw new RuntimeException('Economic action outbox lease was lost before finalize.');
                }
                return true;
            });
        } catch (Throwable $exception) {
            CorrelationContext::run((string) ($claimed['correlation_id'] ?? ''), function () use ($claimed, $exception): void {
                $delayMinutes = min(60, 2 ** min(6, max(0, (int) $claimed['attempts'] - 1)));
                Database::connection()->prepare(
                    'UPDATE economic_action_outbox
                     SET status="pending",lock_token=NULL,locked_at=NULL,last_error=?,available_at=?
                     WHERE action_id=? AND status="processing" AND lock_token=?'
                )->execute([
                    mb_substr($exception->getMessage(), 0, 5000),
                    Database::after('+' . $delayMinutes . ' minutes'),
                    $claimed['action_id'],
                    $claimed['lock_token'],
                ]);
                Logger::warning('Economic action outbox delivery failed', [
                    'action_id' => (string) $claimed['action_id'],
                    'subscription_id' => (int) $claimed['subscription_id'],
                    'type' => $exception::class,
                ]);
            });
            throw $exception;
        }
    }

    private function applyDelta(PDO $pdo, array $subscription, string $deltaType, int $deltaValue): void
    {
        $subscriptionId = (int) $subscription['id'];
        $now = Database::now();
        if ($deltaType === self::DELTA_DEVICE_LIMIT) {
            $stmt = $pdo->prepare(
                'UPDATE subscriptions
                 SET device_limit=device_limit+?,entitlement_version=entitlement_version+1,updated_at=?
                 WHERE id=? AND entitlement_version=?'
            );
            $stmt->execute([$deltaValue, $now, $subscriptionId, (int) $subscription['entitlement_version']]);
        } elseif ($deltaType === self::DELTA_TRAFFIC_GB) {
            $stmt = $pdo->prepare(
                'UPDATE subscriptions
                 SET traffic_gb=CASE WHEN traffic_gb=0 THEN 0 ELSE traffic_gb+? END,
                     entitlement_version=entitlement_version+1,updated_at=?
                 WHERE id=? AND entitlement_version=?'
            );
            $stmt->execute([$deltaValue, $now, $subscriptionId, (int) $subscription['entitlement_version']]);
        } else {
            $current = new DateTimeImmutable((string) $subscription['expires_at']);
            $clock = new DateTimeImmutable('now');
            $base = $current > $clock ? $current : $clock;
            $base = $base->setTime((int) $base->format('H'), (int) $base->format('i'));
            $target = $base->modify('+' . $deltaValue . ' days')->format('Y-m-d H:i:s');
            $stmt = $pdo->prepare(
                'UPDATE subscriptions
                 SET expires_at=?,status="active",last_error=NULL,entitlement_version=entitlement_version+1,updated_at=?
                 WHERE id=? AND entitlement_version=?'
            );
            $stmt->execute([$target, $now, $subscriptionId, (int) $subscription['entitlement_version']]);
        }
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('Economic action delta violates the subscription entitlement limits.');
        }
    }

    private function ensureOutbox(PDO $pdo, array $action, int $version): void
    {
        if ($version < 1) {
            throw new RuntimeException('Applied economic action has no entitlement version.');
        }
        try {
            $pdo->prepare(
                'INSERT INTO economic_action_outbox
                 (action_id,subscription_id,entitlement_version,effect_type,status,correlation_id,available_at,created_at)
                 VALUES (?,?,?,?,"pending",?,?,?)'
            )->execute([
                $action['action_id'],
                $action['subscription_id'],
                $version,
                self::EFFECT_SYNC_ENTITLEMENT,
                (string) ($action['correlation_id'] ?? CorrelationContext::ensure()),
                Database::now(),
                Database::now(),
            ]);
        } catch (PDOException $exception) {
            if ((string) $exception->getCode() !== '23000') {
                throw $exception;
            }
            $stmt = $pdo->prepare(
                'SELECT action_id,subscription_id,entitlement_version FROM economic_action_outbox
                 WHERE action_id=? OR (subscription_id=? AND entitlement_version=?) LIMIT 1'
            );
            $stmt->execute([$action['action_id'], $action['subscription_id'], $version]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$existing
                || (string) $existing['action_id'] !== (string) $action['action_id']
                || (int) $existing['subscription_id'] !== (int) $action['subscription_id']
                || (int) $existing['entitlement_version'] !== $version
            ) {
                throw new RuntimeException('Economic action outbox identity conflict.', 0, $exception);
            }
        }
    }

    private function subscription(PDO $pdo, int $subscriptionId, bool $forUpdate): array
    {
        $sql = 'SELECT id,user_id,status,device_limit,traffic_gb,expires_at,entitlement_version FROM subscriptions WHERE id=?';
        $stmt = $pdo->prepare($forUpdate ? Database::forUpdate($sql) : $sql);
        $stmt->execute([$subscriptionId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Subscription for economic action was not found.');
    }

    private function outboxStatus(string $actionId): string
    {
        $stmt = Database::connection()->prepare('SELECT status FROM economic_action_outbox WHERE action_id=?');
        $stmt->execute([$actionId]);
        return (string) ($stmt->fetchColumn() ?: '');
    }

    private function assertInput(
        string $actionId,
        string $sourceType,
        string $sourceOrderId,
        int $subscriptionId,
        string $deltaType,
        int $deltaValue,
    ): void {
        if ($actionId === '' || strlen($actionId) > 96 || $sourceOrderId === '' || strlen($sourceOrderId) > 190 || $subscriptionId < 1) {
            throw new RuntimeException('Invalid economic action identity.');
        }
        if (!in_array($sourceType, [self::SOURCE_DEVICE_UPGRADE, self::SOURCE_TRAFFIC_ADDON, self::SOURCE_RENEWAL, self::SOURCE_PROMO], true)) {
            throw new RuntimeException('Invalid economic action source type.');
        }
        if (!in_array($deltaType, [self::DELTA_DEVICE_LIMIT, self::DELTA_TRAFFIC_GB, self::DELTA_EXPIRES_DAYS], true) || $deltaValue < 1) {
            throw new RuntimeException('Invalid economic action delta.');
        }
        if (($deltaType === self::DELTA_EXPIRES_DAYS && $deltaValue > 3650)
            || ($deltaType === self::DELTA_DEVICE_LIMIT && $deltaValue > 100)
            || ($deltaType === self::DELTA_TRAFFIC_GB && $deltaValue > 100000)
        ) {
            throw new RuntimeException('Economic action delta is outside supported limits.');
        }
    }

    private function assertSameAction(
        array $action,
        string $actionId,
        string $sourceType,
        string $sourceOrderId,
        int $subscriptionId,
        string $deltaType,
        int $deltaValue,
    ): void {
        if ((string) $action['action_id'] !== $actionId
            || (string) $action['source_type'] !== $sourceType
            || (string) $action['source_order_id'] !== $sourceOrderId
            || (int) $action['subscription_id'] !== $subscriptionId
            || (string) $action['delta_type'] !== $deltaType
            || (int) $action['delta_value'] !== $deltaValue
        ) {
            throw new RuntimeException('Economic action identity was reused with different fields.');
        }
    }
}
