<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Vpn\Cabinet\Release\GitTreeIdentity;
use Vpn\Cabinet\Release\ReleaseGateContract;
use Vpn\Cabinet\Release\ReleaseIdentity;
use Vpn\Cabinet\Tests\Framework\MandatorySuiteManifest;

$reportsDirectory = BASE_PATH . '/build/collected';
$outputPath = BASE_PATH . '/build/release-gate.json';
$releaseName = '';
$expectedCommit = '';
$tagCommit = '';
$buildCommit = '';
$releaseManifestCommit = '';
foreach (array_slice($argv, 1) as $argument) {
    [$name, $value] = array_pad(explode('=', $argument, 2), 2, '');
    switch ($name) {
        case '--reports-dir':
            $reportsDirectory = str_starts_with($value, '/') ? $value : BASE_PATH . '/' . $value;
            break;
        case '--output':
            $outputPath = str_starts_with($value, '/') ? $value : BASE_PATH . '/' . $value;
            break;
        case '--release':
            $releaseName = $value;
            break;
        case '--expected-commit':
            $expectedCommit = $value;
            break;
        case '--tag-commit':
            $tagCommit = $value;
            break;
        case '--build-commit':
            $buildCommit = $value;
            break;
        case '--release-manifest-commit':
            $releaseManifestCommit = $value;
            break;
        default:
            fwrite(STDERR, 'Unknown collector argument: ' . $argument . PHP_EOL);
            exit(2);
    }
}

$manifest = MandatorySuiteManifest::load();
$git = GitTreeIdentity::capture(BASE_PATH);
$identity = new ReleaseIdentity(BASE_PATH);
$expectedCommit = $expectedCommit !== '' ? $expectedCommit : $git['commit_sha'];
$tagCommit = $tagCommit !== '' ? $tagCommit : $expectedCommit;
$buildCommit = $buildCommit !== '' ? $buildCommit : $expectedCommit;
$releaseManifestCommit = $releaseManifestCommit !== '' ? $releaseManifestCommit : $expectedCommit;
$releaseName = $releaseName !== '' ? $releaseName : 'v' . $identity->appVersion();

$reports = [];
$collectionErrors = [];
if (!is_dir($reportsDirectory)) {
    $collectionErrors[] = 'Reports directory is missing: ' . $reportsDirectory;
} else {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($reportsDirectory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY,
    );
    foreach ($iterator as $file) {
        if (!$file->isFile() || preg_match('/^release-gate-(?:sqlite|mysql)\.json$/D', $file->getFilename()) !== 1) {
            continue;
        }
        try {
            $report = json_decode((string) file_get_contents($file->getPathname()), true, 256, JSON_THROW_ON_ERROR);
            if (!is_array($report)) {
                throw new RuntimeException('Report root is not an object.');
            }
            $reportSha256 = hash_file('sha256', $file->getPathname());
            if (!is_string($reportSha256)) {
                throw new RuntimeException('Cannot hash report.');
            }
            $report['_report_sha256'] = $reportSha256;
            $reports[] = $report;
        } catch (Throwable $exception) {
            $collectionErrors[] = $file->getPathname() . ': ' . $exception->getMessage();
        }
    }
}

$expected = [
    'release' => $releaseName,
    'commit_sha' => $expectedCommit,
    'tested_commit_sha' => $expectedCommit,
    'tag_commit_sha' => $tagCommit,
    'build_commit_sha' => $buildCommit,
    'release_manifest_commit_sha' => $releaseManifestCommit,
    'tree_hash' => $git['tree_hash'],
    'clean_tree' => $git['clean_tree'] && hash_equals($git['commit_sha'], $expectedCommit),
    'app_version' => $identity->appVersion(),
    'schema_version' => $identity->schemaVersion(),
    'mandatory_manifest_sha256' => hash_file('sha256', MandatorySuiteManifest::PATH),
    'fixture_release_sha256' => (string) MandatorySuiteManifest::release($manifest)['legacy_archive_sha256'],
];
$evidence = ReleaseGateContract::evaluate($manifest, $reports, $expected);
if ($collectionErrors !== [] || $expected['clean_tree'] !== true) {
    if ($expected['clean_tree'] !== true) {
        $collectionErrors[] = 'Collector checkout is dirty or does not match expected commit.';
    }
    $evidence['errors'] = array_values(array_merge((array) $evidence['errors'], $collectionErrors));
    $evidence['total_fail'] = (int) $evidence['total_fail'] + count($collectionErrors);
    $evidence['gate_status'] = 'FAIL';
}

$outputDirectory = dirname($outputPath);
if (!is_dir($outputDirectory) && !mkdir($outputDirectory, 0770, true) && !is_dir($outputDirectory)) {
    throw new RuntimeException('Cannot create canonical evidence directory.');
}
if (file_put_contents(
    $outputPath,
    json_encode($evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
    LOCK_EX,
) === false) {
    throw new RuntimeException('Cannot write canonical release-gate evidence.');
}

if ($evidence['gate_status'] === 'PASS') {
    echo 'RELEASE_GATE_PASS ' . $outputPath . PHP_EOL;
    exit(0);
}
fwrite(STDERR, 'RELEASE_GATE_FAIL ' . implode(' | ', (array) $evidence['errors']) . PHP_EOL);
exit(1);
