<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Core;

final class Env
{
    public static function load(string $path): void
    {
        if (!is_file($path)) {
            return;
        }

        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$name, $value] = explode('=', $line, 2);
            $name = trim($name);
            $value = trim($value);
            if ($value !== '' && (($value[0] === '"' && str_ends_with($value, '"')) || ($value[0] === "'" && str_ends_with($value, "'")))) {
                $value = substr($value, 1, -1);
            }
            if (self::raw($name) === false) {
                $_ENV[$name] = $value;
                $_SERVER[$name] = $value;

                // putenv() is commonly disabled in hardened aaPanel PHP pools.
                // The application reads $_ENV/$_SERVER directly, so exporting to
                // the process environment is optional and only done when allowed.
                if (\function_exists('putenv')) {
                    \putenv($name . '=' . $value);
                }
            }
        }
    }

    public static function string(string $key, string $default = ''): string
    {
        $value = self::raw($key);
        return $value === false ? $default : (string) $value;
    }

    public static function int(string $key, int $default = 0): int
    {
        $value = self::raw($key);
        return $value === false || $value === '' ? $default : (int) $value;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $value = self::raw($key);
        if ($value === false || $value === '') {
            return $default;
        }
        return filter_var($value, FILTER_VALIDATE_BOOL);
    }

    /** @return list<string> */
    public static function csv(string $key, array $default = []): array
    {
        $value = self::string($key);
        if ($value === '') {
            return $default;
        }
        return array_values(array_filter(array_map('trim', explode(',', $value))));
    }

    private static function raw(string $key): string|false
    {
        if (\array_key_exists($key, $_ENV)) {
            return (string) $_ENV[$key];
        }
        if (\array_key_exists($key, $_SERVER)) {
            return (string) $_SERVER[$key];
        }
        if (\function_exists('getenv')) {
            $value = \getenv($key);
            return $value === false ? false : (string) $value;
        }
        return false;
    }
}
