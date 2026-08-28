<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Telegram;

use Closure;
use PDO;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Security\RateLimitExceeded;

final class TelegramRateLimiter
{
    private readonly Closure $clock;

    public function __construct(?callable $clock = null)
    {
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : static fn (): int => time();
    }

    /** @param array<string,mixed> $context */
    public function consume(array $context, ?callable $onAllowed = null, ?callable $onDenied = null): void
    {
        $now = (int) ($this->clock)();
        $actor = (string) ($context['actor_id'] ?? 'unknown');
        $action = (string) ($context['action_type'] ?? 'update.unknown');
        $bucket = $this->digest($actor !== '' ? $actor : 'unknown');
        $policies = [
            ['scope' => 'user', 'bucket' => $bucket, ...$this->policy('user', 60, 60)],
            ['scope' => 'action:' . mb_substr($action, 0, 80), 'bucket' => $bucket, ...$this->policy('action', 20, 60)],
        ];
        if (($context['is_callback'] ?? false) === true) {
            $policies[] = ['scope' => 'callback', 'bucket' => $bucket, ...$this->policy('callback', 30, 60)];
        }
        if ($action === 'ticket.create') {
            $policies[] = ['scope' => 'ticket_creation', 'bucket' => $bucket, ...$this->policy('ticket', 3, 3600)];
        }
        if (str_starts_with($action, 'magic_link.')) {
            $policies[] = ['scope' => 'magic_link', 'bucket' => $bucket, ...$this->policy('magic_link', 5, 600)];
        }
        if ($action === 'payment.initiate') {
            $policies[] = ['scope' => 'payment_initiation', 'bucket' => $bucket, ...$this->policy('payment', 5, 300)];
        }

        $retryAfter = Database::transaction(function (PDO $pdo) use ($policies, $now, $onAllowed, $onDenied): int {
            $retryAfter = 0;
            foreach ($policies as $policy) {
                $row = $this->consumeBucket(
                    $pdo,
                    (string) $policy['scope'],
                    (string) $policy['bucket'],
                    $now,
                    (int) $policy['window'],
                );
                if ((int) $row['attempts'] > (int) $policy['limit']) {
                    $expiresAt = strtotime((string) $row['window_expires_at']) ?: ($now + (int) $policy['window']);
                    $retryAfter = max($retryAfter, max(1, $expiresAt - $now));
                }
            }
            if ($retryAfter === 0 && $onAllowed !== null) {
                $onAllowed($pdo);
            } elseif ($retryAfter > 0 && $onDenied !== null) {
                $onDenied($pdo, $retryAfter);
            }
            return $retryAfter;
        });

        if ($retryAfter > 0) {
            throw new RateLimitExceeded($action, $retryAfter);
        }
    }

    public function pruneExpired(): int
    {
        $stmt = Database::connection()->prepare('DELETE FROM telegram_rate_limits WHERE window_expires_at<?');
        $stmt->execute([date('Y-m-d H:i:s', (int) ($this->clock)() - 86400)]);
        return $stmt->rowCount();
    }

    /** @return array{limit:int,window:int} */
    private function policy(string $name, int $defaultLimit, int $defaultWindow): array
    {
        return [
            'limit' => max(1, min(100000, (int) Config::get('telegram.rate_' . $name . '_limit', $defaultLimit))),
            'window' => max(1, min(86400, (int) Config::get('telegram.rate_' . $name . '_window_seconds', $defaultWindow))),
        ];
    }

    /** @return array{attempts:int,window_expires_at:string} */
    private function consumeBucket(PDO $pdo, string $scope, string $bucket, int $now, int $window): array
    {
        $nowAt = date('Y-m-d H:i:s', $now);
        $expiresAt = date('Y-m-d H:i:s', $now + $window);
        $sql = Database::isSqlite()
            ? 'INSERT INTO telegram_rate_limits
               (scope_key,bucket_key,attempts,window_started_at,window_expires_at,updated_at)
               VALUES (?,?,1,?,?,?)
               ON CONFLICT(scope_key,bucket_key) DO UPDATE SET
                 attempts=CASE WHEN window_expires_at<=? THEN 1 ELSE attempts+1 END,
                 window_started_at=CASE WHEN window_expires_at<=? THEN ? ELSE window_started_at END,
                 window_expires_at=CASE WHEN window_expires_at<=? THEN ? ELSE window_expires_at END,
                 updated_at=?'
            : 'INSERT INTO telegram_rate_limits
               (scope_key,bucket_key,attempts,window_started_at,window_expires_at,updated_at)
               VALUES (?,?,1,?,?,?)
               ON DUPLICATE KEY UPDATE
                 attempts=IF(window_expires_at<=?,1,attempts+1),
                 window_started_at=IF(window_expires_at<=?,?,window_started_at),
                 window_expires_at=IF(window_expires_at<=?,?,window_expires_at),
                 updated_at=?';
        $pdo->prepare($sql)->execute([
            $scope,
            $bucket,
            $nowAt,
            $expiresAt,
            $nowAt,
            $nowAt,
            $nowAt,
            $nowAt,
            $nowAt,
            $expiresAt,
            $nowAt,
        ]);
        $stmt = $pdo->prepare('SELECT attempts,window_expires_at FROM telegram_rate_limits WHERE scope_key=? AND bucket_key=?');
        $stmt->execute([$scope, $bucket]);
        return (array) $stmt->fetch(PDO::FETCH_ASSOC);
    }

    private function digest(string $value): string
    {
        $key = (string) Config::get('app.key', '');
        return hash_hmac('sha256', $value, $key !== '' ? $key : 'vpn-cabinet-telegram-rate-limit');
    }
}
