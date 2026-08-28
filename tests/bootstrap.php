<?php

declare(strict_types=1);

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

spl_autoload_register(static function (string $class): void {
    $prefixes = [
        'Vpn\\Cabinet\\Tests\\' => BASE_PATH . '/tests/',
        'Vpn\\Cabinet\\' => BASE_PATH . '/src/',
    ];
    foreach ($prefixes as $prefix => $directory) {
        if (!str_starts_with($class, $prefix)) {
            continue;
        }
        $relative = substr($class, strlen($prefix));
        $file = $directory . str_replace('\\', '/', $relative) . '.php';
        if (is_file($file)) {
            require $file;
        }
        return;
    }
});

date_default_timezone_set('Europe/Moscow');
ini_set('session.cache_limiter', '');

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if ((error_reporting() & $severity) === 0) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

\Vpn\Cabinet\Core\Config::bootstrap([
    'app' => [
        'name' => 'VPN Cabinet Test',
        'env' => 'production',
        'debug' => false,
        'url' => 'https://cabinet.example.test',
        'cabinet_url' => 'https://cabinet.example.test',
        'admin_url' => 'https://admin.example.test',
        'subscription_url' => 'https://subscription.example.test',
        'timezone' => 'Europe/Moscow',
        'key' => base64_encode(str_repeat('T', 32)),
        'session_name' => 'vpn_cabinet_test',
        'trust_proxy' => false,
    ],
    'security' => [
        'user_session_idle_seconds' => 43200,
        'user_session_absolute_seconds' => 604800,
        'admin_session_idle_seconds' => 1800,
        'admin_session_absolute_seconds' => 43200,
        'recent_auth_seconds' => 600,
        'admin_step_up_seconds' => 300,
        'admin_mfa_setup_seconds' => 600,
        'admin_mfa_pending_login_seconds' => 300,
        'admin_session_retention_days' => 90,
    ],
    'telegram' => [
        'token' => '000000000:test-fixture-token',
        'webhook_secret' => 'test-webhook-proof',
        'support_forum_id' => '',
    ],
    'cryptopay' => [
        'token' => 'test-crypto-pay-token',
        'api_url' => 'https://pay.crypt.bot/api',
    ],
    'yookassa' => [
        'shop_id' => 'test-shop',
        'secret_key' => 'test-yookassa-key',
        'receipt_enabled' => false,
    ],
    'mail' => [
        'from_email' => 'noreply@example.test',
        'from_name' => 'VPN Cabinet Test',
    ],
    'activation' => [
        'event_retention_days' => 400,
        'reconcile_limit' => 200,
        'followup_grace_hours' => 24,
        'followup_max_per_run' => 100,
        'followup_max_per_user' => 3,
        'suppression_days' => 30,
    ],
    'updates' => ['max_zip_mb' => 1],
    'observability' => [
        'metrics_token_hash' => '',
        'metrics_max_bytes' => 65536,
        'log_path' => '',
        'disk_reserve_bytes' => 0,
    ],
    'outbound' => [
        'allow_http' => false,
        'allow_insecure_tls' => false,
        'allowed_https_ports' => [443, 8443],
        'allowed_http_ports' => [],
        'allowed_private_cidrs' => [],
    ],
]);

// Child probes load the application bootstrap, so propagate the disabled test
// log path and keep concurrent suites from writing runtime artifacts here.
$_ENV['OBSERVABILITY_LOG_PATH'] = '';
$_SERVER['OBSERVABILITY_LOG_PATH'] = '';
if (function_exists('putenv')) {
    putenv('OBSERVABILITY_LOG_PATH=');
}
