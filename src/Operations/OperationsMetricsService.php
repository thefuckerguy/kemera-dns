<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Operations;

use Closure;
use PDO;
use Throwable;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;

final class OperationsMetricsService
{
    private readonly Closure $clock;
    private readonly Closure $diskFreeProbe;

    public function __construct(
        private readonly ?PDO $pdo = null,
        ?callable $clock = null,
        ?callable $diskFreeProbe = null,
        private readonly string $storagePath = BASE_PATH . '/storage',
    ) {
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : static fn (): int => time();
        $this->diskFreeProbe = $diskFreeProbe !== null
            ? Closure::fromCallable($diskFreeProbe)
            : fn (): int => max(0, (int) (disk_free_space($this->storagePath) ?: 0));
    }

    /** @return array<string,mixed> */
    public function snapshot(): array
    {
        $now = (int) ($this->clock)();
        $errors = 0;
        $heartbeats = [];
        foreach (['cron', 'worker', 'queue_processing'] as $name) {
            $heartbeats[$name] = $this->heartbeat($name, $now, $errors);
        }

        $queues = [
            'jobs' => $this->queue(
                'jobs',
                "status='pending'",
                "status='processing'",
                "status='failed'",
                $now,
                $errors,
            ),
            'economic_actions' => $this->queue(
                'economic_action_outbox',
                "status='pending'",
                "status='processing'",
                "status='pending' AND last_error IS NOT NULL",
                $now,
                $errors,
            ),
            'ticket_notifications' => $this->queue(
                'ticket_notification_outbox',
                "status='pending'",
                "status='processing'",
                "status='pending' AND last_error IS NOT NULL",
                $now,
                $errors,
            ),
        ];

        $failedJobs = $this->scalar("SELECT COUNT(*) FROM jobs WHERE status='failed'", $errors);
        $webhookFailures = $this->scalar(
            "SELECT COUNT(*) FROM webhook_events WHERE provider IN ('cryptopay','yookassa') AND state IN ('FAILED','RETRYABLE')",
            $errors,
        );
        $provisioning = [
            'subscription' => $this->scalar("SELECT COUNT(*) FROM subscriptions WHERE status='error'", $errors),
            'access' => $this->scalar(
                "SELECT COUNT(*) FROM vpn_accesses WHERE desired_state='active' AND desired_version>applied_version AND last_error IS NOT NULL",
                $errors,
            ),
        ];
        $provisioningBacklog = [
            'subscription' => $this->scalar(
                "SELECT COUNT(*) FROM subscriptions WHERE status IN ('provisioning','error')",
                $errors,
            ),
            'access' => $this->scalar(
                "SELECT COUNT(*) FROM vpn_accesses WHERE desired_state='active' AND desired_version>applied_version",
                $errors,
            ),
        ];
        $revoke = [
            'subscription' => $this->scalar('SELECT COUNT(*) FROM subscriptions WHERE revocation_pending_at IS NOT NULL', $errors),
            'access' => $this->scalar(
                "SELECT COUNT(*) FROM vpn_accesses WHERE desired_state IN ('revoked','deleted') AND desired_version>applied_version",
                $errors,
            ),
        ];
        $nodes = $this->nodes($now, $errors);
        $notifications = [
            'ticket' => $this->scalar(
                "SELECT COUNT(*) FROM ticket_notification_outbox WHERE status='pending' AND last_error IS NOT NULL",
                $errors,
            ),
            'broadcast' => $this->scalar("SELECT COUNT(*) FROM broadcast_deliveries WHERE delivery_state='FINAL_FAILED'", $errors),
            'telegram' => $this->scalar("SELECT COUNT(*) FROM telegram_inbox WHERE processing_state='failed'", $errors),
        ];

        try {
            $diskFree = max(0, (int) ($this->diskFreeProbe)());
        } catch (Throwable) {
            $diskFree = 0;
            $errors++;
        }

        return [
            'checked_at' => date('c', $now),
            'heartbeats' => $heartbeats,
            'queues' => $queues,
            'failed_jobs' => $failedJobs,
            'payment_webhook_failures' => $webhookFailures,
            'provisioning_failures' => $provisioning,
            'provisioning_backlog' => $provisioningBacklog,
            'revoke_pending' => $revoke,
            'node_health' => $nodes,
            'notification_failures' => $notifications,
            'disk_free_bytes' => $diskFree,
            'log_storage_bytes' => $this->logStorageBytes(),
            'scrape_errors' => $errors,
        ];
    }

