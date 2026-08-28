<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Queue;

use PDO;
use RuntimeException;
use Throwable;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Logger;
use Vpn\Cabinet\Domain\BroadcastService;
use Vpn\Cabinet\Operations\CorrelationContext;
use Vpn\Cabinet\Operations\HeartbeatStore;
use Vpn\Cabinet\Vpn\ProvisioningService;
use Vpn\Cabinet\Vpn\SubscriptionAdminService;

final class JobWorker
{
    private readonly ?HeartbeatStore $heartbeats;

    public function __construct(
        private readonly ProvisioningService $provisioning = new ProvisioningService(),
        private readonly BroadcastService $broadcasts = new BroadcastService(),
        private readonly SubscriptionAdminService $subscriptionAdmin = new SubscriptionAdminService(),
        ?HeartbeatStore $heartbeats = null,
    ) {
        $this->heartbeats = $heartbeats ?? (Config::get('system.installed', false) ? new HeartbeatStore() : null);
    }

    public function run(int $maxJobs = 20): int
    {
        $startedAt = [];
        $startedNs = hrtime(true);
        if ($this->heartbeats !== null) {
            foreach (['worker', 'queue_processing'] as $name) {
                try {
                    $startedAt[$name] = $this->heartbeats->markStarted($name);
                } catch (Throwable $exception) {
                    Logger::warning('Worker heartbeat start failed', ['name' => $name, 'type' => $exception::class]);
                }
            }
        }
        $failed = 0;
        try {
            return $this->runQueue($maxJobs, $failed);
        } catch (Throwable $exception) {
            $failed++;
            throw $exception;
        } finally {
            if ($this->heartbeats !== null) {
                $durationMs = (int) max(0, round((hrtime(true) - $startedNs) / 1_000_000));
                foreach ($startedAt as $name => $started) {
                    try {
                        $this->heartbeats->markFinished($name, $started, $durationMs, $failed);
                    } catch (Throwable $exception) {
                        Logger::warning('Worker heartbeat finish failed', ['name' => $name, 'type' => $exception::class]);
                    }
                }
            }
        }
    }

    private function runQueue(int $maxJobs, int &$failed): int
    {
        $pdo = Database::connection();
        Database::retryingTransaction(static function (PDO $transaction): void {
            $transaction->prepare('UPDATE jobs SET status="pending", locked_at=NULL WHERE status="processing" AND locked_at < ?')
                ->execute([Database::after('-10 minutes')]);
        });
        $processed = 0;
        while ($processed < $maxJobs) {
            $job = $this->claim();
            if ($job === null) {
                break;
            }
            CorrelationContext::run((string) ($job['correlation_id'] ?? ''), function () use ($job, $pdo, &$failed): void {
                try {
                    $this->handle($job);
                    $pdo->prepare('UPDATE jobs SET status="done", locked_at=NULL, last_error=NULL WHERE id=?')->execute([$job['id']]);
                } catch (Throwable $exception) {
                    $failed++;
                    $attempts = (int) $job['attempts'];
                    $status = $attempts >= 5 ? 'failed' : 'pending';
                    $delayMinutes = min(30, 2 ** max(0, $attempts - 1));
                    $stmt = $pdo->prepare(
                        'UPDATE jobs SET status=?, locked_at=NULL, last_error=?, available_at=? WHERE id=?'
                    );
                    $stmt->execute([$status, mb_substr($exception->getMessage(), 0, 5000), Database::after('+' . $delayMinutes . ' minutes'), $job['id']]);
                    Logger::error('Job failed', ['job_id' => $job['id'], 'type' => $job['type'], 'attempts' => $attempts, 'error' => $exception->getMessage()]);
                }
            });
            $processed++;
        }
        return $processed;
    }

    private function claim(): ?array
    {
        return Database::retryingTransaction(static function (PDO $pdo): ?array {
            $stmt = $pdo->prepare(Database::forUpdate('SELECT * FROM jobs WHERE status="pending" AND available_at<=? ORDER BY id LIMIT 1'));
            $stmt->execute([Database::now()]);
            $job = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$job) {
                return null;
            }
            $pdo->prepare('UPDATE jobs SET status="processing", attempts=attempts+1, locked_at=? WHERE id=?')->execute([Database::now(), $job['id']]);
            $job['attempts'] = (int) $job['attempts'] + 1;
            return $job;
        });
    }

    private function handle(array $job): void
    {
        $payload = json_decode((string) $job['payload'], true);
        if (!is_array($payload)) {
            throw new RuntimeException('Некорректный payload задания');
        }
        switch ((string) $job['type']) {
            case 'provision_order':
                $this->provisioning->provisionOrder((int) ($payload['order_id'] ?? 0));
                break;
            case 'send_broadcast':
                $this->broadcasts->processBatch((int) ($payload['broadcast_id'] ?? 0));
                break;
            case 'admin_subscription_action':
                $subscriptionId = (int) ($payload['subscription_id'] ?? 0);
                $action = (string) ($payload['action'] ?? '');
                if ($action === 'device_limit') {
                    $this->subscriptionAdmin->updateDeviceLimit($subscriptionId, (int) ($payload['device_limit'] ?? 0));
                } elseif ($action === 'change_plan') {
                    $this->subscriptionAdmin->changePlan($subscriptionId, (int) ($payload['plan_id'] ?? 0));
                } elseif ($action === 'set_expiration') {
                    $this->subscriptionAdmin->setExpiration($subscriptionId, (string) ($payload['expires_at'] ?? ''));
                } else {
                    throw new RuntimeException('Неизвестное массовое действие с подпиской');
                }
                break;
            default:
                throw new RuntimeException('Неизвестный тип задания ' . $job['type']);
        }
    }
}
