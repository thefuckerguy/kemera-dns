<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}
if (!extension_loaded('zip')) {
    fwrite(STDERR, "PHP ext-zip is required\n");
    exit(1);
}

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/src/Release/ReleaseIdentity.php';
require BASE_PATH . '/src/Release/GitTreeIdentity.php';
require BASE_PATH . '/src/Release/ReleaseGateContract.php';

use Vpn\Cabinet\Release\GitTreeIdentity;
use Vpn\Cabinet\Release\ReleaseGateContract;
use Vpn\Cabinet\Release\ReleaseIdentity;

$evidencePath = $argv[1] ?? '';
$planPath = $argv[2] ?? '';
$artifactPath = $argv[3] ?? '';
$outputPath = $argv[4] ?? '';
$releaseTag = $argv[5] ?? (string) (getenv('RELEASE_TAG') ?: '');
if ($evidencePath === '' || $planPath === '' || $artifactPath === '' || $outputPath === '') {
    fwrite(STDERR, "Usage: php bin/verify-release-artifact.php release-gate.json release-build.json artifact.zip release-manifest.json v0.4.0-prod\n");
    exit(2);
}
$absolute = static fn (string $path): string => str_starts_with($path, '/') ? $path : BASE_PATH . '/' . $path;
$evidencePath = $absolute($evidencePath);
$planPath = $absolute($planPath);
$artifactPath = $absolute($artifactPath);
$outputPath = $absolute($outputPath);

