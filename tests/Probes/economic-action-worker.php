<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Payment\EconomicActionService;

[$script, $driver, $locator, $barrierPath, $workerId, $actionId, $sourceType, $sourceOrderId, $subscriptionId, $deltaType, $deltaValue] = array_pad($argv, 11, '');

if ($driver === 'sqlite') {
    $config = ['connection' => 'sqlite', 'path' => $locator];
} elseif ($driver === 'mysql') {
    $env = static function (string $name): string {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
        return $value === false ? '' : trim((string) $value);
    };
    $config = [
        'connection' => 'mysql',
        'host' => $env('TEST_MYSQL_HOST'),
        'port' => (int) ($env('TEST_MYSQL_PORT') !== '' ? $env('TEST_MYSQL_PORT') : '3306'),
        'database' => $env('TEST_MYSQL_DATABASE'),
        'username' => $env('TEST_MYSQL_USERNAME'),
        'password' => $env('TEST_MYSQL_PASSWORD'),
    ];
} else {
    throw new RuntimeException('Unknown economic action worker database driver.');
}
Database::configure($config);
Config::set('database', $config);

file_put_contents($barrierPath, $workerId . PHP_EOL, FILE_APPEND | LOCK_EX);
$deadline = microtime(true) + 10;
do {
    $lines = is_file($barrierPath) ? (file($barrierPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
    if (count(array_unique($lines)) >= 2) {
        break;
    }
    usleep(10000);
} while (microtime(true) < $deadline);
if (count(array_unique($lines ?? [])) < 2) {
    throw new RuntimeException('Economic action concurrency barrier timed out.');
}

$service = new EconomicActionService(static function (int $ignoredSubscriptionId, string $ignoredEffect): void {
});
$service->apply(
    $actionId,
    $sourceType,
    $sourceOrderId,
    (int) $subscriptionId,
    $deltaType,
    (int) $deltaValue,
);
echo 'OK economic-action ' . $workerId . PHP_EOL;
