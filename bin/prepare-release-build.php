<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/src/Release/ReleaseIdentity.php';
require BASE_PATH . '/src/Release/GitTreeIdentity.php';
require BASE_PATH . '/src/Release/ReleaseGateContract.php';

use Vpn\Cabinet\Release\GitTreeIdentity;
use Vpn\Cabinet\Release\ReleaseGateContract;
use Vpn\Cabinet\Release\ReleaseIdentity;

$evidencePath = $argv[1] ?? '';
$outputPath = $argv[2] ?? '';
$releaseName = $argv[3] ?? '';
if ($evidencePath === '' || $outputPath === '' || $releaseName === '') {
    fwrite(STDERR, "Usage: php bin/prepare-release-build.php build/release-gate.json build/release-build.json v0.4.0\n");
    exit(2);
}
$evidencePath = str_starts_with($evidencePath, '/') ? $evidencePath : BASE_PATH . '/' . $evidencePath;
$outputPath = str_starts_with($outputPath, '/') ? $outputPath : BASE_PATH . '/' . $outputPath;

try {
    $git = GitTreeIdentity::capture(BASE_PATH);
    $release = new ReleaseIdentity(BASE_PATH);
    $tagCommitSha = GitTreeIdentity::assertReleaseTag(BASE_PATH, $releaseName, $release->appVersion());
    $mandatoryManifestSha256 = hash_file('sha256', BASE_PATH . '/tests/mandatory-suites.json');
    if (!is_string($mandatoryManifestSha256)) {
        throw new RuntimeException('Cannot hash mandatory suite manifest.');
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
        'release' => $releaseName,
        'commit_sha' => $git['commit_sha'],
        'tested_commit_sha' => $git['commit_sha'],
        'tag_commit_sha' => $tagCommitSha,
        'build_commit_sha' => $git['commit_sha'],
        'release_manifest_commit_sha' => $git['commit_sha'],
        'tree_hash' => $git['tree_hash'],
        'clean_tree' => $git['clean_tree'],
        'app_version' => $release->appVersion(),
        'schema_version' => $release->schemaVersion(),
        'mandatory_manifest_sha256' => $mandatoryManifestSha256,
        'legacy_release_sha256' => (string) ($mandatoryManifest['release']['legacy_archive_sha256'] ?? ''),
        'expected_cell_ids' => array_column(ReleaseGateContract::expectedCells($mandatoryManifest), 'cell_id'),
    ];
    $evidence = ReleaseGateContract::loadEvidence($evidencePath);
    ReleaseGateContract::assertBuildAllowed($evidence, $identity);
    $evidenceSha256 = hash_file('sha256', $evidencePath);
    if (!is_string($evidenceSha256)) {
        throw new RuntimeException('Cannot hash canonical release-gate evidence.');
    }
    $plan = $identity + [
        'schema' => 1,
        'release_gate_sha256' => $evidenceSha256,
        'prepared_at' => gmdate(DATE_ATOM),
        'status' => 'PASS',
    ];
    $directory = dirname($outputPath);
    if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
        throw new RuntimeException('Cannot create release build-plan directory.');
    }
    if (file_put_contents(
        $outputPath,
        json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        LOCK_EX,
    ) === false) {
        throw new RuntimeException('Cannot write release build plan.');
    }
    echo 'RELEASE_BUILD_AUTHORIZED ' . $outputPath . PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, 'RELEASE_BUILD_BLOCKED ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
