<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Security;

use Closure;
use PDO;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Logger;

final class AuthRateLimiter
{
    public const LOGIN = 'login';
    public const ADMIN_LOGIN = 'admin_login';
    public const ADMIN_MFA = 'admin_mfa';
    public const ADMIN_STEP_UP = 'admin_step_up';
    public const REGISTRATION_OTP = 'registration_otp';
    public const PASSWORD_RESET_OTP = 'password_reset_otp';
    public const EMAIL_CHANGE_OTP = 'email_change_otp';

    /** @var array<string,array<string,array{limit:int,window:int}>> */
    private const POLICIES = [
        self::LOGIN => [
            'identifier' => ['limit' => 5, 'window' => 900],
            'source' => ['limit' => 40, 'window' => 900],
            'global' => ['limit' => 1000, 'window' => 60],
        ],
        self::ADMIN_LOGIN => [
            'identifier' => ['limit' => 5, 'window' => 900],
            'source' => ['limit' => 20, 'window' => 900],
            'global' => ['limit' => 200, 'window' => 60],
        ],
        self::ADMIN_MFA => [
            'identifier' => ['limit' => 5, 'window' => 300],
            'source' => ['limit' => 20, 'window' => 300],
            'global' => ['limit' => 200, 'window' => 60],
        ],
        self::ADMIN_STEP_UP => [
            'identifier' => ['limit' => 5, 'window' => 300],
            'source' => ['limit' => 20, 'window' => 300],
            'global' => ['limit' => 200, 'window' => 60],
        ],
        self::REGISTRATION_OTP => [
            'identifier' => ['limit' => 1, 'window' => 60],
            'source' => ['limit' => 10, 'window' => 3600],
            'global' => ['limit' => 100, 'window' => 60],
        ],
        self::PASSWORD_RESET_OTP => [
            'identifier' => ['limit' => 1, 'window' => 60],
            'source' => ['limit' => 10, 'window' => 3600],
            'global' => ['limit' => 100, 'window' => 60],
        ],
        self::EMAIL_CHANGE_OTP => [
            'identifier' => ['limit' => 1, 'window' => 60],
            'source' => ['limit' => 10, 'window' => 3600],
            'global' => ['limit' => 100, 'window' => 60],
        ],
    ];

    public function __construct(private readonly ?Closure $clock = null)
    {
    }

    /**
     * Atomically consumes identifier, source/IP and global buckets in one DB transaction.
     * A denied request is still counted so parallel retries cannot hover at the boundary.
     */
    public function consume(string $action, string $identifier, string $source): void
    {
        $policy = self::POLICIES[$action] ?? null;
        if ($policy === null) {
            throw new \InvalidArgumentException('Неизвестная auth rate-limit policy.');
        }

        $now = $this->now();
        $identifier = mb_strtolower(trim($identifier));
        $source = trim($source);
        $buckets = [
            'identifier' => 'i:' . $this->digest($identifier !== '' ? $identifier : '<empty>'),
            'source' => 's:' . $this->digest($source !== '' ? $source : '<unknown>'),
            'global' => 'global',
        ];

        $retryAfter = Database::transaction(function (PDO $pdo) use ($action, $policy, $buckets, $now): int {
            $retryAfter = 0;
            foreach ($buckets as $type => $bucketKey) {
                $bucketPolicy = $policy[$type];
                $row = $this->consumeBucket($pdo, $action, $bucketKey, $now, $bucketPolicy['window']);
                if ((int) $row['attempts'] > $bucketPolicy['limit']) {
                    $expiresAt = strtotime((string) $row['window_expires_at']) ?: ($now + $bucketPolicy['window']);
                    $retryAfter = max($retryAfter, max(1, $expiresAt - $now));
                }
            }
            return $retryAfter;
        });

        if ($retryAfter > 0) {
            Logger::warning('Authentication rate limit exceeded', ['action' => $action]);
            throw new RateLimitExceeded($action, $retryAfter);
        }
    }

    public function clearIdentifier(string $action, string $identifier): void
    {
        if (!isset(self::POLICIES[$action])) {
            return;
        }
        $key = 'i:' . $this->digest(mb_strtolower(trim($identifier)) ?: '<empty>');
        $stmt = Database::connection()->prepare('DELETE FROM auth_rate_limits WHERE action=? AND bucket_key=?');
        $stmt->execute([$action, $key]);
    }

    public function pruneExpired(): int
    {
        $stmt = Database::connection()->prepare('DELETE FROM auth_rate_limits WHERE window_expires_at<?');
        $stmt->execute([date('Y-m-d H:i:s', $this->now() - 86400)]);
        return $stmt->rowCount();
    }

    /** @return array{attempts:int,window_expires_at:string} */
    private function consumeBucket(PDO $pdo, string $action, string $bucketKey, int $now, int $window): array
    {
        $nowAt = date('Y-m-d H:i:s', $now);
        $expiresAt = date('Y-m-d H:i:s', $now + $window);
        $sql = Database::isSqlite()
            ? 'INSERT INTO auth_rate_limits (action,bucket_key,attempts,window_started_at,window_expires_at,updated_at)
               VALUES (?,?,1,?,?,?)
               ON CONFLICT(action,bucket_key) DO UPDATE SET
                 attempts=CASE WHEN window_expires_at<=? THEN 1 ELSE attempts+1 END,
                 window_started_at=CASE WHEN window_expires_at<=? THEN ? ELSE window_started_at END,
                 window_expires_at=CASE WHEN window_expires_at<=? THEN ? ELSE window_expires_at END,
                 updated_at=?'
            : 'INSERT INTO auth_rate_limits (action,bucket_key,attempts,window_started_at,window_expires_at,updated_at)
               VALUES (?,?,1,?,?,?)
               ON DUPLICATE KEY UPDATE
                 attempts=IF(window_expires_at<=?,1,attempts+1),
                 window_started_at=IF(window_expires_at<=?,?,window_started_at),
                 window_expires_at=IF(window_expires_at<=?,?,window_expires_at),
                 updated_at=?';
        $pdo->prepare($sql)->execute([
            $action,
            $bucketKey,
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
        $stmt = $pdo->prepare('SELECT attempts,window_expires_at FROM auth_rate_limits WHERE action=? AND bucket_key=?');
        $stmt->execute([$action, $bucketKey]);
        return (array) $stmt->fetch(PDO::FETCH_ASSOC);
    }

    private function digest(string $value): string
    {
        $key = (string) Config::get('app.key', '');
        return hash_hmac('sha256', $value, $key !== '' ? $key : 'vpn-cabinet-rate-limit');
    }

    private function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }
}
