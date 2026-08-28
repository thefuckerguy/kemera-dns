<?php

declare(strict_types=1);

use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Domain\EmailAuthService;
use Vpn\Cabinet\Security\RateLimitExceeded;

require dirname(__DIR__) . '/bootstrap.php';

[$script, $databasePath, $barrierPath, $mailLogPath, $workerId] = array_pad($argv, 5, '');
Database::configure(['connection' => 'sqlite', 'path' => $databasePath]);
Config::set('app.key', 't05-concurrency-key');

$deadline = microtime(true) + 10;
while (is_file($barrierPath) && microtime(true) < $deadline) {
    usleep(1000);
}

$mailSender = static function (string $to, string $subject, string $body) use ($mailLogPath): void {
    file_put_contents($mailLogPath, $to . PHP_EOL, FILE_APPEND | LOCK_EX);
};
$outcome = 'allowed';
try {
    (new EmailAuthService(mailSender: $mailSender))->beginRegistration(
        'Parallel User',
        'parallel-registration@example.test',
        'parallel-password-123',
        '198.51.100.91',
    );
} catch (RateLimitExceeded) {
    $outcome = 'limited';
} catch (Throwable $exception) {
    $outcome = 'error:' . $exception::class;
}

echo json_encode(['worker' => $workerId, 'outcome' => $outcome], JSON_THROW_ON_ERROR) . PHP_EOL;
