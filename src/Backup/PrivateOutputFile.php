<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Backup;

use RuntimeException;
use Throwable;

final class PrivateOutputFile
{
    /** @param null|callable(int):void $afterChunk */
    public static function write(string $path, string $bytes, ?callable $afterChunk = null): void
    {
        if ($path === '' || is_link($path) || file_exists($path)) {
            throw new RuntimeException('Output path уже существует или является symlink.');
        }
        $parent = dirname($path);
        if (!is_dir($parent) || is_link($parent)) {
            throw new RuntimeException('Output directory отсутствует или является symlink.');
        }

        $previousUmask = umask(0077);
        try {
            $handle = fopen($path, 'x+b');
        } finally {
            umask($previousUmask);
        }
        if ($handle === false) {
            throw new RuntimeException('Не удалось эксклюзивно создать output file.');
        }
        $owned = true;
        try {
            if (!chmod($path, 0600)) {
                throw new RuntimeException('Не удалось установить mode 0600 для output file.');
            }
            $offset = 0;
            $length = strlen($bytes);
            while ($offset < $length) {
                $chunk = substr($bytes, $offset, 1024 * 1024);
                $written = fwrite($handle, $chunk);
                if ($written === false || $written === 0) {
                    throw new RuntimeException('Не удалось полностью записать decrypted output.');
                }
                $offset += $written;
                if ($afterChunk !== null) {
                    $afterChunk($offset);
                }
            }
            if (!fflush($handle)) {
                throw new RuntimeException('Не удалось flush decrypted output.');
            }
            if (function_exists('fsync') && !fsync($handle)) {
                throw new RuntimeException('Не удалось fsync decrypted output.');
            }
            clearstatcache(true, $path);
            $permissions = fileperms($path);
            if ($permissions === false || (($permissions & 0077) !== 0)) {
                throw new RuntimeException('Decrypted output доступен посторонним пользователям.');
            }
            $owned = false;
        } catch (Throwable $exception) {
            throw $exception;
        } finally {
            fclose($handle);
            if ($owned && is_file($path) && !is_link($path)) {
                @unlink($path);
            }
        }
    }
}
