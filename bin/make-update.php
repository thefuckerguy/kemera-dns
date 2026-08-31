<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}
if (!extension_loaded('zip') || !extension_loaded('sodium')) {
    exit("PHP ext-zip and ext-sodium are required\n");
}

require dirname(__DIR__) . '/src/Update/ArchivePathPolicy.php';
require dirname(__DIR__) . '/src/Update/CanonicalJson.php';
require dirname(__DIR__) . '/src/Release/ReleaseIdentity.php';
require dirname(__DIR__) . '/src/Release/GitTreeIdentity.php';
require dirname(__DIR__) . '/src/Release/ReleaseGateContract.php';
require dirname(__DIR__) . '/src/Update/ReleaseManifest.php';
require dirname(__DIR__) . '/src/Update/ReleaseSignature.php';

use Vpn\Cabinet\Release\ReleaseIdentity;
use Vpn\Cabinet\Release\GitTreeIdentity;
use Vpn\Cabinet\Release\ReleaseGateContract;
use Vpn\Cabinet\Update\ArchivePathPolicy;
use Vpn\Cabinet\Update\CanonicalJson;
use Vpn\Cabinet\Update\ReleaseManifest;
use Vpn\Cabinet\Update\ReleaseSignature;

$root = dirname(__DIR__);
$sourceArgument = $argv[1] ?? '';
$outputArgument = $argv[2] ?? '';
$minimumVersion = $argv[3] ?? '';
$keyId = $argv[4] ?? (string) (getenv('UPDATE_SIGNING_KEY_ID') ?: '');
$privateKeyFile = $argv[5] ?? (string) (getenv('UPDATE_SIGNING_PRIVATE_KEY_FILE') ?: '');
$trustLevel = strtolower($argv[6] ?? (string) (getenv('UPDATE_SIGNING_TRUST_LEVEL') ?: ''));
$releaseTag = trim((string) (getenv('RELEASE_TAG') ?: ''));
$maxPackageBytes = 50 * 1024 * 1024;
$maxEntries = 2000;
$maxIndividualBytes = 16 * 1024 * 1024;
$maxTotalBytes = 128 * 1024 * 1024;
$maxCompressionRatio = 100.0;
$maxManifestBytes = 1024 * 1024;

if (
    $sourceArgument === ''
    || $outputArgument === ''
    || preg_match(ReleaseIdentity::VERSION_PATTERN, $minimumVersion) !== 1
    || $keyId === ''
    || preg_match('/^[A-Za-z0-9._-]{1,96}$/', $keyId) !== 1
    || ($trustLevel !== '' && !in_array($trustLevel, ReleaseSignature::TRUST_LEVELS, true))
) {
    fwrite(STDERR, "Usage: php bin/make-update.php /path/to/release-source /path/to/update.zip 0.3.42 release-2026 /secure/signing-key.base64 production\n");
    exit(2);
}

$sourceDirectory = realpath($sourceArgument);
$outputDirectory = realpath(dirname($outputArgument));
if ($sourceDirectory === false || !is_dir($sourceDirectory) || is_link($sourceArgument)) {
    fwrite(STDERR, "Source directory is missing or is a symlink\n");
    exit(2);
}
if ($outputDirectory === false || !is_dir($outputDirectory)) {
    fwrite(STDERR, "Output directory does not exist\n");
    exit(2);
}
$sourceDirectory = rtrim(str_replace('\\', '/', $sourceDirectory), '/');
$output = $outputDirectory . '/' . basename($outputArgument);
$identity = new ReleaseIdentity($sourceDirectory);
try {
    $appVersion = $identity->appVersion();
    $schemaVersion = $identity->schemaVersion();
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(2);
}
if (ArchivePathPolicy::isContained($sourceDirectory, $output)) {
    fwrite(STDERR, "Output archive must be outside the source tree\n");
    exit(2);
}
$canonicalPrivateKey = realpath($privateKeyFile);
if ($canonicalPrivateKey === false || ArchivePathPolicy::isContained($sourceDirectory, $canonicalPrivateKey)) {
    fwrite(STDERR, "Signing key must exist outside the source tree\n");
    exit(2);
}
$signingPublicKey = ReleaseSignature::publicKeyFromPrivateFile($canonicalPrivateKey);
$signingKeyFingerprint = ReleaseSignature::fingerprint($signingPublicKey);
if (is_link($output) || (file_exists($output) && !is_file($output))) {
    fwrite(STDERR, "Output target must be a regular file path, not a symlink/directory\n");
    exit(2);
}

