<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Payment\EconomicActionService;
use Vpn\Cabinet\Payment\RecurringBillingService;
use Vpn\Cabinet\Payment\RecurringNotificationOutbox;
use Vpn\Cabinet\Tests\Fakes\FakeTelegram;
use Vpn\Cabinet\Tests\Fakes\FakeYooKassa;
use Vpn\Cabinet\Tests\Support\ProbeDatabase;

[$script, $databasePath, $barrierPath, $callLog, $workerId, $clockValue] = array_pad($argv, 6, '');
if ($databasePath === '' || $barrierPath === '' || $callLog === '' || $workerId === '' || (int) $clockValue < 1) {
    throw new RuntimeException('Invalid recurring cron worker arguments.');
}

ProbeDatabase::configure($databasePath);
Config::set('recurring', [
    'enabled' => true,
    'zero_amount_binding_enabled' => true,
    'provider' => 'yookassa',
    'consent_version' => 't20-consent-v1',
    'grace_period_days' => 3,
    'max_attempts' => 4,
    'retry_backoff_seconds' => [3600, 21600, 86400],
    'lease_seconds' => 60,
    'reconcile_delay_seconds' => 60,
    'settled_reconcile_seconds' => 21600,
    'notification_lease_seconds' => 60,
]);
Config::set('yookassa.receipt_enabled', false);

file_put_contents($barrierPath, $workerId . PHP_EOL, FILE_APPEND | LOCK_EX);
$deadline = microtime(true) + 10;
do {
    $workers = is_file($barrierPath) ? (file($barrierPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
    if (count(array_unique($workers)) >= 2) {
        break;
    }
    usleep(10000);
} while (microtime(true) < $deadline);
if (count(array_unique($workers ?? [])) < 2) {
    throw new RuntimeException('Recurring cron concurrency barrier timed out.');
}

$yooKassa = new FakeYooKassa();
$yooKassa->recurring(static function (string $method, string $url, array $headers, array $body) use ($callLog, $workerId): array {
    $idempotencyHash = hash('sha256', (string) ($headers['Idempotence-Key'] ?? ''));
    file_put_contents($callLog, $workerId . ':' . $idempotencyHash . PHP_EOL, FILE_APPEND | LOCK_EX);
    $attemptId = (string) ($body['metadata']['recurring_attempt_id'] ?? '');
    $payload = [
        'id' => 'pay-concurrent-cron',
        'status' => 'succeeded',
        'paid' => true,
        'amount' => $body['amount'],
        'metadata' => ['recurring_attempt_id' => $attemptId],
        'updated_at' => '2026-08-28T10:00:00+03:00',
        'refunded_amount' => ['value' => '0.00', 'currency' => (string) $body['amount']['currency']],
    ];
    return [
        'status' => 200,
        'headers' => [],
        'body' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        'json' => $payload,
    ];
});

$telegram = new FakeTelegram();
$service = new RecurringBillingService(
    provider: $yooKassa->gateway,
    economicActions: new EconomicActionService(static function (): void {
    }),
    notifications: new RecurringNotificationOutbox($telegram->api),
    clock: static fn (): int => (int) $clockValue,
);
$result = $service->run();
echo 'OK recurring-cron ' . $workerId . ' ' . json_encode($result, JSON_THROW_ON_ERROR) . PHP_EOL;
