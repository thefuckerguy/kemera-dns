<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}
require dirname(__DIR__) . '/bootstrap.php';

use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Telegram\TelegramApi;

$url = rtrim((string) Config::get('app.cabinet_url'), '/') . '/webhooks/telegram';
$secret = (string) Config::get('telegram.webhook_secret');
if ($secret === '' || strlen($secret) < 16) {
    fwrite(STDERR, "TELEGRAM_WEBHOOK_SECRET должен содержать не менее 16 символов.\n");
    exit(1);
}
$result = (new TelegramApi())->setWebhook($url, $secret);
echo "Webhook установлен: {$url}\n";
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