$payloadPath = $outputDirectory . '/.' . basename($output) . '.payload-' . bin2hex(random_bytes(6));
$packagePath = $outputDirectory . '/.' . basename($output) . '.package-' . bin2hex(random_bytes(6));
$skip = static function (string $relative): bool {
    $folded = strtolower($relative);
    if ($folded === '.ds_store' || str_ends_with($folded, '/.ds_store')) {
        return true;
    }
    foreach ([
        '.env',
        '.env.example',
        '.git',
        '.github',
        'audit',
        'build',
        'storage',
        'tests',
        'uploads',
        'public/uploads',
        'vendor',
        'compose.test-databases.yml',
        'update.json',
        strtolower(ReleaseIdentity::METADATA_FILE),
    ] as $blocked) {
        if ($folded === $blocked || str_starts_with($folded, $blocked . '/')) {
            return true;
        }
    }
    return false;
};
$sourceDateEpoch = (string) (getenv('SOURCE_DATE_EPOCH') ?: '');
$buildTimestamp = preg_match('/^[0-9]{1,12}$/D', $sourceDateEpoch) === 1
    ? gmdate(DATE_ATOM, (int) $sourceDateEpoch)
    : gmdate(DATE_ATOM);
$archiveTimestamp = max(
    315532800,
    preg_match('/^[0-9]{1,12}$/D', $sourceDateEpoch) === 1 ? (int) $sourceDateEpoch : time(),
);
$setZipEntryMetadata = static function (ZipArchive $archive, string $entry, int $mode) use ($archiveTimestamp): void {
    if (!$archive->setMtimeName($entry, $archiveTimestamp)) {
        throw new RuntimeException('Cannot set deterministic ZIP timestamp: ' . $entry);
    }
    $attributes = ((0100000 | ($mode & 0777)) << 16);
    if (!$archive->setExternalAttributesName($entry, ZipArchive::OPSYS_UNIX, $attributes)) {
        throw new RuntimeException('Cannot set deterministic ZIP mode: ' . $entry);
    }
};
$testBuild = (string) getenv('VPN_CABINET_RELEASE_TEST_MODE') === '1';
$trustLevel = $trustLevel !== '' ? $trustLevel : ($testBuild ? 'test' : '');
if (!$testBuild && $trustLevel !== 'production') {
    fwrite(STDERR, "Production artifact requires UPDATE_SIGNING_TRUST_LEVEL=production.\n");
    exit(1);
}
if ($testBuild && !in_array($trustLevel, ReleaseSignature::TRUST_LEVELS, true)) {
    fwrite(STDERR, "Test artifact has an invalid signing trust level.\n");
    exit(1);
}
$releaseTag = $releaseTag !== '' ? $releaseTag : ($testBuild ? 'v' . $appVersion . '-test' : '');
$gitIdentity = null;
try {
    $gitIdentity = GitTreeIdentity::capture($sourceDirectory);
} catch (Throwable) {
    $gitIdentity = null;
}
$commitSha = null;
$treeHash = null;
$gitState = 'unavailable';
$provenance = 'history_unavailable';
if ($gitIdentity !== null) {
    $commitSha = $gitIdentity['commit_sha'];
    $treeHash = $gitIdentity['tree_hash'];
    $gitState = $gitIdentity['clean_tree'] ? 'clean' : 'dirty';
    $provenance = 'git';
}
$mandatoryManifestPath = $sourceDirectory . '/tests/mandatory-suites.json';
$mandatoryManifestSha256 = is_file($mandatoryManifestPath) ? hash_file('sha256', $mandatoryManifestPath) : null;
$mandatoryManifest = null;
if (is_file($mandatoryManifestPath)) {
    try {
        $decodedMandatoryManifest = json_decode(
            (string) file_get_contents($mandatoryManifestPath),
            true,
            128,
            JSON_THROW_ON_ERROR,
        );
        $mandatoryManifest = is_array($decodedMandatoryManifest) ? $decodedMandatoryManifest : null;
    } catch (Throwable) {
        $mandatoryManifest = null;
    }
}
$releaseGatePath = trim((string) (getenv('RELEASE_GATE_EVIDENCE') ?: ''));
$releaseGateSha256 = null;
if (!$testBuild) {
    if ($gitIdentity === null) {
        fwrite(STDERR, "Production artifact requires a real Git checkout.\n");
        exit(1);
    }
    if (!$gitIdentity['clean_tree']) {
        fwrite(STDERR, "Production artifact requires a clean tagged tree.\n");
        exit(1);
    }
    try {
        if ($releaseTag === '') {
            throw new RuntimeException('Production artifact requires RELEASE_TAG.');
        }
        GitTreeIdentity::assertReleaseTag($sourceDirectory, $releaseTag, $appVersion);
    } catch (Throwable $exception) {
        fwrite(STDERR, $exception->getMessage() . "\n");
        exit(1);
    }
    if ($releaseGatePath === '' || !is_file($releaseGatePath) || !is_string($mandatoryManifestSha256) || $mandatoryManifest === null) {
        fwrite(STDERR, "Production artifact requires canonical release-gate evidence.\n");
        exit(1);
    }
    try {
        $releaseGate = ReleaseGateContract::loadEvidence($releaseGatePath);
        ReleaseGateContract::assertBuildAllowed($releaseGate, [
            'release' => $releaseTag,
            'commit_sha' => $commitSha,
            'tree_hash' => $treeHash,
            'clean_tree' => true,
            'app_version' => $appVersion,
            'schema_version' => $schemaVersion,
            'mandatory_manifest_sha256' => $mandatoryManifestSha256,
            'legacy_release_sha256' => (string) ($mandatoryManifest['release']['legacy_archive_sha256'] ?? ''),
            'expected_cell_ids' => array_column(ReleaseGateContract::expectedCells($mandatoryManifest), 'cell_id'),
        ]);
        $releaseGateSha256 = hash_file('sha256', $releaseGatePath);
        if (!is_string($releaseGateSha256)) {
            throw new RuntimeException('Cannot hash canonical release-gate evidence.');
        }
    } catch (Throwable $exception) {
        fwrite(STDERR, $exception->getMessage() . "\n");
        exit(1);
    }
}

