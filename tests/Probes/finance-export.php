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
$pdo->exec("INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES ('finance_owner','fixture','Finance Owner','owner',1)");
$adminId = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO users (telegram_id,username,first_name) VALUES (914101,'finance_export','Export')");
$pdo->exec("INSERT INTO plans (code,name,duration_days,device_limit,traffic_gb,is_active) VALUES ('finance-export','Finance export',30,1,10,1)");
$pdo->exec("INSERT INTO orders (public_id,user_id,plan_id,provider,amount,currency,status,external_id,idempotency_key,paid_at) VALUES ('finance-export-order',1,1,'yookassa',100,'RUB','paid','=FORMULA','finance-export-key',CURRENT_TIMESTAMP)");
Auth::loginAdmin($adminId);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_GET = ['currency' => 'RUB'];
ob_start();
(new AdminController())->financeExport();
$csv = (string) ob_get_clean();
$audit = $pdo->query("SELECT action,entity_type,context FROM audit_log WHERE action='finance.export' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$context = $audit ? json_decode((string) $audit['context'], true) : null;
echo 'CSV_SAFE=' . (str_contains($csv, "'=FORMULA") ? '1' : '0') . PHP_EOL;
echo 'AUDIT=' . ($audit ? '1' : '0') . PHP_EOL;
echo 'AUDIT_ROWS=' . (int) ($context['rows'] ?? -1) . PHP_EOL;
echo 'AUDIT_HASH=' . (preg_match('/^[a-f0-9]{64}$/', (string) ($context['sha256'] ?? '')) === 1 ? '1' : '0') . PHP_EOL;
echo 'AUDIT_MINIMIZED=' . (!str_contains((string) ($audit['context'] ?? ''), '=FORMULA') ? '1' : '0') . PHP_EOL;
