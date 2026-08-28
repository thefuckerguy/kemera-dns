<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/tests/bootstrap.php';

use Vpn\Cabinet\Core\Auth;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Http\AdminController;

$databasePath = (string) ($argv[1] ?? '');
if ($databasePath === '') {
    throw new RuntimeException('Database path is required.');
}
Database::configure(['connection' => 'sqlite', 'path' => $databasePath]);
Config::set('database', ['connection' => 'sqlite', 'path' => $databasePath]);
$pdo = Database::connection();
$pdo->exec((string) file_get_contents(BASE_PATH . '/database/schema.sqlite.sql'));
$pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('payments_only','fixture','Payments only','operator',1)");
$adminId = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO admin_permissions (admin_id,section_key) VALUES (?,'payments')")->execute([$adminId]);
Auth::loginAdmin($adminId);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
ob_start();
register_shutdown_function(static function () use ($pdo): void {
    $body = (string) ob_get_clean();
    echo json_encode([
        'status' => (int) http_response_code(),
        'denied' => str_contains($body, 'Нет доступа'),
        'finance_audit_rows' => (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action='finance.export'")->fetchColumn(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
});
(new AdminController())->finance();
