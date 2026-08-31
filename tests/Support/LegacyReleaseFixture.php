<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Tests\Support;

use RuntimeException;
use ZipArchive;

final class LegacyReleaseFixture
{
    public const VERSION = '0.3.42';

    public static function directory(): string
    {
        return BASE_PATH . '/tests/Fixtures/releases/' . self::VERSION;
    }

    /** @return array{schema:int,release_version:string,source_archive:array{filename:string,sha256:string,size:int},files:array<string,array{archive_path:string,sha256:string,size:int}>} */
    public static function manifest(): array
    {
        $path = self::directory() . '/manifest.json';
        $json = file_get_contents($path);
        if (!is_string($json)) {
            throw new RuntimeException('Legacy release fixture manifest is unavailable: ' . $path);
        }
        $manifest = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($manifest) || ($manifest['release_version'] ?? null) !== self::VERSION) {
            throw new RuntimeException('Legacy release fixture manifest version is invalid.');
        }
        return $manifest;
    }

    /** @return array<string,array{sha256:string,size:int}> */
    public static function verifyFixtures(): array
    {
        $manifest = self::manifest();
        $verified = [];
        foreach ($manifest['files'] as $filename => $specification) {
            self::assertFilename((string) $filename);
            $path = self::directory() . '/' . $filename;
            $contents = file_get_contents($path);
            if (!is_string($contents)) {
                throw new RuntimeException('Legacy release fixture is unavailable: ' . $filename);
            }
            self::assertBytes((string) $filename, $contents, $specification);
            $verified[(string) $filename] = [
                'sha256' => hash('sha256', $contents),
                'size' => strlen($contents),
            ];
        }
        return $verified;
    }

    /** @return array<string,array{sha256:string,size:int}> */
    public static function verifyArchive(string $archivePath): array
    {
        if (!is_file($archivePath) || is_link($archivePath)) {
            throw new RuntimeException('Original 0.3.42 release archive is unavailable: ' . $archivePath);
        }
        $manifest = self::manifest();
        $archiveHash = hash_file('sha256', $archivePath);
        $archiveSize = filesize($archivePath);
        if (
            !is_string($archiveHash)
            || !hash_equals((string) $manifest['source_archive']['sha256'], $archiveHash)
            || $archiveSize !== (int) $manifest['source_archive']['size']
        ) {
            throw new RuntimeException('Original 0.3.42 release archive provenance mismatch.');
        }
        $archive = new ZipArchive();
        if ($archive->open($archivePath) !== true) {
            throw new RuntimeException('Original 0.3.42 release archive cannot be opened.');
        }
        try {
            $verified = [];
            foreach ($manifest['files'] as $filename => $specification) {
                self::assertFilename((string) $filename);
                $archiveEntry = (string) $specification['archive_path'];
                $contents = $archive->getFromName($archiveEntry);
                if (!is_string($contents)) {
                    throw new RuntimeException('Release archive entry is missing: ' . $archiveEntry);
                }
                self::assertBytes($archiveEntry, $contents, $specification);
                $fixture = file_get_contents(self::directory() . '/' . $filename);
                if (!is_string($fixture) || !hash_equals(hash('sha256', $fixture), hash('sha256', $contents))) {
                    throw new RuntimeException('Release fixture differs from archive entry: ' . $filename);
                }
                $verified[(string) $filename] = [
                    'sha256' => hash('sha256', $contents),
                    'size' => strlen($contents),
                ];
            }
            return $verified;
        } finally {
            $archive->close();
        }
    }

    /** @param array{sha256:string,size:int} $specification */
    private static function assertBytes(string $name, string $contents, array $specification): void
    {
        if (
            strlen($contents) !== (int) $specification['size']
            || !hash_equals((string) $specification['sha256'], hash('sha256', $contents))
        ) {
            throw new RuntimeException('Legacy release fixture provenance mismatch: ' . $name);
        }
    }

    private static function assertFilename(string $filename): void
    {
        if (preg_match('/\A[A-Za-z0-9._-]+\z/D', $filename) !== 1) {
            throw new RuntimeException('Unsafe legacy fixture filename: ' . $filename);
        }
    }
}
