<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Tests\Framework;

use PDO;
use RuntimeException;
use Vpn\Cabinet\Release\GitTreeIdentity;
use Vpn\Cabinet\Release\ReleaseIdentity;
use Vpn\Cabinet\Tests\Support\LegacyReleaseFixture;
use Vpn\Cabinet\Tests\Support\LegacyServerBaseline;

final class ReleaseReportIdentity
{
    /**
     * @param array<string,mixed> $manifest
     * @param ?array{family:string,version:string,host:string,port:int} $database
     * @return array<string,mixed>
     */
    public static function capture(array $manifest, string $target, ?array $database = null): array
    {
        $git = GitTreeIdentity::capture(BASE_PATH);
        $release = new ReleaseIdentity(BASE_PATH);
        $releaseConfiguration = MandatorySuiteManifest::release($manifest);
        $commitSha = $git['commit_sha'];
        $tagCommitSha = trim((string) (getenv('RELEASE_TAG_COMMIT_SHA') ?: $commitSha));
        $buildCommitSha = trim((string) (getenv('RELEASE_BUILD_COMMIT_SHA') ?: $commitSha));
        $releaseManifestCommitSha = trim((string) (getenv('RELEASE_MANIFEST_COMMIT_SHA') ?: $commitSha));
        foreach ([$tagCommitSha, $buildCommitSha, $releaseManifestCommitSha] as $sha) {
            if (preg_match('/^[a-f0-9]{40,64}$/D', $sha) !== 1) {
                throw new RuntimeException('Release commit invariant contains an invalid SHA.');
            }
        }
        $releaseManifestDigest = trim((string) (getenv('RELEASE_MANIFEST_DIGEST') ?: ''));
        if ($releaseManifestDigest !== '' && preg_match('/^[a-f0-9]{64}$/D', $releaseManifestDigest) !== 1) {
            throw new RuntimeException('RELEASE_MANIFEST_DIGEST must be SHA-256.');
        }

        $dbEngine = 'sqlite';
        $dbVersion = self::sqliteVersion();
        if ($target === 'mysql') {
            $environmentFamily = getenv('TEST_MYSQL_EXPECTED_FAMILY');
            $environmentVersion = getenv('TEST_MYSQL_EXPECTED_VERSION');
            $dbEngine = isset($database['family'])
                ? (string) $database['family']
                : ($environmentFamily !== false && $environmentFamily !== '' ? $environmentFamily : 'unknown');
            $dbVersion = isset($database['version'])
                ? (string) $database['version']
                : ($environmentVersion !== false && $environmentVersion !== '' ? $environmentVersion : 'unknown');
        }

        return [
            'commit_sha' => $commitSha,
            'tested_commit_sha' => $commitSha,
            'tag_commit_sha' => $tagCommitSha,
            'build_commit_sha' => $buildCommitSha,
            'release_manifest_commit_sha' => $releaseManifestCommitSha,
            'tree_hash' => $git['tree_hash'],
            'clean_tree' => $git['clean_tree'],
            'dirty_paths' => $git['dirty_paths'],
            'app_version' => $release->appVersion(),
            'schema_version' => $release->schemaVersion(),
            'mandatory_manifest_sha256' => hash_file('sha256', MandatorySuiteManifest::PATH),
            'release_manifest_digest' => $releaseManifestDigest !== '' ? $releaseManifestDigest : null,
            'php_version' => PHP_VERSION,
            'php_minor' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
            'db_engine' => $dbEngine,
            'db_version' => $dbVersion,
            'fixture_release_sha256' => (string) $releaseConfiguration['legacy_archive_sha256'],
            'fixture_server_baseline_sha256' => (string) $releaseConfiguration['legacy_server_baseline_sha256'],
        ];
    }

    /** @param array<string,mixed> $manifest @return array{release_archive_sha256:string,server_baseline_sha256:string} */
    public static function fixtureIdentity(array $manifest): array
    {
        $release = MandatorySuiteManifest::release($manifest);
        $archivePath = BASE_PATH . '/' . $release['legacy_archive'];
        LegacyReleaseFixture::verifyArchive($archivePath);
        LegacyServerBaseline::verify();
        $archiveHash = hash_file('sha256', $archivePath);
        $baselineHash = hash_file('sha256', BASE_PATH . '/' . $release['legacy_server_baseline']);
        if (!is_string($archiveHash) || !hash_equals((string) $release['legacy_archive_sha256'], $archiveHash)) {
            throw new RuntimeException('Mandatory exact legacy release archive SHA-256 mismatch.');
        }
        if (!is_string($baselineHash) || !hash_equals((string) $release['legacy_server_baseline_sha256'], $baselineHash)) {
            throw new RuntimeException('Mandatory legacy server baseline SHA-256 mismatch.');
        }
        return [
            'release_archive_sha256' => $archiveHash,
            'server_baseline_sha256' => $baselineHash,
        ];
    }

    private static function sqliteVersion(): string
    {
        if (!MandatorySuiteManifest::extensionAvailable('pdo_sqlite')) {
            return 'unavailable';
        }
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        return (string) $pdo->query('SELECT sqlite_version()')->fetchColumn();
    }
}
