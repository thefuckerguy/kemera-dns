<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Core;

final class Config
{
    private static array $values = [];

    public static function bootstrap(array $values): void
    {
        self::$values = $values;
    }

    public static function get(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null || $key === '') {
            return self::$values;
        }
        $value = self::$values;
        foreach (explode('.', $key) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }
        return $value;
    }

    public static function set(string $key, mixed $value): void
    {
        $segments = explode('.', $key);
        $target = &self::$values;
        foreach ($segments as $segment) {
            if (!isset($target[$segment]) || !is_array($target[$segment])) {
                $target[$segment] = [];
            }
            $target = &$target[$segment];
        }
        $target = $value;
    }
}
