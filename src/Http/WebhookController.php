<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Http;

use Closure;
use JsonException;
use InvalidArgumentException;
use LengthException;
use Throwable;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Logger;
use Vpn\Cabinet\Core\Web;
use Vpn\Cabinet\Payment\PaymentService;
use Vpn\Cabinet\Payment\WebhookPermanentFailure;
use Vpn\Cabinet\Security\RateLimitExceeded;
use Vpn\Cabinet\Security\WebhookRequestGuard;
use Vpn\Cabinet\Telegram\BotService;
use Vpn\Cabinet\Telegram\TelegramUpdateBusy;
use Vpn\Cabinet\Telegram\TelegramUpdateProcessor;

final class WebhookController
{
    private readonly TelegramUpdateProcessor $telegramUpdates;
    private readonly Closure $telegramInput;

    public function __construct(
        private readonly BotService $bot = new BotService(),
        private readonly PaymentService $payments = new PaymentService(),
        private readonly WebhookRequestGuard $webhookGuard = new WebhookRequestGuard(),
        ?TelegramUpdateProcessor $telegramUpdates = null,
        ?callable $telegramInput = null,
    ) {
        $this->telegramUpdates = $telegramUpdates ?? new TelegramUpdateProcessor([$this->bot, 'handle']);
        $this->telegramInput = $telegramInput !== null
            ? Closure::fromCallable($telegramInput)
            : static fn (): string => (string) file_get_contents('php://input');
    }

    public function telegram(): void
    {
        $provided = (string) ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '');
        $expected = (string) Config::get('telegram.webhook_secret');
        if ($expected === '' || !hash_equals($expected, $provided)) {
            Web::json(['ok' => false], 403);
        }
        $update = json_decode(($this->telegramInput)(), true);
        if (!is_array($update)) {
            Web::json(['ok' => false], 400);
        }
        try {
            $this->telegramUpdates->process($update);
        } catch (InvalidArgumentException) {
            Web::json(['ok' => false], 400);
        } catch (TelegramUpdateBusy $exception) {
            header('Retry-After: 1');
            Logger::warning('Telegram update lease busy', ['update_id' => $update['update_id'] ?? null]);
            Web::json(['ok' => false], 503);
        } catch (Throwable $exception) {
            header('Retry-After: 1');
            Logger::error('Telegram update failed', ['update_id' => $update['update_id'] ?? null, 'type' => $exception::class]);
            Web::json(['ok' => false], 503);
        }
        Web::json(['ok' => true]);
    }

    public function cryptoPay(): void
    {
        $raw = $this->guardedRawBody('cryptopay');
        $signature = (string) ($_SERVER['HTTP_CRYPTO_PAY_API_SIGNATURE'] ?? '');
        try {
            $this->payments->acceptCryptoWebhook($raw, $signature);
            Web::json(['ok' => true]);
        } catch (WebhookPermanentFailure|JsonException $exception) {
            Logger::warning('Crypto Pay webhook rejected', ['type' => $exception::class]);
            Web::json(['ok' => false], 400);
        } catch (Throwable $exception) {
            Logger::error('Crypto Pay webhook failed', ['type' => $exception::class]);
            Web::json(['ok' => false], 503);
        }
    }

    public function yooKassa(): void
    {
        $raw = $this->guardedRawBody('yookassa');
        try {
            $notification = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            Web::json(['ok' => false], 400);
        }
        if (!is_array($notification)) {
            Web::json(['ok' => false], 400);
        }
        try {
            $this->payments->acceptYooKassaWebhook($notification);
            Web::json(['ok' => true]);
        } catch (WebhookPermanentFailure $exception) {
            Logger::warning('YooKassa webhook rejected', ['type' => $exception::class]);
            Web::json(['ok' => false], 400);
        } catch (Throwable $exception) {
            Logger::error('YooKassa webhook failed', ['type' => $exception::class]);
            Web::json(['ok' => false], 503);
        }
    }

    private function guardedRawBody(string $provider): string
    {
        try {
            $raw = $this->webhookGuard->readRawBody();
            $this->webhookGuard->consume($provider, Web::ip());
            return $raw;
        } catch (LengthException) {
            Web::json(['ok' => false], 413);
        } catch (RateLimitExceeded $exception) {
            header('Retry-After: ' . (string) $exception->retryAfter());
            Web::json(['ok' => false], 429);
        }
    }
}
