<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Operations;

use Vpn\Cabinet\Core\Id;

final class CorrelationContext
{
    private static ?string $correlationId = null;

    public static function initializeHttp(): string
    {
        $provided = (string) ($_SERVER['HTTP_X_CORRELATION_ID'] ?? $_SERVER['HTTP_X_REQUEST_ID'] ?? '');
        self::$correlationId = self::normalize($provided) ?? Id::uuid();
        return self::$correlationId;
    }

    public static function ensure(): string
    {
        if (self::$correlationId === null) {
            self::$correlationId = Id::uuid();
        }
        return self::$correlationId;
    }

    public static function current(): ?string
    {
        return self::$correlationId;
    }

    public static function adopt(?string $correlationId): string
    {
        self::$correlationId = self::normalize((string) $correlationId) ?? self::ensure();
        return self::$correlationId;
    }

    public static function clear(): void
    {
        self::$correlationId = null;
    }

    public static function run(?string $correlationId, callable $callback): mixed
    {
        $previous = self::$correlationId;
        self::$correlationId = self::normalize((string) $correlationId) ?? Id::uuid();
        try {
            return $callback();
        } finally {
            self::$correlationId = $previous;
        }
    }

    public static function normalize(string $correlationId): ?string
    {
        $correlationId = trim($correlationId);
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{7,63}$/D', $correlationId) !== 1) {
            return null;
        }
        return $correlationId;
    }
}
