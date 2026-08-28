<?php

declare(strict_types=1);

$_ENV['APP_INSTALLED'] = 'true';
$_ENV['APP_URL'] = 'https://cabinet.example.test';
$_ENV['CABINET_URL'] = 'https://cabinet.example.test';
$_ENV['ADMIN_URL'] = 'https://admin.example.test';
$_ENV['SUBSCRIPTION_URL'] = 'https://sub.example.test';
$_ENV['DB_CONNECTION'] = 'mysql';
$_ENV['DB_HOST'] = '203.0.113.254';
$_ENV['DB_PORT'] = '3306';
$_ENV['DB_DATABASE'] = 'unreachable';
$_ENV['DB_USERNAME'] = 'synthetic';
$_ENV['DB_PASSWORD'] = 'must-not-appear';

$_SERVER['REQUEST_URI'] = '/health/live';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST'] = 'cabinet.example.test';

$started = microtime(true);
ob_start();
register_shutdown_function(static function () use ($started): void {
    $body = (string) ob_get_clean();
    echo json_encode([
        'status' => http_response_code(),
        'elapsed_ms' => (int) round((microtime(true) - $started) * 1000),
        'body' => json_decode($body, true),
        'secret_leaked' => str_contains($body, 'must-not-appear') || str_contains($body, '203.0.113.254'),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
});

require dirname(__DIR__) . '/public/index.php';
