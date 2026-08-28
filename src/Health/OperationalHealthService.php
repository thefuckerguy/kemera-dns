<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Health;

use Closure;
use PDO;
use Throwable;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Release\ReleaseIdentity;

final class OperationalHealthService
{
    public const HEALTHY = 'healthy';
    public const DEGRADED = 'degraded';
    public const UNKNOWN = 'unknown';
    public const FAILED = 'failed';

    private readonly Closure $pdoProvider;
    private readonly Closure $storageProbe;
    private readonly Closure $dependenciesProbe;
    private readonly Closure $clock;
    private readonly ReleaseIdentity $releaseIdentity;

    public function __construct(
        ?callable $pdoProvider = null,
        ?callable $storageProbe = null,
        ?callable $dependenciesProbe = null,
        ?callable $clock = null,
        private readonly string $storagePath = BASE_PATH . '/storage',
        private readonly ?int $cronStaleSeconds = null,
        private readonly ?int $cronRunningTimeoutSeconds = null,
        private readonly ?int $queueLagWarningSeconds = null,
        private readonly ?int $queueLagFailedSeconds = null,
        private readonly ?int $queueProcessingStaleSeconds = null,
        ?ReleaseIdentity $releaseIdentity = null,
    ) {
        $this->pdoProvider = $pdoProvider !== null
            ? Closure::fromCallable($pdoProvider)
            : static fn (): PDO => Database::connection();
        $this->storageProbe = $storageProbe !== null
            ? Closure::fromCallable($storageProbe)
            : fn (): bool => $this->probeStorage();
        $this->dependenciesProbe = $dependenciesProbe !== null
            ? Closure::fromCallable($dependenciesProbe)
            : fn (): array => $this->probeDependencies();
        $this->clock = $clock !== null
            ? Closure::fromCallable($clock)
            : static fn (): int => time();
        $this->releaseIdentity = $releaseIdentity ?? ReleaseIdentity::current();
    }

    /** @return array{status:string,ready:bool,checked_at:string,checks:array<string,array<string,mixed>>} */
    public function readiness(): array
    {
        $now = $this->now();
        $pdo = null;
        try {
            $candidate = ($this->pdoProvider)();
            if (!$candidate instanceof PDO) {
                throw new \RuntimeException('Database provider did not return PDO.');
            }
            $candidate->query('SELECT 1')->fetchColumn();
            $pdo = $candidate;
            $database = $this->check(self::HEALTHY, 'База данных доступна.');
        } catch (Throwable) {
            $database = $this->check(self::FAILED, 'База данных недоступна.');
        }

        try {
            $storageWritable = (bool) ($this->storageProbe)();
        } catch (Throwable) {
            $storageWritable = false;
        }
        $storage = $storageWritable
            ? $this->check(self::HEALTHY, 'Хранилище доступно для записи.')
            : $this->check(self::FAILED, 'Хранилище недоступно для записи.');

        try {
            $dependencyResult = ($this->dependenciesProbe)();
            $missingCount = max(0, (int) ($dependencyResult['missing_count'] ?? 0));
            $dependencies = $missingCount === 0
                ? $this->check(self::HEALTHY, 'Локальные зависимости доступны.', ['missing_count' => 0])
                : $this->check(self::FAILED, 'Не хватает обязательных локальных зависимостей.', ['missing_count' => $missingCount]);
        } catch (Throwable) {
            $dependencies = $this->check(self::UNKNOWN, 'Локальные зависимости не удалось проверить.');
        }

        $maintenance = is_file(BASE_PATH . '/storage/maintenance.lock')
            ? $this->check(self::FAILED, 'Приложение находится в режиме обслуживания.')
            : $this->check(self::HEALTHY, 'Режим обслуживания выключен.');

        $release = null;
        try {
            $release = $this->releaseIdentity->summary();
            $releaseCheck = $this->check(self::HEALTHY, 'Release identity и provenance metadata согласованы.', [
                'app_version' => $release['app_version'],
                'schema_version' => $release['schema_version'],
                'manifest_digest' => $release['manifest_digest'],
            ]);
        } catch (Throwable) {
            $releaseCheck = $this->check(self::FAILED, 'Release identity или provenance metadata не подтверждены.');
        }

        $cron = $pdo instanceof PDO
            ? $this->cronCheck($pdo, $now)
            : $this->check(self::UNKNOWN, 'Heartbeat cron недоступен без базы данных.');
        $queue = $pdo instanceof PDO
            ? $this->queueCheck($pdo, $now)
            : $this->check(self::UNKNOWN, 'Состояние очереди недоступно без базы данных.');

        $checks = [
            'database' => $database,
            'storage' => $storage,
            'cron' => $cron,
            'queue' => $queue,
            'local_dependencies' => $dependencies,
            'maintenance' => $maintenance,
            'release_identity' => $releaseCheck,
        ];
        $status = $this->overall(array_column($checks, 'status'));
        return [
            'status' => $status,
            'ready' => $status === self::HEALTHY,
            'checked_at' => date('c', $now),
            'release' => $release,
            'checks' => $checks,
        ];
    }

