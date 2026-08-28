<?php

declare(strict_types=1);

use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Env;
use Vpn\Cabinet\Core\Logger;
use Vpn\Cabinet\Core\SettingsService;
use Vpn\Cabinet\Operations\CorrelationContext;

define('BASE_PATH', __DIR__);

spl_autoload_register(static function (string $class): void {
    $prefix = 'Vpn\\Cabinet\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = BASE_PATH . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

Env::load(BASE_PATH . '/.env');
Config::bootstrap(require BASE_PATH . '/config/app.php');

date_default_timezone_set((string) Config::get('app.timezone', 'Europe/Moscow'));
ini_set('display_errors', Config::get('app.debug', false) ? '1' : '0');
ini_set('log_errors', '1');
ini_set('error_log', BASE_PATH . '/storage/logs/php-error.log');

set_exception_handler(static function (Throwable $exception): void {
    Logger::error('Uncaught exception', [
        'type' => $exception::class,
        'message' => $exception->getMessage(),
        'file' => $exception->getFile(),
        'line' => $exception->getLine(),
        'trace' => $exception->getTraceAsString(),
    ]);

    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $exception->getMessage() . PHP_EOL);
        exit(1);
    }

    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    if (str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/webhooks/')) {
        echo json_encode(['ok' => false], JSON_UNESCAPED_UNICODE);
        return;
    }

    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><title>Ошибка</title><h1>Внутренняя ошибка</h1><p>Попробуйте позже.</p>';
});

register_shutdown_function(static function (): void {
    $error = error_get_last();
    if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        Logger::error('Fatal PHP error', $error);
    }
});

Database::configure((array) Config::get('database'));

if (PHP_SAPI === 'cli') {
    CorrelationContext::ensure();
} else {
    CorrelationContext::initializeHttp();
}

$bootstrapRequestPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
$healthRequestSkipsRuntimeSettings = in_array($bootstrapRequestPath, ['/health', '/health/live', '/health/ready', '/metrics'], true);
if (Config::get('system.installed', false) && !$healthRequestSkipsRuntimeSettings) {
    try {
        (new SettingsService())->loadIntoConfig();
    } catch (Throwable $exception) {
        Logger::warning('Runtime settings could not be loaded', ['error' => $exception->getMessage()]);
    }
}
