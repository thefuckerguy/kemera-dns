<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Vpn\Subscription\SubscriptionTemplateService;

[$script, $databasePath, $barrier, $worker, $port] = array_pad($argv, 5, '');
if ($databasePath === '' || $barrier === '' || $worker === '' || (int) $port < 1) {
    fwrite(STDERR, "Usage: subscription-template-worker.php DB BARRIER WORKER PORT\n");
    exit(2);
}
Database::configure(['connection' => 'sqlite', 'path' => $databasePath]);
Config::set('database', ['connection' => 'sqlite', 'path' => $databasePath]);
Database::connection();
file_put_contents($barrier, $worker . "\n", FILE_APPEND | LOCK_EX);
$deadline = microtime(true) + 10;
do {
    $workers = is_file($barrier) ? (file($barrier, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
    if (count(array_unique($workers)) >= 2) {
        break;
    }
    usleep(10000);
} while (microtime(true) < $deadline);
if (count(array_unique($workers ?? [])) < 2) {
    fwrite(STDERR, "Barrier timeout\n");
    exit(3);
}

$config = json_decode(SubscriptionTemplateService::defaultJson('mihomo'), true, 16, JSON_THROW_ON_ERROR);
$config['mixed_port'] = (int) $port;
$result = (new SubscriptionTemplateService())->saveVersion(
    't18-concurrent',
    'T18 Concurrent',
    'mihomo',
    json_encode($config, JSON_THROW_ON_ERROR),
    true,
    1,
    '127.0.0.1',
);
echo 'OK subscription-template ' . $worker . ' version=' . $result['version'] . PHP_EOL;
