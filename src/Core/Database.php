<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Core;

use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class Database
{
    private static array $config = [];
    private static ?PDO $pdo = null;

    public static function configure(array $config): void
    {
        self::$config = $config;
    }

    public static function connection(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }
        if (self::isSqlite()) {
            $path = (string) (self::$config['path'] ?? BASE_PATH . '/storage/database.sqlite');
            $directory = dirname($path);
            if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
                throw new RuntimeException('Не удалось создать каталог SQLite');
            }
            self::$pdo = new PDO('sqlite:' . $path, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            self::$pdo->exec('PRAGMA foreign_keys = ON');
            self::$pdo->exec('PRAGMA journal_mode = WAL');
            self::$pdo->exec('PRAGMA busy_timeout = 5000');
            return self::$pdo;
        }

        foreach (['host', 'port', 'database', 'username'] as $required) {
            if ((string) (self::$config[$required] ?? '') === '') {
                throw new RuntimeException('Не заполнено подключение к базе данных: ' . $required);
            }
        }
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            self::$config['host'],
            self::$config['port'],
            self::$config['database']
        );
        self::$pdo = new PDO($dsn, (string) self::$config['username'], (string) (self::$config['password'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            // MySQL 8.4 exposes INFORMATION_SCHEMA labels in upper case even
            // when the selected identifiers are lower case. Application and
            // migration code use canonical lower-case metadata keys.
            PDO::ATTR_CASE => PDO::CASE_LOWER,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        return self::$pdo;
    }

    public static function transaction(callable $callback): mixed
    {
        $pdo = self::connection();
        if (self::isSqlite()) {
            $pdo->exec('BEGIN IMMEDIATE');
        } else {
            $pdo->beginTransaction();
        }
        try {
            $result = $callback($pdo);
            if (self::isSqlite()) {
                $pdo->exec('COMMIT');
            } else {
                $pdo->commit();
            }
            return $result;
        } catch (Throwable $exception) {
            if (self::isSqlite()) {
                try {
                    $pdo->exec('ROLLBACK');
                } catch (Throwable) {
                    // Транзакция могла завершиться до возникновения ошибки.
                }
            } elseif ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Retries only a caller-declared, database-only transaction boundary.
     * Callers must keep provider, filesystem and messaging effects outside the
     * callback because InnoDB may roll the whole transaction back on deadlock.
     */
    public static function retryingTransaction(callable $callback, int $maxRetries = 3): mixed
    {
        $maxRetries = max(0, min(10, $maxRetries));
        for ($attempt = 0; ; $attempt++) {
            try {
                return self::transaction($callback);
            } catch (PDOException $exception) {
                if (self::isSqlite() || $attempt >= $maxRetries || !self::isRetryableMysqlConcurrencyError($exception)) {
                    throw $exception;
                }
                usleep(20000 * ($attempt + 1));
            }
        }
    }

    public static function isRetryableMysqlConcurrencyError(PDOException $exception): bool
    {
        $sqlState = strtoupper((string) $exception->getCode());
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);
        return $sqlState === '40001' || in_array($driverCode, [1205, 1213], true);
    }

    public static function isSqlite(): bool
    {
        return strtolower((string) (self::$config['connection'] ?? 'sqlite')) === 'sqlite';
    }

    public static function forUpdate(string $sql): string
    {
        return self::isSqlite() ? $sql : $sql . ' FOR UPDATE';
    }

    public static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    public static function after(string $modify): string
    {
        return (new \DateTimeImmutable())->modify($modify)->format('Y-m-d H:i:s');
    }
}
