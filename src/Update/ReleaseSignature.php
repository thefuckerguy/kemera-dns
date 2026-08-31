<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Update;

use DateTimeImmutable;
use RuntimeException;

final class ReleaseSignature
{
    public const DOMAIN = 'vpn-cabinet-release-v2';
    public const TRUST_LEVELS = ['test', 'rc', 'production'];

    public static function message(array $release): string
    {
        return CanonicalJson::encode([
            'archive_sha256' => (string) ($release['archive_sha256'] ?? ''),
            'app_version' => (string) ($release['app_version'] ?? ''),
            'build' => $release['build'] ?? null,
            'domain' => self::DOMAIN,
            'issued_at' => (string) ($release['issued_at'] ?? ''),
            'key_id' => (string) ($release['key_id'] ?? ''),
            'legacy_source_release_sha256' => (string) ($release['legacy_source_release_sha256'] ?? ''),
            'manifest' => $release['manifest'] ?? null,
            'manifest_digest' => (string) ($release['manifest_digest'] ?? ''),
            'mandatory_gate_evidence_sha256' => (string) ($release['mandatory_gate_evidence_sha256'] ?? ''),
            'migration_manifest' => $release['migration_manifest'] ?? null,
            'payload_sha256' => (string) ($release['payload_sha256'] ?? ''),
            'schema_version' => (string) ($release['schema_version'] ?? ''),
            'signing_key_fingerprint' => (string) ($release['signing_key_fingerprint'] ?? ''),
            'source_manifest_digest' => (string) ($release['source_manifest_digest'] ?? ''),
            'tag' => (string) ($release['tag'] ?? ''),
            'trust_level' => (string) ($release['trust_level'] ?? ''),
        ]);
    }

    /** @return array{key_id:string,trust_level:string,fingerprint:string,public_key:string} */
    public static function verify(
        array $release,
        string $signatureBase64,
        string $keyringPath,
        int $clockSkewSeconds = 300,
        string $expectedTrustLevel = 'production',
    ): array
    {
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            throw new RuntimeException('Для проверки обновлений требуется PHP ext-sodium');
        }
        $keyring = self::loadKeyring($keyringPath);
        $keyId = (string) ($release['key_id'] ?? '');
        $releaseTrustLevel = self::trustLevel((string) ($release['trust_level'] ?? ''), 'release');
        $expectedTrustLevel = self::trustLevel($expectedTrustLevel, 'configured');
        if (!hash_equals($expectedTrustLevel, $releaseTrustLevel)) {
            throw new RuntimeException(
                'Класс доверия подписи ' . $releaseTrustLevel . ' не разрешен в окружении ' . $expectedTrustLevel
            );
        }
        $issuedAt = self::date((string) ($release['issued_at'] ?? ''), 'issued_at');
        if ($issuedAt->getTimestamp() > time() + max(0, $clockSkewSeconds)) {
            throw new RuntimeException('Дата подписи обновления находится в будущем');
        }

        $selected = null;
        foreach ((array) ($keyring['keys'] ?? []) as $key) {
            if (is_array($key) && hash_equals((string) ($key['key_id'] ?? ''), $keyId)) {
                $selected = $key;
                break;
            }
        }
        if ($selected === null || $keyId === '') {
            throw new RuntimeException('Неизвестный key ID подписи обновления');
        }
        $keyTrustLevel = self::trustLevel((string) ($selected['trust_level'] ?? ''), 'keyring');
        if (!hash_equals($releaseTrustLevel, $keyTrustLevel)) {
            throw new RuntimeException('Класс доверия keyring не совпадает с signed release');
        }
        if (!empty($selected['revoked_at'])) {
            throw new RuntimeException('Ключ подписи обновления отозван: ' . $keyId);
        }
        if (!empty($selected['active_from']) && $issuedAt < self::date((string) $selected['active_from'], 'active_from')) {
            throw new RuntimeException('Ключ подписи еще не действовал на дату релиза');
        }
        if (!empty($selected['retired_at'])) {
            $retiredAt = self::date((string) $selected['retired_at'], 'retired_at');
            if ($issuedAt >= $retiredAt || time() >= $retiredAt->getTimestamp() + max(0, $clockSkewSeconds)) {
                throw new RuntimeException('Ключ подписи выведен из окна ротации');
            }
        }

