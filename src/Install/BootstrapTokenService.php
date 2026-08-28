<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Install;

use Closure;
use RuntimeException;
use Throwable;

final class BootstrapTokenService
{
    private const RECORD_VERSION = 1;

    private readonly Closure $clock;

    public function __construct(
        private readonly string $recordPath = BASE_PATH . '/storage/install-bootstrap.json',
        ?callable $clock = null,
    ) {
        $this->clock = $clock === null
            ? static fn (): int => time()
            : Closure::fromCallable($clock);
    }

    public function issue(int $ttlSeconds = 900): string
    {
        if ($ttlSeconds < 60 || $ttlSeconds > 3600) {
            throw new RuntimeException('Срок действия bootstrap token должен быть от 60 до 3600 секунд.');
        }

        $this->ensureStorageDirectory();
        $this->rejectSymlink();
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = ($this->clock)();
        $previousUmask = umask(0077);
        try {
            $handle = fopen($this->recordPath, 'c+b');
        } finally {
            umask($previousUmask);
        }
        if ($handle === false) {
            throw new RuntimeException('Не удалось создать хранилище bootstrap token.');
        }

        $locked = false;
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Bootstrap token сейчас используется. Повторите позже.');
            }
            $locked = true;
            $this->assertRegularFile($handle);
            if (!chmod($this->recordPath, 0600)) {
                throw new RuntimeException('Не удалось ограничить права bootstrap token.');
            }
            $this->writeRecord($handle, [
                'version' => self::RECORD_VERSION,
                'status' => 'active',
                'token_hash' => hash('sha256', $token),
                'created_at' => $now,
                'expires_at' => $now + $ttlSeconds,
            ]);
        } finally {
            if ($locked) {
                flock($handle, LOCK_UN);
            }
            fclose($handle);
        }

        clearstatcache(true, $this->recordPath);
        if (((int) fileperms($this->recordPath) & 0077) !== 0) {
            throw new RuntimeException('Bootstrap token должен быть доступен только владельцу файла.');
        }

        return $token;
    }

    public function consume(string $token, callable $operation): mixed
    {
        $token = trim($token);
        if ($token === '') {
            throw new InvalidBootstrapToken('Bootstrap authorization denied.');
        }

        $this->rejectSymlink();
        $handle = @fopen($this->recordPath, 'r+b');
        if ($handle === false) {
            throw new InvalidBootstrapToken('Bootstrap authorization denied.');
        }

        $locked = false;
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                throw new InvalidBootstrapToken('Bootstrap authorization denied.');
            }
            $locked = true;
            $this->assertRegularFile($handle);
            $record = $this->readRecord($handle);
            $expectedHash = (string) ($record['token_hash'] ?? '');
            $valid = ($record['version'] ?? null) === self::RECORD_VERSION
                && ($record['status'] ?? '') === 'active'
                && (int) ($record['expires_at'] ?? 0) >= ($this->clock)()
                && $expectedHash !== ''
                && hash_equals($expectedHash, hash('sha256', $token));
            if (!$valid) {
                throw new InvalidBootstrapToken('Bootstrap authorization denied.');
            }

            $record['status'] = 'consuming';
            $record['consuming_at'] = ($this->clock)();
            $this->writeRecord($handle, $record);

            try {
                $result = $operation();
            } catch (Throwable $exception) {
                $record['status'] = 'active';
                unset($record['consuming_at']);
                $this->writeRecord($handle, $record);
                throw $exception;
            }

            $record['status'] = 'consumed';
            $record['consumed_at'] = ($this->clock)();
            unset($record['token_hash'], $record['consuming_at']);
            $this->writeRecord($handle, $record);
            return $result;
        } finally {
            if ($locked) {
                flock($handle, LOCK_UN);
            }
            fclose($handle);
        }
    }

    private function ensureStorageDirectory(): void
    {
        $directory = dirname($this->recordPath);
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('Не удалось создать каталог для bootstrap token.');
        }
        if (!is_writable($directory)) {
            throw new RuntimeException('Каталог bootstrap token недоступен для записи.');
        }
    }

    private function rejectSymlink(): void
    {
        if (is_link($this->recordPath)) {
            throw new RuntimeException('Хранилище bootstrap token не должно быть символической ссылкой.');
        }
    }

    /** @param resource $handle */
    private function assertRegularFile($handle): void
    {
        $stat = fstat($handle);
        if (!is_array($stat) || (((int) ($stat['mode'] ?? 0)) & 0170000) !== 0100000) {
            throw new RuntimeException('Некорректное хранилище bootstrap token.');
        }
    }

    /** @param resource $handle @return array<string,mixed> */
    private function readRecord($handle): array
    {
        $stat = fstat($handle);
        if (!is_array($stat) || (int) ($stat['size'] ?? 0) > 4096) {
            throw new InvalidBootstrapToken('Bootstrap authorization denied.');
        }
        rewind($handle);
        $contents = stream_get_contents($handle);
        if (!is_string($contents) || strlen($contents) > 4096) {
            throw new InvalidBootstrapToken('Bootstrap authorization denied.');
        }
        $record = json_decode($contents, true);
        if (!is_array($record)) {
            throw new InvalidBootstrapToken('Bootstrap authorization denied.');
        }
        return $record;
    }

    /** @param resource $handle @param array<string,mixed> $record */
    private function writeRecord($handle, array $record): void
    {
        $payload = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        if (!rewind($handle) || !ftruncate($handle, 0)) {
            throw new RuntimeException('Не удалось обновить состояние bootstrap token.');
        }
        $written = 0;
        $length = strlen($payload);
        while ($written < $length) {
            $chunk = fwrite($handle, substr($payload, $written));
            if ($chunk === false || $chunk === 0) {
                throw new RuntimeException('Не удалось обновить состояние bootstrap token.');
            }
            $written += $chunk;
        }
        if (!fflush($handle)) {
            throw new RuntimeException('Не удалось сохранить состояние bootstrap token.');
        }
        if (function_exists('fsync') && !fsync($handle)) {
            throw new RuntimeException('Не удалось синхронизировать состояние bootstrap token.');
        }
    }
}
