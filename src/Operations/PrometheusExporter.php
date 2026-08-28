<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Operations;

use LengthException;

final class PrometheusExporter
{
    public function __construct(
        private readonly OperationsMetricsService $metrics = new OperationsMetricsService(),
        private readonly AlertEvaluator $alerts = new AlertEvaluator(),
        private readonly int $maxBytes = 65536,
    ) {
    }

    public function render(): string
    {
        $snapshot = $this->metrics->snapshot();
        $lines = [];
        $this->definition($lines, 'vpn_cabinet_heartbeat_present', 'Whether an operations heartbeat exists.', 'gauge');
        $this->definition($lines, 'vpn_cabinet_heartbeat_lag_seconds', 'Seconds since the last successful heartbeat.', 'gauge');
        $this->definition($lines, 'vpn_cabinet_heartbeat_last_success_timestamp_seconds', 'Unix timestamp of the last successful heartbeat.', 'gauge');
        $this->definition($lines, 'vpn_cabinet_heartbeat_errors', 'Errors reported by the latest heartbeat run.', 'gauge');
        foreach (['cron', 'worker', 'queue_processing'] as $name) {
            $heartbeat = (array) (($snapshot['heartbeats'][$name] ?? []));
            $labels = ['name' => $name];
            $this->sample($lines, 'vpn_cabinet_heartbeat_present', (int) ($heartbeat['present'] ?? 0), $labels);
            $this->sample($lines, 'vpn_cabinet_heartbeat_lag_seconds', (int) ($heartbeat['lag_seconds'] ?? 0), $labels);
            $this->sample($lines, 'vpn_cabinet_heartbeat_last_success_timestamp_seconds', (int) ($heartbeat['last_success_timestamp'] ?? 0), $labels);
            $this->sample($lines, 'vpn_cabinet_heartbeat_errors', (int) ($heartbeat['error_count'] ?? 0), $labels);
        }

        $this->definition($lines, 'vpn_cabinet_queue_depth', 'Current bounded queue depth by queue and state.', 'gauge');
        $this->definition($lines, 'vpn_cabinet_queue_oldest_age_seconds', 'Age of the oldest pending or processing queue item.', 'gauge');
        foreach (['jobs', 'economic_actions', 'ticket_notifications'] as $queueName) {
            $queue = (array) (($snapshot['queues'][$queueName] ?? []));
            foreach (['pending', 'processing', 'failed'] as $state) {
                $this->sample($lines, 'vpn_cabinet_queue_depth', (int) ($queue[$state] ?? 0), ['queue' => $queueName, 'state' => $state]);
            }
            $this->sample($lines, 'vpn_cabinet_queue_oldest_age_seconds', (int) ($queue['oldest_age_seconds'] ?? 0), ['queue' => $queueName]);
        }

        $this->definition($lines, 'vpn_cabinet_failed_jobs', 'Jobs in terminal failed state.', 'gauge');
        $this->sample($lines, 'vpn_cabinet_failed_jobs', (int) ($snapshot['failed_jobs'] ?? 0));
        $this->definition($lines, 'vpn_cabinet_payment_webhook_failures', 'Payment webhook events awaiting retry or in terminal failure.', 'gauge');
        $this->sample($lines, 'vpn_cabinet_payment_webhook_failures', (int) ($snapshot['payment_webhook_failures'] ?? 0));

        $this->definition($lines, 'vpn_cabinet_provisioning_failures', 'Provisioning failures by fixed stage.', 'gauge');
        foreach (['subscription', 'access'] as $stage) {
            $this->sample($lines, 'vpn_cabinet_provisioning_failures', (int) (($snapshot['provisioning_failures'][$stage] ?? 0)), ['stage' => $stage]);
        }
        $this->definition($lines, 'vpn_cabinet_provisioning_backlog', 'Durable provisioning backlog by fixed stage.', 'gauge');
        foreach (['subscription', 'access'] as $stage) {
            $this->sample($lines, 'vpn_cabinet_provisioning_backlog', (int) (($snapshot['provisioning_backlog'][$stage] ?? 0)), ['stage' => $stage]);
        }
        $this->definition($lines, 'vpn_cabinet_revoke_pending', 'Durable revoke backlog by fixed stage.', 'gauge');
        foreach (['subscription', 'access'] as $stage) {
            $this->sample($lines, 'vpn_cabinet_revoke_pending', (int) (($snapshot['revoke_pending'][$stage] ?? 0)), ['stage' => $stage]);
        }
        $this->definition($lines, 'vpn_cabinet_node_health', 'Recorded health of active VPN nodes.', 'gauge');
        foreach (['healthy', 'failed', 'stale', 'unknown'] as $status) {
            $this->sample($lines, 'vpn_cabinet_node_health', (int) (($snapshot['node_health'][$status] ?? 0)), ['status' => $status]);
        }
        $this->definition($lines, 'vpn_cabinet_notification_failures', 'Current notification failures by fixed channel.', 'gauge');
        foreach (['ticket', 'broadcast', 'telegram'] as $channel) {
            $this->sample($lines, 'vpn_cabinet_notification_failures', (int) (($snapshot['notification_failures'][$channel] ?? 0)), ['channel' => $channel]);
        }

        $this->definition($lines, 'vpn_cabinet_disk_free_bytes', 'Free bytes on the application storage filesystem.', 'gauge');
        $this->sample($lines, 'vpn_cabinet_disk_free_bytes', (int) ($snapshot['disk_free_bytes'] ?? 0));
        $this->definition($lines, 'vpn_cabinet_log_storage_bytes', 'Bytes used by the bounded application log set.', 'gauge');
        $this->sample($lines, 'vpn_cabinet_log_storage_bytes', (int) ($snapshot['log_storage_bytes'] ?? 0));
        $this->definition($lines, 'vpn_cabinet_observability_scrape_errors', 'Read errors encountered while building the current scrape.', 'gauge');
        $this->sample($lines, 'vpn_cabinet_observability_scrape_errors', (int) ($snapshot['scrape_errors'] ?? 0));

        $this->definition($lines, 'vpn_cabinet_alert_active', 'Configured operations alert condition is active.', 'gauge');
        foreach ($this->alerts->evaluate($snapshot) as $condition => $active) {
            $this->sample($lines, 'vpn_cabinet_alert_active', $active, ['condition' => $condition]);
        }
        $lines[] = '# EOF';
        $payload = implode("\n", $lines) . "\n";
        if (strlen($payload) > max(4096, min(1048576, $this->maxBytes))) {
            throw new LengthException('Prometheus exporter exceeded its configured response bound.');
        }
        return $payload;
    }

    /** @param list<string> $lines */
    private function definition(array &$lines, string $name, string $help, string $type): void
    {
        $lines[] = '# HELP ' . $name . ' ' . $help;
        $lines[] = '# TYPE ' . $name . ' ' . $type;
    }

    /** @param list<string> $lines @param array<string,string> $labels */
    private function sample(array &$lines, string $name, int|float $value, array $labels = []): void
    {
        $suffix = '';
        if ($labels !== []) {
            $pairs = [];
            foreach ($labels as $key => $label) {
                $pairs[] = $key . '="' . str_replace(["\\", "\n", '"'], ['\\\\', '\\n', '\\"'], $label) . '"';
            }
            $suffix = '{' . implode(',', $pairs) . '}';
        }
        $lines[] = $name . $suffix . ' ' . (is_float($value) ? rtrim(rtrim(sprintf('%.6F', $value), '0'), '.') : (string) $value);
    }
}
