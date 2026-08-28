<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Core;

use Throwable;
use Vpn\Cabinet\Operations\CorrelationContext;

final class Logger
{
    public static function info(string $message, array $context = []): void
    {
        self::write('INFO', $message, $context);
    }

    public static function warning(string $message, array $context = []): void
    {
        self::write('WARNING', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::write('ERROR', $message, $context);
    }

    private static function write(string $level, string $message, array $context): void
    {
        try {
            $path = (string) Config::get('observability.log_path', BASE_PATH . '/storage/logs/app.log');
            if ($path === '' || is_link($path)) {
                return;
            }
            $directory = dirname($path);
            if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
                return;
            }
            $record = [
                'timestamp' => date('c'),
                'level' => $level,
                'event' => self::sanitizeString($message, 500),
                'correlation_id' => CorrelationContext::ensure(),
                'context' => self::sanitizeValue($context, 0),
            ];
            $encoded = json_encode(
                $record,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
            ) . "\n";
            $maxEntryBytes = max(1024, min(65536, (int) Config::get('observability.log_max_entry_bytes', 16384)));
            if (strlen($encoded) > $maxEntryBytes) {
                $record['context'] = ['truncated' => true];
                $encoded = json_encode(
                    $record,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
                ) . "\n";
            }
            self::appendBounded($path, $encoded);
        } catch (Throwable) {
            // Telemetry must never break the request, cron or worker path.
        }
    }

    private static function appendBounded(string $path, string $line): void
    {
        $lock = fopen($path . '.rotate.lock', 'c');
        if ($lock === false) {
            return;
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                return;
            }
            if (is_link($path)) {
                return;
            }
            $maxFileBytes = max(65536, min(1073741824, (int) Config::get('observability.log_max_file_bytes', 10485760)));
            $maxFiles = max(1, min(20, (int) Config::get('observability.log_max_files', 5)));
            $maxRotatedFiles = $maxFiles - 1;
            $diskBudget = max($maxFileBytes, min(4294967296, (int) Config::get('observability.log_disk_budget_bytes', 52428800)));
            $reserve = max(0, (int) Config::get('observability.disk_reserve_bytes', 1073741824));
            clearstatcache(true, $path);
            $currentSize = is_file($path) ? max(0, (int) filesize($path)) : 0;
            if ($currentSize > 0 && $currentSize + strlen($line) > $maxFileBytes) {
                self::rotate($path, $maxRotatedFiles);
            }
            self::pruneToBudget($path, $maxRotatedFiles, $diskBudget, strlen($line));
            $used = self::logBytes($path, $maxRotatedFiles);
            $free = disk_free_space(dirname($path));
            if ($used + strlen($line) > $diskBudget || ($free !== false && (int) $free < $reserve)) {
                return;
            }
            $handle = fopen($path, 'ab');
            if ($handle === false) {
                return;
            }
            try {
                $written = 0;
                $lineBytes = strlen($line);
                while ($written < $lineBytes) {
                    $count = fwrite($handle, substr($line, $written));
                    if ($count === false || $count === 0) {
                        return;
                    }
                    $written += $count;
                }
                fflush($handle);
            } finally {
                fclose($handle);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function rotate(string $path, int $maxRotatedFiles): void
    {
        if ($maxRotatedFiles === 0) {
            if (is_file($path) && !is_link($path)) {
                unlink($path);
            }
            return;
        }

        $oldest = $path . '.' . $maxRotatedFiles;
        if (is_file($oldest) && !is_link($oldest)) {
            unlink($oldest);
        }
        for ($index = $maxRotatedFiles - 1; $index >= 1; $index--) {
            $source = $path . '.' . $index;
            if (is_file($source) && !is_link($source)) {
                rename($source, $path . '.' . ($index + 1));
            }
        }
        if (is_file($path) && !is_link($path)) {
            rename($path, $path . '.1');
        }
    }

    private static function pruneToBudget(string $path, int $maxRotatedFiles, int $budget, int $incomingBytes): void
    {
        for ($index = $maxRotatedFiles; $index >= 1 && self::logBytes($path, $maxRotatedFiles) + $incomingBytes > $budget; $index--) {
            $candidate = $path . '.' . $index;
            if (is_file($candidate) && !is_link($candidate)) {
                unlink($candidate);
            }
        }
    }

    private static function logBytes(string $path, int $maxRotatedFiles): int
    {
        clearstatcache();
        $bytes = is_file($path) ? max(0, (int) filesize($path)) : 0;
        for ($index = 1; $index <= $maxRotatedFiles; $index++) {
            $candidate = $path . '.' . $index;
            if (is_file($candidate)) {
                $bytes += max(0, (int) filesize($candidate));
            }
        }
        return $bytes;
    }

    private static function sanitizeValue(mixed $value, int $depth): mixed
    {
        if ($depth >= 4) {
            return '[truncated]';
        }
        if (is_array($value)) {
            $sanitized = [];
            $count = 0;
            foreach ($value as $key => $item) {
                if ($count++ >= 64) {
                    $sanitized['_truncated'] = true;
                    break;
                }
                $key = mb_substr((string) $key, 0, 120);
                if (self::sensitiveKey($key)) {
                    $sanitized[$key] = '[redacted]';
                } else {
                    $sanitized[$key] = self::sanitizeValue($item, $depth + 1);
                }
            }
            return $sanitized;
        }
        if (is_string($value)) {
            return self::sanitizeString($value, 2000);
        }
        if (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
            return $value;
        }
        return '[' . get_debug_type($value) . ']';
    }

    private static function sensitiveKey(string $key): bool
    {
        return preg_match(
            '/(?:password|passphrase|secret|token|app[_-]?key|api[_-]?key|credential|authorization|cookie|signature|hwid|fingerprint|raw[_-]?links?|subscription[_-]?url|payment[_-]?url|provider[_-]?payload|email|phone|first[_-]?name|last[_-]?name|username|telegram[_-]?id|chat[_-]?id|ip[_-]?address|trace)/i',
            $key,
        ) === 1;
    }

    private static function sanitizeString(string $value, int $maxLength): string
    {
        $value = preg_replace('/\bBearer\s+[^\s,;]+/i', 'Bearer [redacted]', $value) ?? $value;
        $value = preg_replace('#\b(?:vless|vmess|trojan|ss|hysteria2?|tuic|wireguard)://[^\s]+#i', '[redacted-vpn-uri]', $value) ?? $value;
        $value = preg_replace('#/s/[A-Za-z0-9_-]{16,}(?:/view)?#', '/s/[redacted]', $value) ?? $value;
        $value = preg_replace('/\b[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}\b/i', '[redacted-email]', $value) ?? $value;
        $value = preg_replace('/\b(token|secret|password|passphrase|hwid|app[_-]?key|api[_-]?key)=([^\s&;,]+)/i', '$1=[redacted]', $value) ?? $value;
        return mb_substr($value, 0, $maxLength);
    }
}
