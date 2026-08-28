<?php

declare(strict_types=1);

use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Web;
use Vpn\Cabinet\Domain\UserService;
use Vpn\Cabinet\Http\WebController;

$scenario = (string) ($argv[1] ?? 'get');
if (!in_array($scenario, ['get', 'head', 'post-no-csrf', 'post-valid', 'post-replay'], true)) {
    fwrite(STDERR, "Unknown T05 auth scenario\n");
    exit(2);
}

require dirname(__DIR__) . '/bootstrap.php';

$databasePath = sys_get_temp_dir() . '/vpn-cabinet-t05-http-' . bin2hex(random_bytes(6)) . '.sqlite';
Database::configure(['connection' => 'sqlite', 'path' => $databasePath]);
$pdo = Database::connection();
$pdo->exec((string) file_get_contents(BASE_PATH . '/database/schema.sqlite.sql'));
Config::set('app.key', 't05-http-probe-key');
Config::set('app.url', 'https://cabinet.example.test');
Config::set('app.cabinet_url', 'https://cabinet.example.test');

$pdo->prepare('INSERT INTO users (telegram_id,username,first_name,last_seen_at) VALUES (?,?,?,?)')
    ->execute([700000001, 'probe_user', 'Probe', Database::now()]);
$userId = (int) $pdo->lastInsertId();
$plainToken = 't05-magic-token';
$pdo->prepare('INSERT INTO login_tokens (user_id,token_hash,auth_epoch,expires_at,used_at) VALUES (?,?,?,?,?)')
    ->execute([
        $userId,
        hash('sha256', $plainToken),
        0,
        Database::after('+10 minutes'),
        $scenario === 'post-replay' ? Database::now() : null,
    ]);

$_SERVER['REQUEST_METHOD'] = match ($scenario) {
    'head' => 'HEAD',
    'post-no-csrf', 'post-valid', 'post-replay' => 'POST',
    default => 'GET',
};
$_SERVER['REMOTE_ADDR'] = '203.0.113.81';
session_id('t05-' . bin2hex(random_bytes(8)));
Web::startSession();
$initialSessionId = session_id();
if (in_array($scenario, ['post-valid', 'post-replay'], true)) {
    $_SESSION['_csrf'] = 't05-csrf';
    $_POST['_csrf'] = 't05-csrf';
}

ob_start();
register_shutdown_function(static function () use ($pdo, $databasePath, $scenario, $initialSessionId): void {
    $body = (string) ob_get_clean();
    $usedAt = $pdo->query('SELECT used_at FROM login_tokens LIMIT 1')->fetchColumn();
    $payload = [
        'scenario' => $scenario,
        'status' => (int) http_response_code(),
        'body_bytes' => strlen($body),
        'used' => $usedAt !== false && $usedAt !== null,
        'user_id' => (int) ($_SESSION['user_id'] ?? 0),
        'session_rotated' => session_id() !== $initialSessionId,
        'has_confirmation' => str_contains($body, 'Подтвердите вход'),
    ];
    @unlink($databasePath);
    @unlink($databasePath . '-wal');
    @unlink($databasePath . '-shm');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
});

$controller = new WebController(users: new UserService());
if (in_array($scenario, ['get', 'head'], true)) {
    $controller->telegramLogin($plainToken);
} else {
    $controller->confirmTelegramLogin($plainToken);
}
