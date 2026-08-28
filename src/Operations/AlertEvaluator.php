<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Operations;

use Vpn\Cabinet\Core\Config;

final class AlertEvaluator
{
    /** @param array<string,int>|null $thresholds */
    public function __construct(private readonly ?array $thresholds = null)
    {
    }

    /** @param array<string,mixed> $snapshot @return array<string,int> */
    public function evaluate(array $snapshot): array
    {
        $heartbeats = (array) ($snapshot['heartbeats'] ?? []);
        $cron = (array) ($heartbeats['cron'] ?? []);
        $queueAge = 0;
        foreach ((array) ($snapshot['queues'] ?? []) as $queue) {
            $queueAge = max($queueAge, (int) (($queue['oldest_age_seconds'] ?? 0)));
        }
        $provisioning = array_sum(array_map('intval', (array) ($snapshot['provisioning_backlog'] ?? [])));
        $revoke = array_sum(array_map('intval', (array) ($snapshot['revoke_pending'] ?? [])));

        return [
            'cron_stale' => ((int) ($cron['present'] ?? 0) !== 1
                || (int) ($cron['last_success_timestamp'] ?? 0) === 0
                || (int) ($cron['lag_seconds'] ?? 0) >= $this->threshold('cron_stale_seconds', 300)) ? 1 : 0,
            'queue_age' => $queueAge >= $this->threshold('queue_age_seconds', 600) ? 1 : 0,
            'failed_webhook' => (int) ($snapshot['payment_webhook_failures'] ?? 0)
                >= $this->threshold('webhook_failures', 1) ? 1 : 0,
            'provisioning_backlog' => $provisioning >= $this->threshold('provisioning_backlog', 1) ? 1 : 0,
            'revoke_backlog' => $revoke >= $this->threshold('revoke_backlog', 1) ? 1 : 0,
            'disk_reserve' => (int) ($snapshot['disk_free_bytes'] ?? 0)
                < $this->threshold('disk_reserve_bytes', 1073741824) ? 1 : 0,
        ];
    }

    private function threshold(string $name, int $default): int
    {
        if ($this->thresholds !== null && array_key_exists($name, $this->thresholds)) {
            return max(1, (int) $this->thresholds[$name]);
        }
        return max(1, (int) Config::get('observability.alerts.' . $name, $default));
    }
}
