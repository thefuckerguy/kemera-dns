<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Tests\Support;

use RuntimeException;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;

final class ProbeDatabase
{
    /** @return array<string,mixed> */
    public static function configure(string $locator): array
    {
        if ($locator !== '-') {
            $config = ['connection' => 'sqlite', 'path' => $locator];
        } else {
            $config = [
                'connection' => 'mysql',
                'host' => self::env('TEST_MYSQL_HOST'),
                'port' => (int) (self::env('TEST_MYSQL_PORT') !== '' ? self::env('TEST_MYSQL_PORT') : '3306'),
                'database' => self::env('TEST_MYSQL_DATABASE'),
                'username' => self::env('TEST_MYSQL_USERNAME'),
                'password' => self::env('TEST_MYSQL_PASSWORD'),
            ];
            foreach (['host', 'database', 'username'] as $required) {
                if ((string) $config[$required] === '') {
                    throw new RuntimeException('MySQL probe is missing TEST_MYSQL_' . strtoupper($required) . '.');
                }
            }
        }
        Database::configure($config);
        Config::set('database', $config);
        return $config;
    }

    private static function env(string $name): string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
        return $value === false ? '' : trim((string) $value);
    }
}
