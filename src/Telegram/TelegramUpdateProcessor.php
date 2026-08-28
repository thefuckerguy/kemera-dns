<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Telegram;

use Closure;
use Throwable;
use Vpn\Cabinet\Security\RateLimitExceeded;

final class TelegramUpdateProcessor
{
    public const PROCESSED = 'processed';
    public const DUPLICATE = 'duplicate';
    public const DENIED = 'denied';

    private readonly Closure $handler;

    public function __construct(
        ?callable $handler = null,
        private readonly TelegramUpdateClassifier $classifier = new TelegramUpdateClassifier(),
        private readonly TelegramInboxService $inbox = new TelegramInboxService(),
        private readonly TelegramRateLimiter $limiter = new TelegramRateLimiter(),
        private readonly TelegramAuditService $audit = new TelegramAuditService(),
    ) {
        $this->handler = $handler !== null
            ? Closure::fromCallable($handler)
            : Closure::fromCallable([new BotService(), 'handle']);
    }

    public function process(array $update): string
    {
        $context = $this->classifier->classify($update);
        $claim = $this->inbox->receiveAndClaim($context);
        $context = $claim['context'];
        if ($claim['status'] === TelegramInboxService::DUPLICATE) {
            $this->audit->record($context, false, $claim['reason']);
            return self::DUPLICATE;
        }
        $lease = $claim['lease'];
        if (!is_array($lease)) {
            throw new TelegramUpdateBusy('Telegram update lease отсутствует.');
        }
        $attempt = (int) ($lease['attempts'] ?? 0);

        try {
            if ($claim['quota_checked'] !== true) {
                try {
                    $this->limiter->consume(
                        $context,
                        function (\PDO $pdo) use ($context, $lease, $attempt): void {
                            $this->inbox->markQuotaCheckedInTransaction($pdo, $lease);
                            $this->audit->record($context, true, 'admitted', $attempt);
                        },
                        function (\PDO $pdo) use ($context, $lease, $attempt): void {
                            $this->audit->record($context, false, 'rate_limit', $attempt);
                            $this->inbox->denyInTransaction($pdo, $lease, 'rate_limit');
                        },
                    );
                } catch (RateLimitExceeded) {
                    return self::DENIED;
                }
            }

            ($this->handler)($update);
            $this->inbox->complete($lease);
            return self::PROCESSED;
        } catch (Throwable $exception) {
            try {
                $this->inbox->retryable($lease, $exception);
            } catch (Throwable) {
                // Preserve the original processing error. An expired lease can
                // still be reclaimed by a later delivery.
            }
            try {
                $this->audit->record($context, false, 'processing_failed', $attempt);
            } catch (Throwable) {
                // Audit storage failure must not replace the processing error.
            }
            throw $exception;
        }
    }
}
