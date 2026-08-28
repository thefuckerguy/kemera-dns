<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Tests\Support;

use PDO;
use RuntimeException;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Tests\Framework\SkipTest;
use Vpn\Cabinet\Tests\Framework\TestContext;

final class TestDatabase
{
    public static function sqlite(TestContext $context): PDO
    {
        return self::sqliteFromSchema($context, BASE_PATH . '/database/schema.sqlite.sql');
    }

    public static function sqliteFromSchema(TestContext $context, string $schemaPath, ?string $seedPath = null): PDO
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            throw new SkipTest('Required database driver is missing: pdo_sqlite');
        }
        self::resetConnection();
        $path = $context->tempDir('vpn-sqlite') . '/test.sqlite';
        Database::configure(['connection' => 'sqlite', 'path' => $path]);
        Config::set('database', ['connection' => 'sqlite', 'path' => $path]);
        $pdo = Database::connection();
        $schema = file_get_contents($schemaPath);
        if (!is_string($schema) || trim($schema) === '') {
            throw new RuntimeException('SQLite test schema is unavailable: ' . $schemaPath);
        }
        $pdo->exec($schema);
        if ($seedPath !== null) {
            $seed = file_get_contents($seedPath);
            if (!is_string($seed)) {
                throw new RuntimeException('SQLite test seed is unavailable: ' . $seedPath);
            }
            $pdo->exec($seed);
        }
        return $pdo;
    }

    public static function mysql(
        TestContext $context,
        ?string $schemaPath = null,
        ?string $seedPath = null,
    ): PDO
    {
        if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException('Mandatory database driver is missing: pdo_mysql');
        }
        $host = self::env('TEST_MYSQL_HOST');
        $databasePrefix = self::env('TEST_MYSQL_DATABASE');
        $username = self::env('TEST_MYSQL_USERNAME');
        $adminUsername = self::env('TEST_MYSQL_ADMIN_USERNAME');
        if ($host === '' || $databasePrefix === '' || $username === '' || $adminUsername === '') {
            throw new RuntimeException(
                'TEST_MYSQL_HOST, TEST_MYSQL_DATABASE, TEST_MYSQL_USERNAME and TEST_MYSQL_ADMIN_USERNAME are mandatory.'
            );
        }
        if (preg_match('/^[A-Za-z0-9_]+$/D', $databasePrefix) !== 1) {
            throw new RuntimeException('TEST_MYSQL_DATABASE must contain only ASCII letters, digits and underscores.');
        }
        $port = (int) (self::env('TEST_MYSQL_PORT') !== '' ? self::env('TEST_MYSQL_PORT') : '3306');
        $admin = new PDO(
            sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $host, $port),
            $adminUsername,
            self::env('TEST_MYSQL_ADMIN_PASSWORD'),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_CASE => PDO::CASE_LOWER,
                PDO::ATTR_EMULATE_PREPARES => false,
            ],
        );
        $suffix = '_t_' . bin2hex(random_bytes(6));
        $database = substr($databasePrefix, 0, 64 - strlen($suffix)) . $suffix;
        $identifier = self::mysqlIdentifier($database);
        $admin->exec('CREATE DATABASE ' . $identifier . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        if ($username !== $adminUsername) {
            $admin->exec(
                'GRANT ALL PRIVILEGES ON ' . $identifier . '.* TO '
                . $admin->quote($username) . "@'%'"
            );
        }

        $previousDatabase = getenv('TEST_MYSQL_DATABASE');
        self::setEnv('TEST_MYSQL_DATABASE', $database);
        $context->onCleanup(static function () use ($admin, $identifier, $previousDatabase): void {
            self::resetConnection();
            $admin->exec('DROP DATABASE IF EXISTS ' . $identifier);
            self::setEnv('TEST_MYSQL_DATABASE', $previousDatabase === false ? null : (string) $previousDatabase);
        });

        self::resetConnection();
        $config = [
            'connection' => 'mysql',
            'host' => $host,
            'port' => $port,
            'database' => $database,
            'username' => $username,
            'password' => self::env('TEST_MYSQL_PASSWORD'),
        ];
        Database::configure($config);
        Config::set('database', $config);
        $pdo = Database::connection();
        $expectedFamily = strtolower(self::env('TEST_MYSQL_EXPECTED_FAMILY'));
        $expectedVersion = self::env('TEST_MYSQL_EXPECTED_VERSION');
        if (!in_array($expectedFamily, ['mysql', 'mariadb'], true) || $expectedVersion === '') {
            throw new RuntimeException(
                'TEST_MYSQL_EXPECTED_FAMILY=mysql|mariadb and TEST_MYSQL_EXPECTED_VERSION are mandatory.'
            );
        }
        $actualVersion = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
        $isMariaDb = str_contains(strtolower($actualVersion), 'mariadb');
        if (($expectedFamily === 'mariadb') !== $isMariaDb || !str_starts_with($actualVersion, $expectedVersion)) {
            throw new RuntimeException(
                'Unexpected test database runtime: expected ' . $expectedFamily . ' ' . $expectedVersion
                . ', got ' . $actualVersion . '.'
            );
        }
        $schemaPath ??= BASE_PATH . '/database/schema.sql';
        $schema = file_get_contents($schemaPath);
        if (!is_string($schema) || trim($schema) === '') {
            throw new RuntimeException('MySQL test schema is unavailable: ' . $schemaPath);
        }
        $pdo->exec($schema);
        if ($seedPath !== null) {
            $seed = file_get_contents($seedPath);
            if (!is_string($seed)) {
                throw new RuntimeException('MySQL test seed is unavailable: ' . $seedPath);
            }
            $pdo->exec($seed);
        }
        return $pdo;
    }

    public static function applyCurrentMigrations(PDO $pdo): void
    {
        self::applyMigrations($pdo);
    }

    public static function mysqlTransactionIsolation(PDO $pdo): string
    {
        try {
            return strtoupper((string) $pdo->query('SELECT @@transaction_isolation')->fetchColumn());
        } catch (\PDOException) {
            return strtoupper((string) $pdo->query('SELECT @@tx_isolation')->fetchColumn());
        }
    }

    public static function applyMigrations(
        PDO $pdo,
        ?string $minimumBasename = null,
        ?string $maximumBasename = null,
    ): void {
        $service = new \Vpn\Cabinet\Update\UpdateService();
        $method = new \ReflectionMethod($service, 'prepareMigrationSql');
        $migrations = glob(BASE_PATH . '/database/migrations/*.sql') ?: [];
        usort($migrations, static fn (string $left, string $right): int => version_compare(basename($left), basename($right)));
        foreach ($migrations as $migration) {
            $basename = basename($migration);
            if ($minimumBasename !== null && version_compare($basename, $minimumBasename, '<')) {
                continue;
            }
            if ($maximumBasename !== null && version_compare($basename, $maximumBasename, '>')) {
                continue;
            }
            $sql = (string) file_get_contents($migration);
            $prepared = (string) $method->invoke($service, $sql);
            if (trim($prepared) !== '') {
                $pdo->exec($prepared);
            }
        }
    }

    private static function env(string $name): string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
        return $value === false ? '' : trim((string) $value);
    }

    private static function setEnv(string $name, ?string $value): void
    {
        if ($value === null) {
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);
            return;
        }
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
        putenv($name . '=' . $value);
    }

    private static function mysqlIdentifier(string $identifier): string
    {
        if (preg_match('/^[A-Za-z0-9_]+$/D', $identifier) !== 1) {
            throw new RuntimeException('Unsafe MySQL test database identifier.');
        }
        return '`' . $identifier . '`';
    }

    private static function resetConnection(): void
    {
        $property = new \ReflectionProperty(Database::class, 'pdo');
        $property->setValue(null, null);
    }
}
