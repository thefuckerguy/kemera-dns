<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Vpn\Cabinet\Core\Auth;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Http\AdminController;

[$script, $databasePath, $sessionPath, $adminId] = array_pad($argv, 4, '');
if ($databasePath === '' || $sessionPath === '' || (int) $adminId < 1) {
    throw new RuntimeException('T19 audit probe arguments are incomplete.');
}
Database::configure(['connection' => 'sqlite', 'path' => $databasePath]);
Config::set('database', ['connection' => 'sqlite', 'path' => $databasePath]);
session_save_path($sessionPath);
session_id('t19auditdenied' . bin2hex(random_bytes(4)));
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '192.0.2.55';

register_shutdown_function(static function (): void {
    $pdo = Database::connection();
    $count = (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action='audit.export' AND result='denied'")->fetchColumn();
    echo "\nSTATUS=" . http_response_code() . " DENIED_AUDIT=" . $count . "\n";
});

Auth::loginAdmin((int) $adminId);
(new AdminController())->auditExport();
