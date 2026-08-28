<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Domain;

use Closure;
use PDO;
use RuntimeException;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Security\RateLimitExceeded;

final class SupportQuotaService
{
    public const TICKET_CREATE = 'ticket_create';
    public const USER_MESSAGE = 'user_message';

    private readonly Closure $clock;

    public function __construct(?callable $clock = null)
    {
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : static fn (): int => time();
    }

    public function consumeCreate(PDO $pdo, int $userId): void
    {
        $openLimit = max(1, min(100, (int) Config::get('support.open_ticket_limit', 5)));
        // The atomic rate bucket also serializes concurrent creates for this
        // user before the open-ticket count is evaluated.
        $this->consume(
            $pdo,
            self::TICKET_CREATE,
            $userId,
            max(1, min(1000, (int) Config::get('support.ticket_create_limit', 3))),
            max(60, min(86400, (int) Config::get('support.ticket_create_window_seconds', 3600))),
        );
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM tickets WHERE user_id=? AND status<>"closed"');
        $stmt->execute([$userId]);
        if ((int) $stmt->fetchColumn() >= $openLimit) {
            throw new RuntimeException('Достигнут лимит открытых обращений. Закройте существующий диалог или дождитесь ответа поддержки.');
        }
    }

    public function consumeUserMessage(PDO $pdo, int $userId): void
    {
        $this->consume(
            $pdo,
            self::USER_MESSAGE,
            $userId,
            max(1, min(10000, (int) Config::get('support.message_limit', 30))),
            max(60, min(86400, (int) Config::get('support.message_window_seconds', 3600))),
        );
    }

    public function pruneExpired(): int
    {
        $stmt = Database::connection()->prepare('DELETE FROM support_rate_limits WHERE window_expires_at<?');
        $stmt->execute([date('Y-m-d H:i:s', (int) ($this->clock)() - 86400)]);
        return $stmt->rowCount();
    }

    private function consume(PDO $pdo, string $scope, int $userId, int $limit, int $window): void
    {
        if ($userId < 1) {
            throw new RuntimeException('Некорректный клиент для support quota.');
        }
        $now = (int) ($this->clock)();
        $nowAt = date('Y-m-d H:i:s', $now);
        $expiresAt = date('Y-m-d H:i:s', $now + $window);
        $sql = Database::isSqlite()
            ? 'INSERT INTO support_rate_limits (scope_key,user_id,attempts,window_started_at,window_expires_at,updated_at)
               VALUES (?,?,1,?,?,?)
               ON CONFLICT(scope_key,user_id) DO UPDATE SET
                 attempts=CASE WHEN window_expires_at<=? THEN 1 ELSE attempts+1 END,
                 window_started_at=CASE WHEN window_expires_at<=? THEN ? ELSE window_started_at END,
                 window_expires_at=CASE WHEN window_expires_at<=? THEN ? ELSE window_expires_at END,
                 updated_at=?'
            : 'INSERT INTO support_rate_limits (scope_key,user_id,attempts,window_started_at,window_expires_at,updated_at)
               VALUES (?,?,1,?,?,?)
               ON DUPLICATE KEY UPDATE
                 attempts=IF(window_expires_at<=?,1,attempts+1),
                 window_started_at=IF(window_expires_at<=?,?,window_started_at),
                 window_expires_at=IF(window_expires_at<=?,?,window_expires_at),
                 updated_at=?';
        $pdo->prepare($sql)->execute([
            $scope,
            $userId,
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
        $stmt = $pdo->prepare('SELECT attempts,window_expires_at FROM support_rate_limits WHERE scope_key=? AND user_id=?');
        $stmt->execute([$scope, $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        if ((int) ($row['attempts'] ?? 0) > $limit) {
            $retryAfter = max(1, (strtotime((string) ($row['window_expires_at'] ?? '')) ?: ($now + $window)) - $now);
            throw new RateLimitExceeded('support.' . $scope, $retryAfter);
        }
    }
}
