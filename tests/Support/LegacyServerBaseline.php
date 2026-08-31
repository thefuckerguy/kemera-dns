<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Tests\Support;

use RuntimeException;

final class LegacyServerBaseline
{
    public static function directory(): string
    {
        return BASE_PATH . '/tests/Fixtures/server-baselines/0.3.42';
    }

    public static function dumpPath(): string
    {
        return self::directory() . '/mysql-5.7.44-logical.sql';
    }

    /** @return array<string,mixed> */
    public static function verify(): array
    {
        $manifestJson = file_get_contents(self::directory() . '/manifest.json');
        if (!is_string($manifestJson)) {
            throw new RuntimeException('Historical server baseline manifest is unavailable.');
        }
        $manifest = json_decode($manifestJson, true, 32, JSON_THROW_ON_ERROR);
        if (
            !is_array($manifest)
            || ($manifest['release_version'] ?? null) !== LegacyReleaseFixture::VERSION
            || ($manifest['baseline_kind'] ?? null) !== 'historical-engine-logical-dump'
        ) {
            throw new RuntimeException('Historical server baseline manifest is invalid.');
        }
        $release = LegacyReleaseFixture::verifyFixtures();
        foreach ((array) $manifest['source_release_files'] as $filename => $sha256) {
            if (!isset($release[$filename]) || !hash_equals((string) $sha256, $release[$filename]['sha256'])) {
                throw new RuntimeException('Historical server baseline source hash mismatch: ' . $filename);
            }
        }
        $dump = file_get_contents(self::dumpPath());
        if (!is_string($dump)) {
            throw new RuntimeException('Historical server baseline dump is unavailable.');
        }
        $specification = (array) $manifest['logical_dump'];
        if (
            strlen($dump) !== (int) ($specification['size'] ?? -1)
            || !hash_equals((string) ($specification['sha256'] ?? ''), hash('sha256', $dump))
            || !str_contains($dump, '`row_number`')
            || !str_contains($dump, "'legacy-server-order'")
            || !str_contains($dump, "'legacy-server-token'")
        ) {
            throw new RuntimeException('Historical server baseline dump provenance mismatch.');
        }
        return $manifest;
    }
}