    /** @return array{nodes:array<string,mixed>,payment_gateways:array<string,mixed>} */
    public function externalSnapshot(): array
    {
        $nodes = $this->check(self::UNKNOWN, 'Сохранённого результата проверки узлов нет.', ['mode' => 'recorded']);
        try {
            $pdo = ($this->pdoProvider)();
            if ($pdo instanceof PDO) {
                $rows = $pdo->query('SELECT last_check_status,last_checked_at FROM vpn_nodes WHERE is_active=1')->fetchAll(PDO::FETCH_ASSOC);
                $nodes = $this->nodeSnapshot($rows, $this->now());
            }
        } catch (Throwable) {
            // External snapshot stays unknown; exception data is intentionally not exposed.
        }

        $configured = 0;
        if (trim((string) Config::get('cryptopay.token')) !== '') {
            $configured++;
        }
        if (trim((string) Config::get('yookassa.shop_id')) !== '' && trim((string) Config::get('yookassa.secret_key')) !== '') {
            $configured++;
        }
        $gateways = $this->check(
            self::UNKNOWN,
            $configured > 0
                ? 'Шлюзы настроены, но live-проверка из health не выполняется.'
                : 'Платёжные шлюзы не настроены или не проверены.',
            ['configured_count' => $configured, 'mode' => 'not_probed'],
        );

        return ['nodes' => $nodes, 'payment_gateways' => $gateways];
    }

    /** @param list<array<string,mixed>> $rows @return array<string,mixed> */
    private function nodeSnapshot(array $rows, int $now): array
    {
        if ($rows === []) {
            return $this->check(self::UNKNOWN, 'Активные узлы не настроены.', ['active_count' => 0, 'mode' => 'recorded']);
        }
        $healthy = 0;
        $failed = 0;
        $stale = 0;
        $ttl = max(60, (int) Config::get('health.external_record_stale_seconds', 900));
        foreach ($rows as $row) {
            $checkedAt = strtotime((string) ($row['last_checked_at'] ?? '')) ?: 0;
            if ($checkedAt === 0 || ($now - $checkedAt) > $ttl) {
                $stale++;
            } elseif ((string) ($row['last_check_status'] ?? '') === 'ok') {
                $healthy++;
            } else {
                $failed++;
            }
        }
        $metrics = [
            'active_count' => count($rows),
            'healthy_count' => $healthy,
            'failed_count' => $failed,
            'stale_count' => $stale,
            'mode' => 'recorded',
        ];
        if ($failed > 0) {
            return $this->check(self::DEGRADED, 'Последняя ограниченная проверка обнаружила ошибки узлов.', $metrics);
        }
        if ($stale > 0) {
            return $this->check(self::UNKNOWN, 'Сохранённый результат проверки узлов устарел или отсутствует.', $metrics);
        }
        return $this->check(self::HEALTHY, 'Последняя ограниченная проверка активных узлов успешна.', $metrics);
    }

    /** @return array<string,mixed> */
    private function cronCheck(PDO $pdo, int $now): array
    {
        try {
            $stmt = $pdo->prepare('SELECT * FROM operational_heartbeats WHERE name=?');
            $stmt->execute(['cron']);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return $this->check(self::UNKNOWN, 'Heartbeat cron ещё не доступен.');
        }
        if (!is_array($row)) {
            return $this->check(self::UNKNOWN, 'Cron ещё не записал heartbeat.', ['age_seconds' => null]);
        }
        $status = (string) ($row['status'] ?? '');
        $reference = $status === 'running'
            ? (string) ($row['last_started_at'] ?? '')
            : (string) ($row['last_finished_at'] ?? $row['last_started_at'] ?? '');
        $timestamp = strtotime($reference) ?: 0;
        $age = $timestamp > 0 ? max(0, $now - $timestamp) : null;
        $metrics = [
            'age_seconds' => $age,
            'duration_ms' => isset($row['duration_ms']) ? (int) $row['duration_ms'] : null,
            'error_count' => (int) ($row['error_count'] ?? 0),
        ];
        if ($status === 'running') {
            if ($age !== null && $age <= $this->threshold($this->cronRunningTimeoutSeconds, 'health.cron_running_timeout_seconds', 900)) {
                return $this->check(self::HEALTHY, 'Cron выполняется.', $metrics);
            }
            return $this->check(self::FAILED, 'Запуск cron превысил допустимое время.', $metrics);
        }
        if ($age === null || $age > $this->threshold($this->cronStaleSeconds, 'health.cron_stale_seconds', 300)) {
            return $this->check(self::FAILED, 'Heartbeat cron устарел.', $metrics);
        }
        if ($status === self::DEGRADED || (int) ($row['error_count'] ?? 0) > 0) {
            return $this->check(self::DEGRADED, 'Последний запуск cron завершился с ошибками задач.', $metrics);
        }
        if ($status !== self::HEALTHY) {
            return $this->check(self::UNKNOWN, 'Состояние cron не распознано.', $metrics);
        }
        return $this->check(self::HEALTHY, 'Heartbeat cron свежий.', $metrics);
    }

