<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Core;

use RuntimeException;

final class Crypto
{
    public static function encrypt(?string $plain): ?string
    {
        if ($plain === null || $plain === '') {
            return null;
        }
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            throw new RuntimeException('Не удалось зашифровать значение');
        }
        return 'v1:' . base64_encode($iv . $tag . $cipher);
    }

    public static function decrypt(?string $encoded): ?string
    {
        if ($encoded === null || $encoded === '') {
            return null;
        }
        if (!str_starts_with($encoded, 'v1:')) {
            throw new RuntimeException('Неизвестный формат зашифрованного значения');
        }
        $payload = base64_decode(substr($encoded, 3), true);
        if ($payload === false || strlen($payload) < 29) {
            throw new RuntimeException('Повреждено зашифрованное значение');
        }
        $iv = substr($payload, 0, 12);
        $tag = substr($payload, 12, 16);
        $cipher = substr($payload, 28);
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($plain === false) {
            throw new RuntimeException('Не удалось расшифровать значение. Проверьте APP_KEY.');
        }
        return $plain;
    }

    private static function key(): string
    {
        $configured = (string) Config::get('app.key');
        if ($configured === '') {
            throw new RuntimeException('APP_KEY не задан');
        }
        if (str_starts_with($configured, 'base64:')) {
            $decoded = base64_decode(substr($configured, 7), true);
            if ($decoded !== false && strlen($decoded) >= 32) {
                return substr($decoded, 0, 32);
            }
        }
        return hash('sha256', $configured, true);
    }
}