try {
    $git = GitTreeIdentity::capture(BASE_PATH);
    $identityReader = new ReleaseIdentity(BASE_PATH);
    $releaseTag = $releaseTag !== '' ? $releaseTag : 'v' . $identityReader->appVersion();
    $tagCommitSha = GitTreeIdentity::assertReleaseTag(
        BASE_PATH,
        $releaseTag,
        $identityReader->appVersion(),
    );
    $mandatoryManifestSha256 = hash_file('sha256', BASE_PATH . '/tests/mandatory-suites.json');
    $evidenceSha256 = hash_file('sha256', $evidencePath);
    if (!is_string($mandatoryManifestSha256) || !is_string($evidenceSha256)) {
        throw new RuntimeException('Cannot hash release inputs.');
    }
    $mandatoryManifest = json_decode(
        (string) file_get_contents(BASE_PATH . '/tests/mandatory-suites.json'),
        true,
        128,
        JSON_THROW_ON_ERROR,
    );
    if (!is_array($mandatoryManifest)) {
        throw new RuntimeException('Mandatory suite manifest is invalid.');
    }
    $identity = [
        'release' => $releaseTag,
        'commit_sha' => $git['commit_sha'],
        'tested_commit_sha' => $git['commit_sha'],
        'tag_commit_sha' => $tagCommitSha,
        'build_commit_sha' => $git['commit_sha'],
        'release_manifest_commit_sha' => $git['commit_sha'],
        'tree_hash' => $git['tree_hash'],
        'clean_tree' => $git['clean_tree'],
        'app_version' => $identityReader->appVersion(),
        'schema_version' => $identityReader->schemaVersion(),
        'mandatory_manifest_sha256' => $mandatoryManifestSha256,
        'legacy_release_sha256' => (string) ($mandatoryManifest['release']['legacy_archive_sha256'] ?? ''),
        'expected_cell_ids' => array_column(ReleaseGateContract::expectedCells($mandatoryManifest), 'cell_id'),
    ];
    $evidence = ReleaseGateContract::loadEvidence($evidencePath);
    ReleaseGateContract::assertBuildAllowed($evidence, $identity);
    $plan = json_decode((string) file_get_contents($planPath), true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($plan) || ($plan['status'] ?? null) !== 'PASS') {
        throw new RuntimeException('Release build plan is missing or not PASS.');
    }
    foreach (['release', 'commit_sha', 'tested_commit_sha', 'tag_commit_sha', 'build_commit_sha', 'release_manifest_commit_sha', 'tree_hash', 'app_version', 'schema_version', 'mandatory_manifest_sha256'] as $field) {
        if (!hash_equals((string) $identity[$field], (string) ($plan[$field] ?? ''))) {
            throw new RuntimeException('Release build plan identity mismatch: ' . $field);
        }
    }
    if (!hash_equals($evidenceSha256, (string) ($plan['release_gate_sha256'] ?? ''))) {
        throw new RuntimeException('Release build plan references different gate evidence.');
    }

    $archive = new ZipArchive();
    if ($archive->open($artifactPath) !== true) {
        throw new RuntimeException('Cannot open signed release artifact.');
    }
    try {
        $releaseJson = $archive->getFromName('release.json');
        if (!is_string($releaseJson)) {
            throw new RuntimeException('Signed artifact has no release.json.');
        }
    } finally {
        $archive->close();
    }
    $releaseManifest = json_decode($releaseJson, true, 256, JSON_THROW_ON_ERROR);
    if (!is_array($releaseManifest) || !is_array($releaseManifest['build'] ?? null)) {
        throw new RuntimeException('Signed release manifest is invalid.');
    }
    foreach (['tag', 'payload_sha256', 'source_manifest_digest', 'migration_manifest', 'legacy_source_release_sha256', 'mandatory_gate_evidence_sha256', 'signing_key_id', 'signing_key_fingerprint', 'trust_level'] as $field) {
        if (!array_key_exists($field, $releaseManifest)) {
            throw new RuntimeException('Signed release manifest is missing production field: ' . $field);
        }
    }
    if (
        ($releaseManifest['trust_level'] ?? null) !== 'production'
        || !hash_equals($releaseTag, (string) $releaseManifest['tag'])
        || !hash_equals((string) $releaseManifest['payload_sha256'], (string) ($releaseManifest['archive_sha256'] ?? ''))
        || !hash_equals((string) $releaseManifest['source_manifest_digest'], (string) ($releaseManifest['manifest_digest'] ?? ''))
        || !hash_equals((string) $releaseManifest['signing_key_id'], (string) ($releaseManifest['key_id'] ?? ''))
    ) {
        throw new RuntimeException('Signed release production identity aliases mismatch.');
    }
    foreach (['commit_sha', 'tree_hash', 'mandatory_manifest_sha256'] as $field) {
        if (
            !hash_equals((string) $identity[$field], (string) ($releaseManifest[$field] ?? ''))
            || !hash_equals((string) $identity[$field], (string) ($releaseManifest['build'][$field] ?? ''))
        ) {
            throw new RuntimeException('Signed release identity mismatch: ' . $field);
        }
    }
    if (
        !hash_equals($evidenceSha256, (string) ($releaseManifest['release_gate_sha256'] ?? ''))
        || !hash_equals($evidenceSha256, (string) ($releaseManifest['mandatory_gate_evidence_sha256'] ?? ''))
    ) {
        throw new RuntimeException('Signed release references different gate evidence.');
    }
    if (($releaseManifest['build']['test_build'] ?? null) !== false || ($releaseManifest['build']['clean_tree'] ?? null) !== true) {
        throw new RuntimeException('Signed production artifact is marked test/dirty.');
    }
    if (!hash_equals((string) $evidence['release_manifest_commit_sha'], (string) $releaseManifest['commit_sha'])) {
        throw new RuntimeException('Tested SHA differs from signed release-manifest SHA.');
    }
    $directory = dirname($outputPath);
    if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
        throw new RuntimeException('Cannot create release-manifest output directory.');
    }
    if (file_put_contents(
        $outputPath,
        json_encode($releaseManifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        LOCK_EX,
    ) === false) {
        throw new RuntimeException('Cannot write verified release manifest.');
    }
    echo 'RELEASE_ARTIFACT_VERIFIED ' . hash_file('sha256', $artifactPath) . PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, 'RELEASE_ARTIFACT_BLOCKED ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
