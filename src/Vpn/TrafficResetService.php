<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Vpn;

use PDO;
use Throwable;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Logger;

final class TrafficResetService
{
    public function __construct(private readonly SubscriptionAdminService $subscriptions = new SubscriptionAdminService())
    {
    }

    /** @return array{reset:int,failed:int,scheduled:int} */
    public function run(): array
    {
        $rows = Database::connection()->query(
            'SELECT s.id,s.starts_at,p.traffic_reset_interval_days
             FROM subscriptions s JOIN plans p ON p.id=s.plan_id
             WHERE s.status="active" AND s.expires_at>CURRENT_TIMESTAMP
               AND s.traffic_gb>0 AND p.auto_traffic_reset=1
             ORDER BY s.id LIMIT 200'
        )->fetchAll(PDO::FETCH_ASSOC);
        $result = ['reset' => 0, 'failed' => 0, 'scheduled' => count($rows)];
        foreach ($rows as $row) {
            $subscriptionId = (int) $row['id'];
            $interval = max(1, min(365, (int) $row['traffic_reset_interval_days']));
            $state = $this->state($subscriptionId);
            if ($state === null) {
                $next = (new \DateTimeImmutable((string) $row['starts_at']))
                    ->modify('+' . $interval . ' days')
                    ->format('Y-m-d H:i:s');
                $this->createState($subscriptionId, $next);
                $state = $this->state($subscriptionId);
            }
            if ($state === null || strtotime((string) $state['next_reset_at']) > time()) {
                continue;
            }
            $lastAttempt = strtotime((string) ($state['last_attempt_at'] ?? ''));
            if ($lastAttempt !== false && $lastAttempt > time() - 3600) {
                continue;
            }
            Database::connection()->prepare('UPDATE subscription_traffic_reset_state SET last_attempt_at=?,updated_at=? WHERE subscription_id=?')
                ->execute([Database::now(), Database::now(), $subscriptionId]);
            try {
                $this->subscriptions->resetTraffic($subscriptionId);
                $next = new \DateTimeImmutable((string) $state['next_reset_at']);
                $now = new \DateTimeImmutable('now');
                do {
                    $next = $next->modify('+' . $interval . ' days');
                } while ($next <= $now);
                Database::connection()->prepare(
                    'UPDATE subscription_traffic_reset_state
                     SET next_reset_at=?,last_reset_at=?,last_attempt_at=?,error_message=NULL,updated_at=? WHERE subscription_id=?'
                )->execute([$next->format('Y-m-d H:i:s'), Database::now(), Database::now(), Database::now(), $subscriptionId]);
                $result['reset']++;
            } catch (Throwable $exception) {
                Database::connection()->prepare('UPDATE subscription_traffic_reset_state SET error_message=?,updated_at=? WHERE subscription_id=?')
                    ->execute([mb_substr($exception->getMessage(), 0, 5000), Database::now(), $subscriptionId]);
                Logger::warning('Automatic traffic reset failed', ['subscription_id' => $subscriptionId, 'error' => $exception->getMessage()]);
                $result['failed']++;
            }
        }
        return $result;
    }

    private function state(int $subscriptionId): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM subscription_traffic_reset_state WHERE subscription_id=?');
        $stmt->execute([$subscriptionId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function createState(int $subscriptionId, string $nextResetAt): void
    {
        try {
            Database::connection()->prepare(
                'INSERT INTO subscription_traffic_reset_state (subscription_id,next_reset_at,updated_at) VALUES (?,?,?)'
            )->execute([$subscriptionId, $nextResetAt, Database::now()]);
        } catch (\PDOException $exception) {
            if ((string) $exception->getCode() !== '23000') {
                throw $exception;
            }
        }
    }
}
