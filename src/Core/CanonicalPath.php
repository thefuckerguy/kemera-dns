<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Core;

use InvalidArgumentException;

final class CanonicalPath
{
    public static function fromRequestUri(string $uri): string
    {
        if ($uri === '' || $uri[0] !== '/' || str_starts_with($uri, '//')) {
            throw new InvalidArgumentException('Поддерживается только origin-form request target.');
        }
        $path = parse_url($uri, PHP_URL_PATH);
        if ($path === false) {
            throw new InvalidArgumentException('Некорректный URL запроса.');
        }

        return self::fromRawPath($path === null || $path === '' ? '/' : $path);
    }

    public static function fromRawPath(string $path): string
    {
        if ($path === '' || $path[0] !== '/') {
            throw new InvalidArgumentException('Путь запроса должен быть абсолютным.');
        }
        if (preg_match('/%(?![0-9A-Fa-f]{2})/', $path) === 1) {
            throw new InvalidArgumentException('Некорректное percent-encoding в пути запроса.');
        }

        $decoded = rawurldecode($path);
        if (
            preg_match('/%[0-9A-Fa-f]{2}/', $decoded) === 1
            || preg_match('/[\x00-\x1F\x7F]/', $decoded) === 1
            || str_contains($decoded, '\\')
            || str_contains($decoded, '//')
        ) {
            throw new InvalidArgumentException('Неоднозначный путь запроса.');
        }

        foreach (explode('/', $decoded) as $segment) {
            if ($segment === '.' || $segment === '..') {
                throw new InvalidArgumentException('Dot-segments запрещены в пути запроса.');
            }
        }

        return $decoded === '/' ? '/' : rtrim($decoded, '/');
    }
}
