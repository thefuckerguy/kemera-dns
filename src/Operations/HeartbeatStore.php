<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Operations;

use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use Vpn\Cabinet\Core\Database;

final class HeartbeatStore
{
    public function __construct(
        private readonly ?PDO $pdo = null,
        private readonly mixed $clock = null,
    ) {
    }

    public function markStarted(string $name): string
    {
        $name = $this->name($name);
        $now = $this->now();
        $pdo = $this->connection();
        if ($this->isSqlite($pdo)) {
            $sql = <<<'SQL'
INSERT INTO operational_heartbeats (name,status,last_started_at,duration_ms,error_count,updated_at)
VALUES (?,'running',?,NULL,0,?)
ON CONFLICT(name) DO UPDATE SET status=excluded.status,last_started_at=excluded.last_started_at,duration_ms=NULL,error_count=0,updated_at=excluded.updated_at
SQL;
        } else {
            $sql = <<<'SQL'
INSERT INTO operational_heartbeats (name,status,last_started_at,duration_ms,error_count,updated_at)
VALUES (?,'running',?,NULL,0,?)
ON DUPLICATE KEY UPDATE status=VALUES(status),last_started_at=VALUES(last_started_at),duration_ms=NULL,error_count=0,updated_at=VALUES(updated_at)
SQL;
        }
        $pdo->prepare($sql)->execute([$name, $now, $now]);
        return $now;
    }

    public function markFinished(string $name, string $startedAt, int $durationMs, int $errorCount): void
    {
        $name = $this->name($name);
        $now = $this->now();
        $status = $errorCount === 0 ? 'healthy' : 'degraded';
        $pdo = $this->connection();
        if ($this->isSqlite($pdo)) {
            $sql = <<<'SQL'
INSERT INTO operational_heartbeats (name,status,last_started_at,last_succeeded_at,last_finished_at,duration_ms,error_count,updated_at)
VALUES (?,?,?,?,?,?,?,?)
ON CONFLICT(name) DO UPDATE SET
    status=excluded.status,
    last_started_at=excluded.last_started_at,
    last_succeeded_at=CASE WHEN excluded.status='healthy' THEN excluded.last_finished_at ELSE operational_heartbeats.last_succeeded_at END,
    last_finished_at=excluded.last_finished_at,
    duration_ms=excluded.duration_ms,
    error_count=excluded.error_count,
    updated_at=excluded.updated_at
SQL;
        } else {
            $sql = <<<'SQL'
INSERT INTO operational_heartbeats (name,status,last_started_at,last_succeeded_at,last_finished_at,duration_ms,error_count,updated_at)
VALUES (?,?,?,?,?,?,?,?)
ON DUPLICATE KEY UPDATE
    status=VALUES(status),
    last_started_at=VALUES(last_started_at),
    last_succeeded_at=IF(VALUES(status)='healthy',VALUES(last_finished_at),last_succeeded_at),
    last_finished_at=VALUES(last_finished_at),
    duration_ms=VALUES(duration_ms),
    error_count=VALUES(error_count),
    updated_at=VALUES(updated_at)
SQL;
        }
        $pdo->prepare($sql)->execute([
            $name,
            $status,
            $startedAt,
            $status === 'healthy' ? $now : null,
            $now,
            max(0, $durationMs),
            max(0, $errorCount),
            $now,
        ]);
    }

    private function name(string $name): string
    {
        $name = trim($name);
        if (preg_match('/^[a-z][a-z0-9_.-]{1,63}$/D', $name) !== 1) {
            throw new InvalidArgumentException('Некорректное имя operations heartbeat.');
        }
        return $name;
    }

    private function now(): string
    {
        if (is_callable($this->clock)) {
            $value = ($this->clock)();
            if ($value instanceof DateTimeImmutable) {
                return $value->format('Y-m-d H:i:s');
            }
            if (is_int($value)) {
                return date('Y-m-d H:i:s', $value);
            }
            return (string) $value;
        }
        return Database::now();
    }

    private function connection(): PDO
    {
        return $this->pdo ?? Database::connection();
    }

    private function isSqlite(PDO $pdo): bool
    {
        return strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
    }
}