    /** @return array<string,mixed> */
    private function queueCheck(PDO $pdo, int $now): array
    {
        try {
            $nowSql = date('Y-m-d H:i:s', $now);
            $processingCutoff = date('Y-m-d H:i:s', $now - $this->threshold($this->queueProcessingStaleSeconds, 'health.queue_processing_stale_seconds', 600));
            $stmt = $pdo->prepare(
                "SELECT
                    COALESCE(SUM(CASE WHEN status='pending' AND available_at<=? THEN 1 ELSE 0 END),0) due_count,
                    MIN(CASE WHEN status='pending' AND available_at<=? THEN available_at ELSE NULL END) oldest_due_at,
                    COALESCE(SUM(CASE WHEN status='processing' AND (locked_at IS NULL OR locked_at<?) THEN 1 ELSE 0 END),0) stuck_count,
                    COALESCE(SUM(CASE WHEN status='failed' THEN 1 ELSE 0 END),0) failed_count
                 FROM jobs"
            );
            $stmt->execute([$nowSql, $nowSql, $processingCutoff]);
            $row = (array) $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return $this->check(self::UNKNOWN, 'Состояние очереди не удалось прочитать.');
        }
        $oldest = strtotime((string) ($row['oldest_due_at'] ?? '')) ?: 0;
        $lag = $oldest > 0 ? max(0, $now - $oldest) : 0;
        $metrics = [
            'due_count' => (int) ($row['due_count'] ?? 0),
            'lag_seconds' => $lag,
            'stuck_count' => (int) ($row['stuck_count'] ?? 0),
            'failed_count' => (int) ($row['failed_count'] ?? 0),
        ];
        if ($metrics['stuck_count'] > 0 || $lag >= $this->threshold($this->queueLagFailedSeconds, 'health.queue_lag_failed_seconds', 1800)) {
            return $this->check(self::FAILED, 'Очередь остановилась или превысила критичный lag.', $metrics);
        }
        if ($metrics['failed_count'] > 0 || $lag >= $this->threshold($this->queueLagWarningSeconds, 'health.queue_lag_warning_seconds', 300)) {
            return $this->check(self::DEGRADED, 'Очередь имеет ошибки или повышенный lag.', $metrics);
        }
        return $this->check(self::HEALTHY, 'Очередь обрабатывается без критичного lag.', $metrics);
    }

    private function probeStorage(): bool
    {
        if (!is_dir($this->storagePath) || !is_writable($this->storagePath)) {
            return false;
        }
        $path = tempnam($this->storagePath, '.health-');
        if ($path === false) {
            return false;
        }
        try {
            $handle = fopen($path, 'wb');
            if ($handle === false) {
                return false;
            }
            try {
                return fwrite($handle, random_bytes(16)) === 16 && fflush($handle);
            } finally {
                fclose($handle);
            }
        } catch (Throwable) {
            return false;
        } finally {
            @unlink($path);
        }
    }

    /** @return array{missing_count:int} */
    private function probeDependencies(): array
    {
        $driver = strtolower((string) Config::get('database.connection', 'sqlite')) === 'mysql' ? 'pdo_mysql' : 'pdo_sqlite';
        $required = ['curl', 'fileinfo', 'json', 'mbstring', 'openssl', 'pdo', 'zip', $driver];
        return ['missing_count' => count(array_filter($required, static fn (string $extension): bool => !extension_loaded($extension)))];
    }

    /** @param list<string> $statuses */
    private function overall(array $statuses): string
    {
        foreach ([self::FAILED, self::DEGRADED, self::UNKNOWN] as $candidate) {
            if (in_array($candidate, $statuses, true)) {
                return $candidate;
            }
        }
        return self::HEALTHY;
    }

    /** @param array<string,mixed> $metrics @return array<string,mixed> */
    private function check(string $status, string $message, array $metrics = []): array
    {
        return ['status' => $status, 'message' => $message] + $metrics;
    }

    private function now(): int
    {
        return (int) ($this->clock)();
    }

    private function threshold(?int $override, string $configKey, int $default): int
    {
        return max(1, $override ?? (int) Config::get($configKey, $default));
    }
}
