<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Security;

use Vpn\Cabinet\Core\Config;

/**
 * Contract-only model for a future management API.
 *
 * T19 intentionally registers no HTTP route and issues no key. Consumers must
 * be approved before an operation is added to a versioned allowlist.
 */
final class ManagementApiContract
{
    public const VERSION = 'v1';
    public const KEY_PREFIX = 'vpc_mk_';
    public const MAX_TTL_SECONDS = 7776000;
    public const MAX_RATE_LIMIT_PER_MINUTE = 600;

    public const SCOPES = [
        'users:read',
        'subscriptions:read',
        'finance:read',
        'support:read',
        'audit:read',
    ];

    public const IDEMPOTENT_MUTATION_HEADERS = [
        'Authorization',
        'Idempotency-Key',
        'X-Correlation-ID',
    ];

    public static function normalizeScopes(array $scopes): array
    {
        $normalized = array_values(array_unique(array_map(
            static fn (mixed $scope): string => strtolower(trim((string) $scope)),
            $scopes,
        )));
        sort($normalized);
        if ($normalized === [] || array_diff($normalized, self::SCOPES) !== []) {
            throw new \InvalidArgumentException('Management API scopes должны быть непустым подмножеством allowlist.');
        }
        return $normalized;
    }

    public static function validateExpiry(int $issuedAt, int $expiresAt): void
    {
        if ($issuedAt < 1 || $expiresAt <= $issuedAt || $expiresAt - $issuedAt > self::MAX_TTL_SECONDS) {
            throw new \InvalidArgumentException('Management API key должен иметь ограниченный срок действия.');
        }
    }

    public static function validateRateLimit(int $perMinute): void
    {
        if ($perMinute < 1 || $perMinute > self::MAX_RATE_LIMIT_PER_MINUTE) {
            throw new \InvalidArgumentException('Management API rate limit вне разрешённого диапазона.');
        }
    }

    public static function keyHash(string $plaintext): string
    {
        if (!str_starts_with($plaintext, self::KEY_PREFIX) || strlen($plaintext) < strlen(self::KEY_PREFIX) + 43) {
            throw new \InvalidArgumentException('Management API key имеет некорректный формат или недостаточную энтропию.');
        }
        $appKey = (string) Config::get('app.key', '');
        if ($appKey === '') {
            throw new \RuntimeException('APP_KEY обязателен для hashing management API keys.');
        }
        return hash_hmac('sha256', $plaintext, $appKey);
    }

    public static function idempotencyKeyHash(string $idempotencyKey): string
    {
        $idempotencyKey = trim($idempotencyKey);
        if (strlen($idempotencyKey) < 16 || strlen($idempotencyKey) > 128 || preg_match('/^[A-Za-z0-9._:-]+$/', $idempotencyKey) !== 1) {
            throw new \InvalidArgumentException('Некорректный Idempotency-Key.');
        }
        return hash('sha256', $idempotencyKey);
    }
}
