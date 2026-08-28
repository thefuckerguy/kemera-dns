<?php

declare(strict_types=1);

$scenario = (string) ($argv[1] ?? 'fresh');
if (!in_array($scenario, ['fresh', 'invalid-bootstrap'], true)) {
    fwrite(STDERR, "Unknown scenario\n");
    exit(2);
}

$_SERVER['REQUEST_URI'] = '/install';
$_SERVER['REQUEST_METHOD'] = $scenario === 'fresh' ? 'GET' : 'POST';
$_SERVER['HTTP_HOST'] = 'cabinet.example.test';

if ($scenario === 'invalid-bootstrap') {
    session_id('t02-' . bin2hex(random_bytes(8)));
    session_start();
    $_SESSION['_csrf'] = 't02-csrf';
    $_POST = [
        '_csrf' => 't02-csrf',
        'bootstrap_token' => 'invalid-synthetic-token',
        'cabinet_domain' => 'cabinet.example.test',
        'admin_domain' => 'admin.example.test',
        'subscription_domain' => 'sub.example.test',
    ];
}

ob_start();
register_shutdown_function(static function () use ($scenario): void {
    $body = (string) ob_get_clean();
    echo json_encode([
        'scenario' => $scenario,
        'status' => http_response_code(),
        'token_field' => str_contains($body, 'name="bootstrap_token"'),
        'cron_url' => str_contains($body, '/internal/cron/'),
        'denied' => str_contains($body, 'Доступ запрещён') || str_contains($body, 'Web-установщик закрыт'),
        'database_exists' => is_file(dirname(__DIR__) . '/storage/database.sqlite'),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
});

require dirname(__DIR__) . '/public/index.php';
