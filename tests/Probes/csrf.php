<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Vpn\Cabinet\Core\Web;

$scenario = (string) ($argv[1] ?? 'missing');
$sessionPath = (string) ($argv[2] ?? sys_get_temp_dir());
session_save_path($sessionPath);
$_SERVER['REQUEST_METHOD'] = 'POST';
http_response_code(200);
Web::startSession();
$_SESSION['_csrf'] = 'known-csrf-token';
if ($scenario === 'valid') {
    $_POST['_csrf'] = 'known-csrf-token';
} elseif ($scenario === 'header') {
    $_SERVER['HTTP_X_CSRF_TOKEN'] = 'known-csrf-token';
} elseif ($scenario === 'wrong') {
    $_POST['_csrf'] = 'wrong-token';
}
register_shutdown_function(static function (): void {
    fwrite(STDOUT, "\nSTATUS=" . http_response_code() . "\n");
});
Web::requireCsrf();
echo "CSRF_OK\n";
