<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Health;

use PDO;
use Vpn\Cabinet\Operations\HeartbeatStore;

final class CronHeartbeatStore
{
    private readonly HeartbeatStore $heartbeats;

    public function __construct(?PDO $pdo = null, mixed $clock = null)
    {
        $this->heartbeats = new HeartbeatStore($pdo, $clock);
    }

    public function markStarted(): string
    {
        return $this->heartbeats->markStarted('cron');
    }

    public function markFinished(string $startedAt, int $durationMs, int $errorCount): void
    {
        $this->heartbeats->markFinished('cron', $startedAt, $durationMs, $errorCount);
    }
}
