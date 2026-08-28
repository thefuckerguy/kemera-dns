<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Telegram\TelegramUpdateBusy;
use Vpn\Cabinet\Telegram\TelegramUpdateProcessor;

[$script, $scenario, $databasePath, $barrierPath, $workerId] = array_pad($argv, 5, '');
Database::configure(['connection' => 'sqlite', 'path' => $databasePath]);
Config::set('database', ['connection' => 'sqlite', 'path' => $databasePath]);
Config::set('telegram.rate_user_limit', $scenario === 'limit' ? 1 : 100);
Config::set('telegram.rate_user_window_seconds', 60);
Config::set('telegram.rate_action_limit', 100);
Config::set('telegram.rate_action_window_seconds', 60);
Config::set('telegram.rate_callback_limit', 100);
Config::set('telegram.rate_callback_window_seconds', 60);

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
    throw new RuntimeException('Telegram concurrency barrier timed out.');
}

$processor = new TelegramUpdateProcessor(static function (array $update) use ($workerId): void {
    usleep(200000);
    Database::connection()->prepare('INSERT INTO t12_effects (worker_id,update_id) VALUES (?,?)')
        ->execute([$workerId, (int) $update['update_id']]);
});

$sameUpdate = $scenario === 'duplicate';
$number = $workerId === 'worker-a' ? 1 : 2;
$update = [
    'update_id' => $sameUpdate ? 120001 : 120100 + $number,
    'callback_query' => [
        'id' => $sameUpdate ? 't12-same-callback' : 't12-limit-callback-' . $number,
        'from' => ['id' => 77120001, 'is_bot' => false],
        'data' => $sameUpdate ? 'ticket:new' : ($number === 1 ? 'plans' : 'web'),
    ],
];

try {
    $result = $processor->process($update);
    echo 'OK telegram ' . $scenario . ' ' . $workerId . ' ' . $result . PHP_EOL;
} catch (TelegramUpdateBusy) {
    echo 'OK telegram ' . $scenario . ' ' . $workerId . ' busy' . PHP_EOL;
}
