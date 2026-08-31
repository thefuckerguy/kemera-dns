<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Tests\Support;

use RuntimeException;
use Vpn\Cabinet\Release\ReleaseIdentity;
use Vpn\Cabinet\Tests\Framework\TestContext;
use Vpn\Cabinet\Update\CanonicalJson;
use Vpn\Cabinet\Update\ReleaseManifest;
use Vpn\Cabinet\Update\ReleaseSignature;
use ZipArchive;

final class SignedUpdateFixture
{
    /**
     * @param array<string,string> $files
     * @param array{key_id?:string,trust_level?:string,active_from?:string,retired_at?:?string,revoked_at?:?string,issued_at?:string,migrations?:list<string>,schema_version?:string,git_state?:string,commit_sha?:?string,provenance?:string} $options
     * @return array{package:string,keyring:string,public_key:string,secret_key:string,manifest:array,release:array,payload:string}
     */
    public static function create(TestContext $test, array $files, string $version = '9.9.9-test', array $options = []): array
    {
        return self::createValidSignedPackage($test, $files, $version, $options);
    }

    /**
     * @param array<string,string> $files
     * @param array{key_id?:string,trust_level?:string,active_from?:string,retired_at?:?string,revoked_at?:?string,issued_at?:string,migrations?:list<string>,schema_version?:string,git_state?:string,commit_sha?:?string,provenance?:string} $options
     * @return array{package:string,keyring:string,public_key:string,secret_key:string,manifest:array,release:array,payload:string}
     */
    public static function createValidSignedPackage(
        TestContext $test,
        array $files,
        string $version = '9.9.9-test',
        array $options = [],
    ): array
    {
        $test->requireExtension('zip');
        $test->requireExtension('sodium');
        $directory = $test->tempDir('vpn-signed-update');
        $payloadPath = $directory . '/payload.zip';
        $packagePath = $directory . '/package.zip';
        $keyringPath = $directory . '/keyring.json';
        $schemaVersion = (string) ($options['schema_version'] ?? '0.3.61');
        foreach ((array) ($options['migrations'] ?? []) as $migration) {
            if (preg_match('#^database/migrations/(\d+\.\d+\.\d+)_#D', (string) $migration, $matches) === 1
                && version_compare($matches[1], $schemaVersion, '>')) {
                $schemaVersion = $matches[1];
            }
        }
        ReleaseIdentity::assertVersion($version, 'fixture app_version');
        ReleaseIdentity::assertVersion($schemaVersion, 'fixture schema_version');
        $files['VERSION'] = $version . "\n";
        $files['SCHEMA_VERSION'] = $schemaVersion . "\n";
        ksort($files, SORT_STRING);
        $manifestFiles = [];
        foreach ($files as $name => $content) {
            $manifestFiles[$name] = [
                'sha256' => hash('sha256', $content),
                'size' => strlen($content),
                'mode' => str_starts_with($name, 'bin/') ? 0755 : 0644,
            ];
        }
        $manifestDigest = ReleaseManifest::digest($manifestFiles, $version, $schemaVersion);
        $issuedAt = $options['issued_at'] ?? gmdate(DATE_ATOM);
        $trustLevel = strtolower((string) ($options['trust_level'] ?? 'test'));
        $production = $trustLevel === 'production';
        $tag = (string) ($options['tag'] ?? ('v' . $version . ($production ? '-prod' : '-test')));
        $commitSha = $options['commit_sha'] ?? ($production ? str_repeat('b', 40) : null);
        $treeHash = $production ? str_repeat('c', 40) : null;
        $mandatoryManifestSha256 = $production ? str_repeat('d', 64) : null;
        $gateDigest = $production ? str_repeat('e', 64) : null;
        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);
        $keyId = $options['key_id'] ?? 'test-release-key';
        $fingerprint = ReleaseSignature::fingerprint($publicKey);
        $migrationManifest = [];
        foreach ((array) ($options['migrations'] ?? []) as $migration) {
            $migrationManifest[] = [
                'path' => (string) $migration,
                'sha256' => (string) ($manifestFiles[(string) $migration]['sha256'] ?? ''),
            ];
        }
        $build = [
            'schema' => 2,
            'product' => ReleaseIdentity::PRODUCT,
            'app_version' => $version,
            'schema_version' => $schemaVersion,
            'build_timestamp' => $issuedAt,
            'commit_sha' => $commitSha,
            'tree_hash' => $treeHash,
            'git_state' => $options['git_state'] ?? ($production ? 'clean' : 'unavailable'),
            'clean_tree' => $production,
            'provenance' => $options['provenance'] ?? ($production ? 'git' : 'history_unavailable'),
            'manifest_digest' => $manifestDigest,
            'source_manifest_digest' => $manifestDigest,
            'tag' => $tag,
            'trust_level' => $trustLevel,
            'legacy_source_release_sha256' => str_repeat('a', 64),
            'mandatory_manifest_sha256' => $mandatoryManifestSha256,
            'release_gate_sha256' => $gateDigest,
            'mandatory_gate_evidence_sha256' => $gateDigest,
            'migration_manifest' => $migrationManifest,
            'signing_key_id' => $keyId,
            'signing_key_fingerprint' => $fingerprint,
            'test_build' => !$production,
        ];
        $metadata = CanonicalJson::encode($build);
        $files[ReleaseIdentity::METADATA_FILE] = $metadata;
        $manifestFiles[ReleaseIdentity::METADATA_FILE] = [
            'sha256' => hash('sha256', $metadata),
            'size' => strlen($metadata),
            'mode' => 0644,
        ];
        ksort($files, SORT_STRING);
        ksort($manifestFiles, SORT_STRING);
        $manifest = [
            'product' => ReleaseIdentity::PRODUCT,
            'app_version' => $version,
            'schema_version' => $schemaVersion,
            'min_app_version' => '0.3.42',
            'manifest_digest' => $manifestDigest,
            'source_manifest_digest' => $manifestDigest,
            'tag' => $tag,
            'trust_level' => $trustLevel,
            'legacy_source_release_sha256' => str_repeat('a', 64),
            'mandatory_gate_evidence_sha256' => $gateDigest,
            'signing_key_id' => $keyId,
            'signing_key_fingerprint' => $fingerprint,
            'migration_manifest' => $migrationManifest,
            'build' => $build,
            'files' => $manifestFiles,
            'migrations' => $options['migrations'] ?? [],
        ];
        $payload = new ZipArchive();
        if ($payload->open($payloadPath, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException('Cannot create fixture payload');
        }
        if (!$payload->addFromString('update.json', CanonicalJson::encode($manifest))) {
            throw new RuntimeException('Cannot add fixture manifest');
        }
        foreach ($files as $name => $content) {
            if (!$payload->addFromString($name, $content)) {
                throw new RuntimeException('Cannot add fixture file');
            }
        }
        if (!$payload->close()) {
            throw new RuntimeException('Cannot close fixture payload');
        }
        $release = [
            'schema' => 2,
            'product' => ReleaseIdentity::PRODUCT,
            'app_version' => $version,
            'schema_version' => $schemaVersion,
            'key_id' => $keyId,
            'signing_key_id' => $keyId,
            'signing_key_fingerprint' => $fingerprint,
            'trust_level' => $trustLevel,
            'tag' => $tag,
            'issued_at' => $issuedAt,
            'commit_sha' => $commitSha,
            'tree_hash' => $treeHash,
            'archive_sha256' => hash_file('sha256', $payloadPath),
            'payload_sha256' => hash_file('sha256', $payloadPath),
            'manifest_digest' => $manifestDigest,
            'source_manifest_digest' => $manifestDigest,
            'legacy_source_release_sha256' => str_repeat('a', 64),
            'mandatory_manifest_sha256' => $mandatoryManifestSha256,
            'release_gate_sha256' => $gateDigest,
            'mandatory_gate_evidence_sha256' => $gateDigest,
            'migration_manifest' => $migrationManifest,
            'build' => $build,
            'manifest' => $manifest,
        ];
        $signature = base64_encode(sodium_crypto_sign_detached(ReleaseSignature::message($release), $secretKey));
        $keyring = [
            'product' => 'vpn-cabinet',
            'keys' => [[
                'key_id' => $keyId,
                'trust_level' => $trustLevel,
                'public_key' => 'base64:' . base64_encode($publicKey),
                'active_from' => $options['active_from'] ?? '2026-01-01T00:00:00Z',
                'retired_at' => $options['retired_at'] ?? null,
                'revoked_at' => $options['revoked_at'] ?? null,
            ]],
        ];
        if (file_put_contents($keyringPath, CanonicalJson::encode($keyring), LOCK_EX) === false) {
            throw new RuntimeException('Cannot write fixture keyring');
        }

        $package = new ZipArchive();
        if ($package->open($packagePath, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException('Cannot create fixture package');
        }
        foreach ([
            'release.json' => CanonicalJson::encode($release),
            'release.sig' => $signature,
        ] as $name => $content) {
            if (!$package->addFromString($name, $content) || !$package->setCompressionName($name, ZipArchive::CM_STORE)) {
                throw new RuntimeException('Cannot add fixture envelope');
            }
        }
        if (!$package->addFile($payloadPath, 'payload.zip') || !$package->setCompressionName('payload.zip', ZipArchive::CM_STORE) || !$package->close()) {
            throw new RuntimeException('Cannot finalize fixture package');
        }
        return [
            'package' => $packagePath,
            'keyring' => $keyringPath,
            'public_key' => $publicKey,
            'secret_key' => $secretKey,
            'manifest' => $manifest,
            'release' => $release,
            'payload' => $payloadPath,
        ];
    }

    public static function replaceEntry(string $archivePath, string $entry, string $contents, bool $store = true): void
    {
        $zip = new ZipArchive();
        if ($zip->open($archivePath) !== true || !$zip->deleteName($entry) || !$zip->addFromString($entry, $contents)) {
            throw new RuntimeException('Cannot replace fixture entry');
        }
        if ($store && !$zip->setCompressionName($entry, ZipArchive::CM_STORE)) {
            throw new RuntimeException('Cannot store fixture entry');
        }
        if (!$zip->close()) {
            throw new RuntimeException('Cannot close modified fixture');
        }
    }

    /**
     * Compatibility wrapper. New tests must choose an explicit mutation helper.
     *
     * @param array{package:string,payload:string,secret_key:string,manifest:array,release:array} $fixture
     */
    public static function replaceManifest(array &$fixture, array $manifest, bool $replacePayloadManifest): void
    {
        if ($replacePayloadManifest) {
            self::replaceManifestAndRebuildPackage($fixture, $manifest);
            return;
        }
        self::replaceSignedEnvelopeManifest($fixture, $manifest);
    }

    /**
     * Mutation A: rebuild inner manifest, generated metadata, payload digest,
     * signed envelope and detached signature as one structurally valid package.
     *
     * @param array{package:string,payload:string,secret_key:string,manifest:array,release:array} $fixture
     */
    public static function replaceManifestAndRebuildPackage(array &$fixture, array $manifest): void
    {
        [$manifest, $metadata] = self::synchronizeManifest($manifest);
        self::adoptManifest($fixture, $manifest);
        self::replaceEntry($fixture['payload'], ReleaseIdentity::METADATA_FILE, $metadata, false);
        self::replaceEntry($fixture['payload'], 'update.json', CanonicalJson::encode($manifest), false);
        self::resignPayload($fixture);
    }

    /**
     * Mutation A (envelope-only): rebuild and sign an internally coherent
     * envelope while intentionally leaving the payload manifest unchanged.
     *
     * @param array{package:string,payload:string,secret_key:string,manifest:array,release:array} $fixture
     */
    public static function replaceSignedEnvelopeManifest(array &$fixture, array $manifest): void
    {
        [$manifest] = self::synchronizeManifest($manifest);
        self::adoptManifest($fixture, $manifest);
        self::resignEnvelope($fixture);
    }

    /**
     * Mutation B: change the embedded manifest without rebuilding its digest,
     * build metadata or signature. Use only for manifest-digest rejection.
     *
     * @param array{package:string,payload:string,secret_key:string,manifest:array,release:array} $fixture
     */
    public static function replaceManifestWithoutEnvelopeRebuild(array &$fixture, array $manifest): void
    {
        $fixture['manifest'] = $manifest;
        $fixture['release']['manifest'] = $manifest;
        self::replaceEntry(
            $fixture['package'],
            'release.json',
            CanonicalJson::encode($fixture['release']),
        );
    }

    /**
     * Mutation C: rebuild the envelope manifest layers but preserve the old
     * detached signature, producing one deliberate signed-envelope mutation.
     *
     * @param array{package:string,payload:string,secret_key:string,manifest:array,release:array} $fixture
     */
    public static function tamperSignedEnvelopeManifest(array &$fixture, array $manifest): void
    {
        [$manifest] = self::synchronizeManifest($manifest);
        self::adoptManifest($fixture, $manifest);
        self::replaceEntry(
            $fixture['package'],
            'release.json',
            CanonicalJson::encode($fixture['release']),
        );
    }

    /**
     * Deliberately make payload build metadata differ from the signed build,
     * while keeping its file specification, inner manifest and signature valid.
     *
     * @param array{package:string,payload:string,secret_key:string,manifest:array,release:array} $fixture
     */
    public static function replacePayloadBuildMetadataAndResign(array &$fixture, array $metadata): void
    {
        $metadataJson = CanonicalJson::encode($metadata);
        $manifest = $fixture['manifest'];
        $manifest['files'][ReleaseIdentity::METADATA_FILE] = [
            'sha256' => hash('sha256', $metadataJson),
            'size' => strlen($metadataJson),
            'mode' => 0644,
        ];
        $manifestDigest = ReleaseManifest::digest(
            $manifest['files'],
            (string) $manifest['app_version'],
            (string) $manifest['schema_version'],
        );
        if (
            !hash_equals($manifestDigest, (string) $manifest['manifest_digest'])
            || !hash_equals($manifestDigest, (string) ($manifest['build']['manifest_digest'] ?? ''))
        ) {
            throw new RuntimeException('Metadata-only fixture mutation changed canonical manifest digest');
        }
        self::adoptManifest($fixture, $manifest);
        self::replaceEntry($fixture['payload'], ReleaseIdentity::METADATA_FILE, $metadataJson, false);
        self::replaceEntry($fixture['payload'], 'update.json', CanonicalJson::encode($manifest), false);
        self::resignPayload($fixture);
    }

    /** @return array{0:array,1:string} */
    private static function synchronizeManifest(array $manifest): array
    {
        if (!isset($manifest['files']) || !is_array($manifest['files'])) {
            throw new RuntimeException('Fixture manifest files are missing');
        }
        $manifestDigest = ReleaseManifest::digest(
            $manifest['files'],
            (string) ($manifest['app_version'] ?? ''),
            (string) ($manifest['schema_version'] ?? ''),
        );
        $build = is_array($manifest['build'] ?? null) ? $manifest['build'] : [];
        $build['schema'] = 2;
        $build['product'] = ReleaseIdentity::PRODUCT;
        $build['app_version'] = (string) ($manifest['app_version'] ?? '');
        $build['schema_version'] = (string) ($manifest['schema_version'] ?? '');
        $build['manifest_digest'] = $manifestDigest;
        $build['source_manifest_digest'] = $manifestDigest;
        $manifest['manifest_digest'] = $manifestDigest;
        $manifest['source_manifest_digest'] = $manifestDigest;
        $migrationManifest = [];
        foreach ((array) ($manifest['migrations'] ?? []) as $migration) {
            $migrationManifest[] = [
                'path' => (string) $migration,
                'sha256' => (string) ($manifest['files'][(string) $migration]['sha256'] ?? ''),
            ];
        }
        $build['migration_manifest'] = $migrationManifest;
        $manifest['migration_manifest'] = $migrationManifest;
        $manifest['build'] = $build;
        $metadata = CanonicalJson::encode($build);
        $manifest['files'][ReleaseIdentity::METADATA_FILE] = [
            'sha256' => hash('sha256', $metadata),
            'size' => strlen($metadata),
            'mode' => 0644,
        ];
        ksort($manifest['files'], SORT_STRING);
        return [$manifest, $metadata];
    }

    /** @param array{manifest:array,release:array} $fixture */
    private static function adoptManifest(array &$fixture, array $manifest): void
    {
        $fixture['manifest'] = $manifest;
        $fixture['release']['app_version'] = (string) $manifest['app_version'];
        $fixture['release']['schema_version'] = (string) $manifest['schema_version'];
        $fixture['release']['manifest_digest'] = (string) $manifest['manifest_digest'];
        $fixture['release']['source_manifest_digest'] = (string) $manifest['source_manifest_digest'];
        $fixture['release']['migration_manifest'] = $manifest['migration_manifest'];
        $fixture['release']['tag'] = (string) ($manifest['tag'] ?? '');
        $fixture['release']['trust_level'] = (string) ($manifest['trust_level'] ?? '');
        $fixture['release']['legacy_source_release_sha256'] = (string) ($manifest['legacy_source_release_sha256'] ?? '');
        $fixture['release']['mandatory_gate_evidence_sha256'] = $manifest['mandatory_gate_evidence_sha256'] ?? null;
        $fixture['release']['signing_key_id'] = (string) ($manifest['signing_key_id'] ?? '');
        $fixture['release']['key_id'] = (string) ($manifest['signing_key_id'] ?? '');
        $fixture['release']['signing_key_fingerprint'] = (string) ($manifest['signing_key_fingerprint'] ?? '');
        $fixture['release']['build'] = $manifest['build'];
        $fixture['release']['manifest'] = $manifest;
        $fixture['release']['issued_at'] = (string) ($manifest['build']['build_timestamp'] ?? $fixture['release']['issued_at']);
    }

    /** @param array{package:string,payload:string,secret_key:string,release:array} $fixture */
    public static function resignEnvelope(array &$fixture): void
    {
        $signature = base64_encode(sodium_crypto_sign_detached(
            ReleaseSignature::message($fixture['release']),
            $fixture['secret_key'],
        ));
        $zip = new ZipArchive();
        if ($zip->open($fixture['package']) !== true) {
            throw new RuntimeException('Cannot open fixture package for envelope resign');
        }
        foreach (['release.json', 'release.sig'] as $entry) {
            if (!$zip->deleteName($entry)) {
                throw new RuntimeException('Cannot delete package envelope entry for resign');
            }
        }
        if (
            !$zip->addFromString('release.json', CanonicalJson::encode($fixture['release']))
            || !$zip->addFromString('release.sig', $signature)
        ) {
            throw new RuntimeException('Cannot replace resigned package envelope');
        }
        foreach (['release.json', 'release.sig'] as $entry) {
            if (!$zip->setCompressionName($entry, ZipArchive::CM_STORE)) {
                throw new RuntimeException('Cannot store resigned package envelope entry');
            }
        }
        if (!$zip->close()) {
            throw new RuntimeException('Cannot close envelope-resigned package');
        }
    }

    /** @param array{package:string,payload:string,secret_key:string,release:array} $fixture */
    public static function resignPayload(array &$fixture): void
    {
        $digest = hash_file('sha256', $fixture['payload']);
        if ($digest === false) {
            throw new RuntimeException('Cannot hash modified fixture payload');
        }
        $fixture['release']['archive_sha256'] = $digest;
        $fixture['release']['payload_sha256'] = $digest;
        $signature = base64_encode(sodium_crypto_sign_detached(
            ReleaseSignature::message($fixture['release']),
            $fixture['secret_key'],
        ));
        $zip = new ZipArchive();
        if ($zip->open($fixture['package']) !== true) {
            throw new RuntimeException('Cannot open fixture package for resign');
        }
        foreach (['release.json', 'release.sig', 'payload.zip'] as $entry) {
            if (!$zip->deleteName($entry)) {
                throw new RuntimeException('Cannot delete package entry for resign');
            }
        }
        if (
            !$zip->addFromString('release.json', CanonicalJson::encode($fixture['release']))
            || !$zip->addFromString('release.sig', $signature)
            || !$zip->addFile($fixture['payload'], 'payload.zip')
        ) {
            throw new RuntimeException('Cannot replace resigned package entries');
        }
        foreach (['release.json', 'release.sig', 'payload.zip'] as $entry) {
            if (!$zip->setCompressionName($entry, ZipArchive::CM_STORE)) {
                throw new RuntimeException('Cannot store resigned package entry');
            }
        }
        if (!$zip->close()) {
            throw new RuntimeException('Cannot close resigned package');
        }
    }
}
