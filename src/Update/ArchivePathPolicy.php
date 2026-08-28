<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Update;

use RuntimeException;

final class ArchivePathPolicy
{
    private const BLOCKED_PATHS = [
        '.env',
        '.env.example',
        '.git',
        'storage',
        'uploads',
        'public/uploads',
        'vendor',
    ];

    public static function normalize(string $path): string
    {
        if (
            $path === ''
            || str_contains($path, "\0")
            || str_contains($path, '\\')
            || str_starts_with($path, '/')
            || preg_match('/^[A-Za-z]:/', $path) === 1
            || preg_match('//u', $path) !== 1
        ) {
            throw new RuntimeException('Опасный путь в архиве: ' . $path);
        }

        $segments = explode('/', $path);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || preg_match('/[\x00-\x1F\x7F]/', $segment) === 1) {
                throw new RuntimeException('Опасный путь в архиве: ' . $path);
            }
        }

        $normalized = implode('/', $segments);
        $folded = strtolower($normalized);
        foreach (self::BLOCKED_PATHS as $blocked) {
            if ($folded === $blocked || str_starts_with($folded, $blocked . '/')) {
                throw new RuntimeException('Обновлению запрещено изменять ' . $path);
            }
        }
        return $normalized;
    }

    public static function isContained(string $root, string $candidate): bool
    {
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $candidate = str_replace('\\', '/', $candidate);
        return $candidate === $root || str_starts_with($candidate, $root . '/');
    }
}
