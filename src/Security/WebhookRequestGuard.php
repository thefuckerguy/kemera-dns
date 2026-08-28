<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Security;

use Closure;
use LengthException;
use PDO;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;

final class WebhookRequestGuard
{
    private readonly Closure $clock;

    public function __construct(?callable $clock = null)
    {
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : static fn (): int => time();
    }

    public function readRawBody(): string
    {
        $max = $this->maxBodyBytes();
        $declared = isset($_SERVER['CONTENT_LENGTH']) && is_numeric($_SERVER['CONTENT_LENGTH'])
            ? (int) $_SERVER['CONTENT_LENGTH']
            : null;
        if ($declared !== null && $declared > $max) {
            throw new LengthException('Webhook body превышает допустимый размер.');
        }
        $body = file_get_contents('php://input', false, null, 0, $max + 1);
        if ($body === false) {
            throw new \RuntimeException('Не удалось прочитать webhook body.');
        }
        $this->assertBodySize($body, $declared);
        return $body;
    }

    public function assertBodySize(string $body, ?int $declaredLength = null): void
    {
        $max = $this->maxBodyBytes();
        if (($declaredLength !== null && $declaredLength > $max) || strlen($body) > $max) {
            throw new LengthException('Webhook body превышает допустимый размер.');
        }
    }

    public function consume(string $provider, string $source): void
    {
        $provider = strtolower(trim($provider));
        if (!in_array($provider, ['cryptopay', 'yookassa'], true)) {
            throw new \InvalidArgumentException('Неизвестная webhook rate-limit policy.');
        }
        $now = (int) ($this->clock)();
        $window = max(1, min(3600, (int) Config::get('webhooks.rate_limit_window_seconds', 60)));
        $policies = [
            's:' . $this->digest(trim($source) !== '' ? trim($source) : '<unknown>') => max(1, (int) Config::get('webhooks.rate_limit_source', 120)),
            'global' => max(1, (int) Config::get('webhooks.rate_limit_global', 3000)),
        ];

        $retryAfter = Database::transaction(function (PDO $pdo) use ($provider, $policies, $now, $window): int {
            $retryAfter = 0;
            foreach ($policies as $bucket => $limit) {
                $row = $this->consumeBucket($pdo, $provider, $bucket, $now, $window);
                if ((int) $row['attempts'] > $limit) {
                    $expires = strtotime((string) $row['window_expires_at']) ?: ($now + $window);
                    $retryAfter = max($retryAfter, max(1, $expires - $now));
                }
            }
            return $retryAfter;
        });
        if ($retryAfter > 0) {
            throw new RateLimitExceeded('webhook_' . $provider, $retryAfter);
        }
    }

    public function pruneExpired(): int
    {
        $stmt = Database::connection()->prepare('DELETE FROM webhook_rate_limits WHERE window_expires_at<?');
        $stmt->execute([date('Y-m-d H:i:s', (int) ($this->clock)() - 86400)]);
        return $stmt->rowCount();
    }

    /** @return array{attempts:int,window_expires_at:string} */
    private function consumeBucket(PDO $pdo, string $provider, string $bucket, int $now, int $window): array
    {
        $nowAt = date('Y-m-d H:i:s', $now);
        $expiresAt = date('Y-m-d H:i:s', $now + $window);
        $sql = Database::isSqlite()
            ? 'INSERT INTO webhook_rate_limits (provider,bucket_key,attempts,window_started_at,window_expires_at,updated_at)
               VALUES (?,?,1,?,?,?)
               ON CONFLICT(provider,bucket_key) DO UPDATE SET
                 attempts=CASE WHEN window_expires_at<=? THEN 1 ELSE attempts+1 END,
                 window_started_at=CASE WHEN window_expires_at<=? THEN ? ELSE window_started_at END,
                 window_expires_at=CASE WHEN window_expires_at<=? THEN ? ELSE window_expires_at END,
                 updated_at=?'
            : 'INSERT INTO webhook_rate_limits (provider,bucket_key,attempts,window_started_at,window_expires_at,updated_at)
               VALUES (?,?,1,?,?,?)
               ON DUPLICATE KEY UPDATE
                 attempts=IF(window_expires_at<=?,1,attempts+1),
                 window_started_at=IF(window_expires_at<=?,?,window_started_at),
                 window_expires_at=IF(window_expires_at<=?,?,window_expires_at),
                 updated_at=?';
        $pdo->prepare($sql)->execute([
            $provider,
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
        $stmt = $pdo->prepare('SELECT attempts,window_expires_at FROM webhook_rate_limits WHERE provider=? AND bucket_key=?');
        $stmt->execute([$provider, $bucket]);
        return (array) $stmt->fetch(PDO::FETCH_ASSOC);
    }

    private function maxBodyBytes(): int
    {
        return max(1024, min(2 * 1024 * 1024, (int) Config::get('webhooks.max_body_bytes', 262144)));
    }

    private function digest(string $value): string
    {
        $key = (string) Config::get('app.key', '');
        return hash_hmac('sha256', $value, $key !== '' ? $key : 'vpn-cabinet-webhook-rate-limit');
    }
}