        $publicKey = self::decodeKey((string) ($selected['public_key'] ?? ''), SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES, 'публичный');
        $fingerprint = self::fingerprint($publicKey);
        $declaredFingerprint = (string) ($release['signing_key_fingerprint'] ?? '');
        if ($declaredFingerprint === '' || !hash_equals($fingerprint, $declaredFingerprint)) {
            throw new RuntimeException('Fingerprint production signing key не совпадает с trusted keyring');
        }
        $signature = base64_decode(trim($signatureBase64), true);
        if ($signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new UpdateValidationException(
                UpdateValidationException::SIGNATURE_INVALID,
                'Некорректный формат Ed25519 подписи',
            );
        }
        if (!sodium_crypto_sign_verify_detached($signature, self::message($release), $publicKey)) {
            throw new UpdateValidationException(
                UpdateValidationException::SIGNATURE_INVALID,
                'Ed25519 подпись обновления недействительна',
            );
        }
        return [
            'key_id' => $keyId,
            'trust_level' => $keyTrustLevel,
            'fingerprint' => $fingerprint,
            'public_key' => 'base64:' . base64_encode($publicKey),
        ];
    }

    public static function sign(array $release, string $privateKeyFile): string
    {
        if (!function_exists('sodium_crypto_sign_detached')) {
            throw new RuntimeException('Для подписи обновлений требуется PHP ext-sodium');
        }
        if (is_link($privateKeyFile) || !is_file($privateKeyFile)) {
            throw new RuntimeException('Signing key должен быть обычным файлом, не symlink');
        }
        clearstatcache(true, $privateKeyFile);
        if ((((int) fileperms($privateKeyFile)) & 0077) !== 0) {
            throw new RuntimeException('Signing key должен иметь права 0600');
        }
        $raw = file_get_contents($privateKeyFile);
        if ($raw === false) {
            throw new RuntimeException('Не удалось прочитать signing key');
        }
        $decoded = self::decodeTextKey($raw);
        if (strlen($decoded) === SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            $decoded = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($decoded));
        }
        if (strlen($decoded) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new RuntimeException('Signing key должен содержать Ed25519 seed (32 bytes) или secret key (64 bytes)');
        }
        try {
            return base64_encode(sodium_crypto_sign_detached(self::message($release), $decoded));
        } finally {
            sodium_memzero($decoded);
            sodium_memzero($raw);
        }
    }

    public static function publicKeyFromPrivateFile(string $privateKeyFile): string
    {
        $raw = file_get_contents($privateKeyFile);
        if ($raw === false) {
            throw new RuntimeException('Не удалось прочитать signing key');
        }
        $decoded = self::decodeTextKey($raw);
        if (strlen($decoded) === SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            $decoded = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($decoded));
        }
        if (strlen($decoded) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new RuntimeException('Некорректный Ed25519 signing key');
        }
        try {
            return sodium_crypto_sign_publickey_from_secretkey($decoded);
        } finally {
            sodium_memzero($decoded);
            sodium_memzero($raw);
        }
    }

    public static function fingerprint(string $publicKey): string
    {
        if (strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new RuntimeException('Некорректный Ed25519 public key для fingerprint');
        }
        return 'sha256:' . hash('sha256', $publicKey);
    }

    private static function loadKeyring(string $path): array
    {
        if ($path === '' || is_link($path) || !is_file($path)) {
            throw new RuntimeException('Внешний keyring обновлений не настроен или небезопасен');
        }
        $raw = file_get_contents($path);
        if ($raw === false || strlen($raw) > 1024 * 1024) {
            throw new RuntimeException('Не удалось безопасно прочитать keyring обновлений');
        }
        $keyring = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($keyring) || ($keyring['product'] ?? '') !== 'vpn-cabinet' || !is_array($keyring['keys'] ?? null)) {
            throw new RuntimeException('Некорректный keyring обновлений');
        }
        $seen = [];
        foreach ($keyring['keys'] as $key) {
            if (!is_array($key)) {
                throw new RuntimeException('Некорректная запись keyring обновлений');
            }
            $keyId = (string) ($key['key_id'] ?? '');
            if (preg_match('/^[A-Za-z0-9._-]{1,96}$/D', $keyId) !== 1 || isset($seen[$keyId])) {
                throw new RuntimeException('Некорректный или дублирующийся key ID в keyring');
            }
            $seen[$keyId] = true;
            self::trustLevel((string) ($key['trust_level'] ?? ''), 'keyring');
            self::decodeKey((string) ($key['public_key'] ?? ''), SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES, 'публичный');
        }
        return $keyring;
    }

    private static function trustLevel(string $value, string $label): string
    {
        $value = strtolower(trim($value));
        if (!in_array($value, self::TRUST_LEVELS, true)) {
            throw new RuntimeException('Некорректный trust level (' . $label . ')');
        }
        return $value;
    }

    private static function decodeKey(string $value, int $expectedBytes, string $label): string
    {
        $decoded = self::decodeTextKey($value);
        if (strlen($decoded) !== $expectedBytes) {
            throw new RuntimeException('Некорректный ' . $label . ' Ed25519 key');
        }
        return $decoded;
    }

    private static function decodeTextKey(string $value): string
    {
        $value = trim($value);
        if (str_starts_with($value, 'base64:')) {
            $value = substr($value, 7);
        }
        $decoded = base64_decode($value, true);
        if ($decoded === false) {
            throw new RuntimeException('Ed25519 key должен быть записан в base64');
        }
        return $decoded;
    }

    private static function date(string $value, string $field): DateTimeImmutable
    {
        try {
            $date = new DateTimeImmutable($value);
        } catch (\Throwable) {
            throw new RuntimeException('Некорректная дата ключа/релиза: ' . $field);
        }
        if ($value === '') {
            throw new RuntimeException('Не заполнена дата ключа/релиза: ' . $field);
        }
        return $date;
    }
}