try {
    $files = [];
    $contents = [];
    $totalBytes = 0;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($sourceDirectory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );
    foreach ($iterator as $file) {
        $pathname = $file->getPathname();
        if ($file->isLink() || is_link($pathname)) {
            throw new RuntimeException('Symlink запрещен в release source: ' . $pathname);
        }
        if ($file->isDir()) {
            continue;
        }
        if (!$file->isFile()) {
            throw new RuntimeException('Special filesystem entry запрещен: ' . $pathname);
        }
        $relative = ltrim(str_replace('\\', '/', substr($pathname, strlen($sourceDirectory))), '/');
        if ($skip($relative)) {
            continue;
        }
        $relative = ArchivePathPolicy::normalize($relative);
        $canonical = realpath($pathname);
        if ($canonical === false || !ArchivePathPolicy::isContained($sourceDirectory, $canonical)) {
            throw new RuntimeException('Source file выходит из canonical root: ' . $relative);
        }
        $before = lstat($pathname);
        if (
            $before === false
            || (((int) ($before['mode'] ?? 0)) & 0170000) !== 0100000
            || (int) ($before['size'] ?? -1) < 0
            || (int) $before['size'] > $maxIndividualBytes
        ) {
            throw new RuntimeException('Source file превышает individual update limit: ' . $relative);
        }
        $totalBytes += (int) $before['size'];
        if ($totalBytes > $maxTotalBytes || count($files) + 3 > $maxEntries) {
            throw new RuntimeException('Release source превышает total size/entry budget');
        }
        $handle = fopen($pathname, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Не удалось открыть source file: ' . $relative);
        }
        $opened = fstat($handle);
        $content = stream_get_contents($handle);
        $readComplete = feof($handle);
        $afterRead = fstat($handle);
        $closed = fclose($handle);
        $after = lstat($pathname);
        $canonicalAfterRead = realpath($pathname);
        if (
            $opened === false
            || $afterRead === false
            || $after === false
            || $content === false
            || !$readComplete
            || !$closed
            || strlen($content) !== (int) $before['size']
            || is_link($pathname)
            || $canonicalAfterRead === false
            || $canonicalAfterRead !== $canonical
            || !ArchivePathPolicy::isContained($sourceDirectory, $canonicalAfterRead)
        ) {
            throw new RuntimeException('Не удалось прочитать source file: ' . $relative);
        }
        foreach (['dev', 'ino', 'mode', 'size', 'mtime'] as $field) {
            if (
                ($before[$field] ?? null) !== ($opened[$field] ?? null)
                || ($before[$field] ?? null) !== ($afterRead[$field] ?? null)
                || ($before[$field] ?? null) !== ($after[$field] ?? null)
            ) {
                throw new RuntimeException('Source file изменился во время сборки: ' . $relative);
            }
        }
        $mode = ((int) $after['mode']) & 0777;
        if ($mode < 0600 || $mode > 0775) {
            throw new RuntimeException('Source file mode должен быть в диапазоне 0600..0775: ' . $relative);
        }
        $files[$relative] = ['sha256' => hash('sha256', $content), 'size' => strlen($content), 'mode' => $mode];
        $contents[$relative] = $content;
    }
    ksort($files, SORT_STRING);
    ksort($contents, SORT_STRING);
    if ($files === [] || !isset($files['VERSION'], $files['SCHEMA_VERSION'])) {
        throw new RuntimeException('Release source обязан содержать VERSION, SCHEMA_VERSION и хотя бы один файл');
    }
    if (!hash_equals($appVersion, trim($contents['VERSION'])) || !hash_equals($schemaVersion, trim($contents['SCHEMA_VERSION']))) {
        throw new RuntimeException('Canonical version files изменились во время сборки');
    }
    $migrations = array_values(array_filter(
        array_keys($files),
        static fn (string $path): bool => str_starts_with($path, 'database/migrations/') && str_ends_with($path, '.sql'),
    ));
    sort($migrations, SORT_NATURAL);
    if ($migrations === []) {
        throw new RuntimeException('Release source не содержит canonical migrations');
    }
    $migrationVersions = [];
    $latestMigrationVersion = null;
    foreach ($migrations as $migration) {
        if (preg_match('#^database/migrations/(\d+\.\d+\.\d+)_#D', $migration, $matches) !== 1) {
            throw new RuntimeException('Migration не содержит canonical schema version: ' . $migration);
        }
        if (version_compare($matches[1], $schemaVersion, '>')) {
            throw new RuntimeException('Migration новее SCHEMA_VERSION: ' . $migration);
        }
        if (isset($migrationVersions[$matches[1]])) {
            throw new RuntimeException(
                'Двусмысленный migration ordering для schema version ' . $matches[1]
                . ': ' . $migrationVersions[$matches[1]] . ', ' . $migration,
            );
        }
        $migrationVersions[$matches[1]] = $migration;
        $latestMigrationVersion = $matches[1];
    }
    if ($latestMigrationVersion === null || !hash_equals($schemaVersion, $latestMigrationVersion)) {
        throw new RuntimeException(
            'SCHEMA_VERSION ' . $schemaVersion . ' не совпадает с latest migration ' . ($latestMigrationVersion ?? '<none>'),
        );
    }
    $migrationManifest = [];
    foreach ($migrations as $migration) {
        $migrationManifest[] = [
            'path' => $migration,
            'sha256' => (string) $files[$migration]['sha256'],
        ];
    }
    $manifestDigest = ReleaseManifest::digest($files, $appVersion, $schemaVersion);
    $legacySourceReleaseSha256 = (string) ($mandatoryManifest['release']['legacy_archive_sha256'] ?? '');
    $buildMetadata = [
        'schema' => 2,
        'product' => ReleaseIdentity::PRODUCT,
        'app_version' => $appVersion,
        'schema_version' => $schemaVersion,
        'build_timestamp' => $buildTimestamp,
        'commit_sha' => $commitSha,
        'tree_hash' => $treeHash,
        'git_state' => $gitState,
        'clean_tree' => $gitState === 'clean',
        'provenance' => $provenance,
        'manifest_digest' => $manifestDigest,
        'source_manifest_digest' => $manifestDigest,
        'tag' => $releaseTag,
        'mandatory_manifest_sha256' => $mandatoryManifestSha256,
        'release_gate_sha256' => $releaseGateSha256,
        'mandatory_gate_evidence_sha256' => $releaseGateSha256,
        'legacy_source_release_sha256' => $legacySourceReleaseSha256,
        'migration_manifest' => $migrationManifest,
        'test_build' => $testBuild,
        'signing_key_id' => $keyId,
        'signing_key_fingerprint' => $signingKeyFingerprint,
        'trust_level' => $trustLevel,
    ];
    $metadataJson = CanonicalJson::encode($buildMetadata);
    $files[ReleaseIdentity::METADATA_FILE] = [
        'sha256' => hash('sha256', $metadataJson),
        'size' => strlen($metadataJson),
        'mode' => 0644,
    ];
    $contents[ReleaseIdentity::METADATA_FILE] = $metadataJson;
    ksort($files, SORT_STRING);
    ksort($contents, SORT_STRING);
    $manifest = [
        'product' => ReleaseIdentity::PRODUCT,
        'app_version' => $appVersion,
        'schema_version' => $schemaVersion,
        'min_app_version' => $minimumVersion,
        'manifest_digest' => $manifestDigest,
        'source_manifest_digest' => $manifestDigest,
        'tag' => $releaseTag,
        'trust_level' => $trustLevel,
        'legacy_source_release_sha256' => $legacySourceReleaseSha256,
        'mandatory_gate_evidence_sha256' => $releaseGateSha256,
        'signing_key_id' => $keyId,
        'signing_key_fingerprint' => $signingKeyFingerprint,
        'build' => $buildMetadata,
        'files' => $files,
        'migrations' => $migrations,
        'migration_manifest' => $migrationManifest,
    ];
    $manifestJson = CanonicalJson::encode($manifest);
    if (strlen($manifestJson) > $maxManifestBytes) {
        throw new RuntimeException('Canonical manifest превышает update limit');
    }

    $payload = new ZipArchive();
    if ($payload->open($payloadPath, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        throw new RuntimeException('Cannot create payload ZIP');
    }
    try {
        if (!$payload->addFromString('update.json', $manifestJson)) {
            throw new RuntimeException('Cannot add update.json');
        }
        $setZipEntryMetadata($payload, 'update.json', 0644);
        foreach ($contents as $relative => $content) {
            if (!$payload->addFromString($relative, $content)) {
                throw new RuntimeException('Cannot add payload file: ' . $relative);
            }
            $setZipEntryMetadata($payload, $relative, (int) $files[$relative]['mode']);
        }
        if (!$payload->close()) {
            throw new RuntimeException('Cannot close payload ZIP');
        }
    } catch (Throwable $exception) {
        try {
            if (!$payload->close()) {
                throw new RuntimeException('Cannot close failed payload ZIP');
            }
        } catch (Throwable $closeException) {
            throw new RuntimeException($closeException->getMessage(), 0, $exception);
        }
        throw $exception;
    }

    $payloadCheck = new ZipArchive();
    if ($payloadCheck->open($payloadPath) !== true) {
        throw new RuntimeException('Cannot reopen payload ZIP');
    }
    try {
        if ($payloadCheck->numFiles !== count($files) + 1) {
            throw new RuntimeException('Payload entry count self-check failed');
        }
        $checkedTotal = 0;
        $checkedCompressed = 0;
        for ($index = 0; $index < $payloadCheck->numFiles; $index++) {
            $stat = $payloadCheck->statIndex($index);
            if (!is_array($stat)) {
                throw new RuntimeException('Cannot read payload ZIP stat during self-check');
            }
            $size = (int) ($stat['size'] ?? -1);
            $compressed = (int) ($stat['comp_size'] ?? -1);
            if (
                $size < 0
                || $compressed < 0
                || $size > $maxIndividualBytes
                || ($size > 0 && $size / max(1, $compressed) > $maxCompressionRatio)
            ) {
                throw new RuntimeException('Payload ZIP individual budget self-check failed');
            }
            $checkedTotal += $size;
            $checkedCompressed += $compressed;
        }
        if (
            $checkedTotal > $maxTotalBytes
            || ($checkedTotal > 0 && $checkedTotal / max(1, $checkedCompressed) > $maxCompressionRatio)
        ) {
            throw new RuntimeException('Payload ZIP total budget self-check failed');
        }
        $manifestBytes = $payloadCheck->getFromName('update.json');
        if ($manifestBytes === false) {
            throw new RuntimeException('Cannot read payload manifest during self-check');
        }
        $decodedManifest = json_decode($manifestBytes, true, 128, JSON_THROW_ON_ERROR);
        if (!is_array($decodedManifest) || !hash_equals(CanonicalJson::encode($manifest), CanonicalJson::encode($decodedManifest))) {
            throw new RuntimeException('Payload manifest self-check failed');
        }
        foreach ($files as $relative => $spec) {
            $stored = $payloadCheck->getFromName($relative);
            if ($stored === false || strlen($stored) !== $spec['size'] || !hash_equals($spec['sha256'], hash('sha256', $stored))) {
                throw new RuntimeException('Payload hash self-check failed: ' . $relative);
            }
        }
    } finally {
        if (!$payloadCheck->close()) {
            throw new RuntimeException('Cannot close payload self-check');
        }
    }

    $payloadDigest = hash_file('sha256', $payloadPath);
    if ($payloadDigest === false) {
        throw new RuntimeException('Cannot hash payload ZIP');
    }
    $release = [
        'schema' => 2,
        'product' => ReleaseIdentity::PRODUCT,
        'app_version' => $appVersion,
        'schema_version' => $schemaVersion,
        'key_id' => $keyId,
        'signing_key_id' => $keyId,
        'signing_key_fingerprint' => $signingKeyFingerprint,
        'trust_level' => $trustLevel,
        'tag' => $releaseTag,
        'issued_at' => $buildTimestamp,
        'commit_sha' => $commitSha,
        'tree_hash' => $treeHash,
        'archive_sha256' => $payloadDigest,
        'payload_sha256' => $payloadDigest,
        'manifest_digest' => $manifestDigest,
        'source_manifest_digest' => $manifestDigest,
        'legacy_source_release_sha256' => $legacySourceReleaseSha256,
        'mandatory_manifest_sha256' => $mandatoryManifestSha256,
        'release_gate_sha256' => $releaseGateSha256,
        'mandatory_gate_evidence_sha256' => $releaseGateSha256,
        'migration_manifest' => $migrationManifest,
        'build' => $buildMetadata,
        'manifest' => $manifest,
    ];
    $signature = ReleaseSignature::sign($release, $privateKeyFile);

    $package = new ZipArchive();
    if ($package->open($packagePath, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        throw new RuntimeException('Cannot create signed update package');
    }
    try {
        if (!$package->addFromString('release.json', CanonicalJson::encode($release))) {
            throw new RuntimeException('Cannot add release.json');
        }
        if (!$package->addFromString('release.sig', $signature)) {
            throw new RuntimeException('Cannot add release.sig');
        }
        if (!$package->addFile($payloadPath, 'payload.zip')) {
            throw new RuntimeException('Cannot add payload.zip');
        }
        foreach (['release.json', 'release.sig', 'payload.zip'] as $entry) {
            $setZipEntryMetadata($package, $entry, 0644);
            if (!$package->setCompressionName($entry, ZipArchive::CM_STORE)) {
                throw new RuntimeException('Cannot set deterministic STORE compression: ' . $entry);
            }
        }
        if (!$package->close()) {
            throw new RuntimeException('Cannot close signed update package');
        }
    } catch (Throwable $exception) {
        try {
            if (!$package->close()) {
                throw new RuntimeException('Cannot close failed signed update package');
            }
        } catch (Throwable $closeException) {
            throw new RuntimeException($closeException->getMessage(), 0, $exception);
        }
        throw $exception;
    }
    $packageBytes = filesize($packagePath);
    if ($packageBytes === false || $packageBytes < 1 || $packageBytes > $maxPackageBytes) {
        throw new RuntimeException('Signed update package превышает default upload limit');
    }

    $packageCheck = new ZipArchive();
    if ($packageCheck->open($packagePath) !== true) {
        throw new RuntimeException('Cannot reopen signed update package');
    }
    try {
        if ($packageCheck->numFiles !== 3) {
            throw new RuntimeException('Signed package entry count self-check failed');
        }
        $releaseCheckBytes = $packageCheck->getFromName('release.json');
        $signatureCheck = $packageCheck->getFromName('release.sig');
        $payloadCheckBytes = $packageCheck->getFromName('payload.zip');
        if ($releaseCheckBytes === false || $signatureCheck === false || $payloadCheckBytes === false) {
            throw new RuntimeException('Cannot read signed package entries during self-check');
        }
        $releaseCheck = json_decode($releaseCheckBytes, true, 128, JSON_THROW_ON_ERROR);
        if (!is_array($releaseCheck) || !hash_equals(CanonicalJson::encode($release), CanonicalJson::encode($releaseCheck))) {
            throw new RuntimeException('Release envelope self-check failed');
        }
        if (!hash_equals($payloadDigest, hash('sha256', $payloadCheckBytes))) {
            throw new RuntimeException('Archive digest self-check failed');
        }
        $rawSignature = base64_decode($signatureCheck, true);
        $publicKey = ReleaseSignature::publicKeyFromPrivateFile($privateKeyFile);
        if ($rawSignature === false || !sodium_crypto_sign_verify_detached($rawSignature, ReleaseSignature::message($releaseCheck), $publicKey)) {
            throw new RuntimeException('Ed25519 signature self-check failed');
        }
    } finally {
        if (!$packageCheck->close()) {
            throw new RuntimeException('Cannot close package self-check');
        }
    }

    if (!unlink($payloadPath)) {
        throw new RuntimeException('Payload temp cleanup failed before publish');
    }
    if (!rename($packagePath, $output)) {
        throw new RuntimeException('Cannot atomically publish signed update package');
    }
    echo $output . PHP_EOL;
    echo 'App ' . $appVersion . '; schema ' . $schemaVersion . '; manifest ' . $manifestDigest . '; package SHA-256 ' . hash_file('sha256', $output) . PHP_EOL;
} catch (Throwable $exception) {
    foreach ([$payloadPath, $packagePath] as $temporary) {
        if (is_file($temporary) && !is_link($temporary)) {
            @unlink($temporary);
        }
    }
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}