    /** @return array{present:int,lag_seconds:int,last_success_timestamp:int,status:string,error_count:int} */
    private function heartbeat(string $name, int $now, int &$errors): array
    {
        try {
            $stmt = $this->connection()->prepare(
                'SELECT status,last_succeeded_at,error_count FROM operational_heartbeats WHERE name=?'
            );
            $stmt->execute([$name]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return ['present' => 0, 'lag_seconds' => 0, 'last_success_timestamp' => 0, 'status' => 'unknown', 'error_count' => 0];
            }
            $lastSuccess = strtotime((string) ($row['last_succeeded_at'] ?? '')) ?: 0;
            return [
                'present' => 1,
                'lag_seconds' => $lastSuccess > 0 ? max(0, $now - $lastSuccess) : 0,
                'last_success_timestamp' => $lastSuccess,
                'status' => in_array((string) $row['status'], ['healthy', 'degraded', 'running'], true)
                    ? (string) $row['status']
                    : 'unknown',
                'error_count' => max(0, (int) ($row['error_count'] ?? 0)),
            ];
        } catch (Throwable) {
            $errors++;
            return ['present' => 0, 'lag_seconds' => 0, 'last_success_timestamp' => 0, 'status' => 'unknown', 'error_count' => 0];
        }
    }

    /** @return array{pending:int,processing:int,failed:int,oldest_age_seconds:int} */
    private function queue(
        string $table,
        string $pending,
        string $processing,
        string $failed,
        int $now,
        int &$errors,
    ): array {
        try {
            $stmt = $this->connection()->prepare(
                'SELECT '
                . 'COALESCE(SUM(CASE WHEN ' . $pending . ' THEN 1 ELSE 0 END),0) pending_count,'
                . 'COALESCE(SUM(CASE WHEN ' . $processing . ' THEN 1 ELSE 0 END),0) processing_count,'
                . 'COALESCE(SUM(CASE WHEN ' . $failed . ' THEN 1 ELSE 0 END),0) failed_count,'
                . 'MIN(CASE WHEN ((' . $pending . ') AND available_at<=?) OR (' . $processing . ') THEN created_at ELSE NULL END) oldest_at '
                . 'FROM ' . $table
            );
            $stmt->execute([date('Y-m-d H:i:s', $now)]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $oldest = strtotime((string) ($row['oldest_at'] ?? '')) ?: 0;
            return [
                'pending' => max(0, (int) ($row['pending_count'] ?? 0)),
                'processing' => max(0, (int) ($row['processing_count'] ?? 0)),
                'failed' => max(0, (int) ($row['failed_count'] ?? 0)),
                'oldest_age_seconds' => $oldest > 0 ? max(0, $now - $oldest) : 0,
            ];
        } catch (Throwable) {
            $errors++;
            return ['pending' => 0, 'processing' => 0, 'failed' => 0, 'oldest_age_seconds' => 0];
        }
    }

    /** @return array{healthy:int,failed:int,stale:int,unknown:int} */
    private function nodes(int $now, int &$errors): array
    {
        $ttl = max(60, (int) Config::get('health.external_record_stale_seconds', 900));
        $cutoff = date('Y-m-d H:i:s', $now - $ttl);
        try {
            $stmt = $this->connection()->prepare(
                "SELECT
                    COALESCE(SUM(CASE WHEN last_checked_at>=? AND last_check_status='ok' THEN 1 ELSE 0 END),0) healthy_count,
                    COALESCE(SUM(CASE WHEN last_checked_at>=? AND last_check_status IS NOT NULL AND last_check_status<>'ok' THEN 1 ELSE 0 END),0) failed_count,
                    COALESCE(SUM(CASE WHEN last_checked_at IS NOT NULL AND last_checked_at<? THEN 1 ELSE 0 END),0) stale_count,
                    COALESCE(SUM(CASE WHEN last_checked_at IS NULL OR (last_checked_at>=? AND last_check_status IS NULL) THEN 1 ELSE 0 END),0) unknown_count
                 FROM vpn_nodes WHERE is_active=1"
            );
            $stmt->execute([$cutoff, $cutoff, $cutoff, $cutoff]);
            $row = (array) $stmt->fetch(PDO::FETCH_ASSOC);
            return [
                'healthy' => max(0, (int) ($row['healthy_count'] ?? 0)),
                'failed' => max(0, (int) ($row['failed_count'] ?? 0)),
                'stale' => max(0, (int) ($row['stale_count'] ?? 0)),
                'unknown' => max(0, (int) ($row['unknown_count'] ?? 0)),
            ];
        } catch (Throwable) {
            $errors++;
            return ['healthy' => 0, 'failed' => 0, 'stale' => 0, 'unknown' => 0];
        }
    }

    private function scalar(string $sql, int &$errors): int
    {
        try {
            return max(0, (int) $this->connection()->query($sql)->fetchColumn());
        } catch (Throwable) {
            $errors++;
            return 0;
        }
    }

    private function logStorageBytes(): int
    {
        $path = (string) Config::get('observability.log_path', BASE_PATH . '/storage/logs/app.log');
        $maxFiles = max(1, min(20, (int) Config::get('observability.log_max_files', 5)));
        $bytes = is_file($path) ? max(0, (int) filesize($path)) : 0;
        for ($index = 1; $index < $maxFiles; $index++) {
            $rotated = $path . '.' . $index;
            if (is_file($rotated)) {
                $bytes += max(0, (int) filesize($rotated));
            }
        }
        return $bytes;
    }

    private function connection(): PDO
    {
        return $this->pdo ?? Database::connection();
    }
}
