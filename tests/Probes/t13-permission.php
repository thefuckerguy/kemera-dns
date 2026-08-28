<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Vpn\Cabinet\Core\Auth;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Http\AdminController;

[$script, $databasePath, $adminId, $action] = array_pad($argv, 4, '');
Database::configure(['connection' => 'sqlite', 'path' => $databasePath]);
Config::set('database', ['connection' => 'sqlite', 'path' => $databasePath]);
Auth::loginAdmin((int) $adminId);
$_SERVER['REQUEST_METHOD'] = 'POST';

$controller = new AdminController();
if ($action === 'backup') {
    $controller->createFullBackup();
}
if ($action === 'import') {
    $controller->runLegacyImport('missing-import');
}
throw new RuntimeException('Unknown T13 permission action.');
