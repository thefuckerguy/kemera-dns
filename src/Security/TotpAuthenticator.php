<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Security;

use RuntimeException;

final class TotpAuthenticator
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function generateSecret(int $bytes = 20): string
    {
        return self::base32Encode(random_bytes(max(20, $bytes)));
    }

    public function code(string $secret, int $timestamp): string
    {
        $counter = intdiv(max(0, $timestamp), 30);
        $high = intdiv($counter, 4294967296);
        $low = $counter % 4294967296;
        $digest = hash_hmac('sha1', pack('N2', $high, $low), self::base32Decode($secret), true);
        $offset = ord($digest[19]) & 0x0f;
        $binary = ((ord($digest[$offset]) & 0x7f) << 24)
            | ((ord($digest[$offset + 1]) & 0xff) << 16)
            | ((ord($digest[$offset + 2]) & 0xff) << 8)
            | (ord($digest[$offset + 3]) & 0xff);
        return str_pad((string) ($binary % 1000000), 6, '0', STR_PAD_LEFT);
    }

    public function matchingCounter(string $secret, string $code, int $timestamp, int $window = 1): ?int
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            return null;
        }
        $current = intdiv(max(0, $timestamp), 30);
        for ($offset = -max(0, $window); $offset <= max(0, $window); $offset++) {
            $counter = $current + $offset;
            if ($counter < 0) {
                continue;
            }
            if (hash_equals($this->code($secret, $counter * 30), $code)) {
                return $counter;
            }
        }
        return null;
    }

    public function provisioningUri(string $secret, string $issuer, string $account): string
    {
        $label = rawurlencode($issuer . ':' . $account);
        return 'otpauth://totp/' . $label
            . '?secret=' . rawurlencode($secret)
            . '&issuer=' . rawurlencode($issuer)
            . '&algorithm=SHA1&digits=6&period=30';
    }

    private static function base32Encode(string $bytes): string
    {
        $buffer = 0;
        $bits = 0;
        $encoded = '';
        foreach (unpack('C*', $bytes) ?: [] as $byte) {
            $buffer = ($buffer << 8) | $byte;
            $bits += 8;
            while ($bits >= 5) {
                $bits -= 5;
                $encoded .= self::ALPHABET[($buffer >> $bits) & 31];
            }
            $buffer &= (1 << $bits) - 1;
        }
        if ($bits > 0) {
            $encoded .= self::ALPHABET[($buffer << (5 - $bits)) & 31];
        }
        return $encoded;
    }

    private static function base32Decode(string $encoded): string
    {
        $encoded = strtoupper(preg_replace('/[\s=-]+/', '', $encoded) ?? '');
        if ($encoded === '') {
            throw new RuntimeException('TOTP secret отсутствует.');
        }
        $buffer = 0;
        $bits = 0;
        $decoded = '';
        foreach (str_split($encoded) as $character) {
            $value = strpos(self::ALPHABET, $character);
            if ($value === false) {
                throw new RuntimeException('TOTP secret повреждён.');
            }
            $buffer = ($buffer << 5) | $value;
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $decoded .= chr(($buffer >> $bits) & 0xff);
                $buffer &= (1 << $bits) - 1;
            }
        }
        return $decoded;
    }
}
