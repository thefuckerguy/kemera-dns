<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap.php';

use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Http\WebhookController;
use Vpn\Cabinet\Telegram\TelegramUpdateProcessor;

[$script, $databasePath, $scenario] = array_pad($argv, 3, '');
Database::configure(['connection' => 'sqlite', 'path' => $databasePath]);
Config::set('database', ['connection' => 'sqlite', 'path' => $databasePath]);
Config::set('telegram.webhook_secret', 't12-webhook-proof');
Config::set('telegram.rate_user_limit', 100);
Config::set('telegram.rate_action_limit', 100);
Config::set('telegram.rate_callback_limit', 100);
$_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] = 't12-webhook-proof';

register_shutdown_function(static function (): void {
    echo PHP_EOL . 'STATUS=' . http_response_code() . PHP_EOL;
});

$processor = new TelegramUpdateProcessor(static function () use ($scenario): void {
    if ($scenario === 'fail') {
        throw new RuntimeException('synthetic-webhook-processing-secret');
    }
});
(new WebhookController(
    telegramUpdates: $processor,
    telegramInput: static fn (): string => (string) stream_get_contents(STDIN),
))->telegram();
