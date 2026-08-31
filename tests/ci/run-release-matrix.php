<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Vpn\Cabinet\Release\GitTreeIdentity;
use Vpn\Cabinet\Release\ReleaseIdentity;
use Vpn\Cabinet\Tests\Framework\MandatorySuiteManifest;

$manifest = MandatorySuiteManifest::load();
$reportDirectory = BASE_PATH . '/build/reports';
$gateStarted = microtime(true);
$gateStartedAt = gmdate(DATE_ATOM);
$matrixReportRoot = 'build/reports/matrix-run-' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(3));
$releaseName = trim((string) (getenv('RELEASE_NAME') ?: 'v' . trim((string) file_get_contents(BASE_PATH . '/VERSION'))));

$findExecutable = static function (string $candidate): ?string {
    if (str_contains($candidate, '/')) {
        $canonical = realpath($candidate);
        return $canonical !== false && is_executable($canonical) ? $canonical : null;
    }
    foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
        if ($directory === '') {
            continue;
        }
        $path = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $candidate;
        if (is_file($path) && is_executable($path)) {
            return $path;
        }
    }
    return null;
};

/** @param list<string> $command @param array<string,string> $environment */
$run = static function (array $command, array $environment): int {
    $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, BASE_PATH, $environment);
    if (!is_resource($process)) {
        fwrite(STDERR, 'Cannot start matrix command: ' . implode(' ', $command) . PHP_EOL);
        return 127;
    }
    return proc_close($process);
};

$baseEnvironment = getenv();
if (!is_array($baseEnvironment)) {
    $baseEnvironment = [];
}
$baseEnvironment = array_filter($baseEnvironment, 'is_string');
$binaries = [];
$configurationErrors = [];
foreach (MandatorySuiteManifest::supportedPhp($manifest) as $version) {
    $variable = 'TEST_PHP_' . str_replace('.', '', $version) . '_BINARY';
    $configured = trim((string) (getenv($variable) ?: ''));
    $compactVersion = str_replace('.', '', $version);
    $candidates = $configured !== '' ? [$configured] : [
        'php' . $version,
        'php' . $compactVersion,
        '/opt/homebrew/opt/php@' . $version . '/bin/php',
        '/usr/local/opt/php@' . $version . '/bin/php',
        '/private/tmp/php-vpn-' . $compactVersion . '/php',
        '/private/tmp/php-vpn-' . $compactVersion . '/bin/php',
        'php',
    ];
    $binary = null;
    foreach ($candidates as $candidate) {
        $candidateBinary = $findExecutable($candidate);
        if ($candidateBinary === null) {
            continue;
        }
        $probe = proc_open(
            [$candidateBinary, '-r', 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            BASE_PATH,
        );
        if (!is_resource($probe)) {
            continue;
        }
        fclose($pipes[0]);
        $actual = trim((string) stream_get_contents($pipes[1]));
        $error = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($probe);
        if ($exitCode === 0 && $actual === $version) {
            $binary = $candidateBinary;
            break;
        }
        if ($configured !== '') {
            $configurationErrors[] = $variable . ' resolved to PHP ' . ($actual !== '' ? $actual : 'unknown')
                . ($error !== '' ? ': ' . $error : '');
        }
    }
    if ($binary === null) {
        $configurationErrors[] = 'PHP ' . $version . ' CLI binary is mandatory and was not discovered.';
    } else {
        $binaries[$version] = $binary;
    }
}

$cells = [];
foreach ($binaries as $version => $binary) {
    $phpId = str_replace('.', '', $version);
    $sqliteStarted = microtime(true);
    $sqliteEnvironment = array_replace($baseEnvironment, [
        'TEST_PHP_BINARY' => $binary,
        'TEST_RELEASE_REPORT_DIR' => $matrixReportRoot . '/php' . $phpId . '-sqlite',
    ]);
    $sqliteExit = $run(['bash', 'tests/ci/run-sqlite.sh'], $sqliteEnvironment);
    $cells[] = [
        'cell_id' => 'php' . $phpId . '-sqlite',
        'php' => $version,
        'target' => 'sqlite',
        'database' => null,
        'exit_code' => $sqliteExit,
        'duration' => round(microtime(true) - $sqliteStarted, 6),
        'status' => $sqliteExit === 0 ? 'PASS' : 'FAIL',
    ];
    foreach ($manifest['database_matrix'] as $database) {
        $databaseStarted = microtime(true);
        $databaseEnvironment = array_replace($baseEnvironment, [
            'TEST_PHP_BINARY' => $binary,
            'TEST_RELEASE_REPORT_DIR' => $matrixReportRoot . '/php' . $phpId . '-' . $database['name'],
        ]);
        $databaseExit = $run(
            ['bash', 'tests/ci/run-database-compose.sh', $database['name']],
            $databaseEnvironment,
        );
        $cells[] = [
            'cell_id' => 'php' . $phpId . '-' . $database['name'] . '-' . $database['version'],
            'php' => $version,
            'target' => 'mysql',
            'database' => $database['name'],
            'exit_code' => $databaseExit,
            'duration' => round(microtime(true) - $databaseStarted, 6),
            'status' => $databaseExit === 0 ? 'PASS' : 'FAIL',
        ];
    }
}

$collectorExit = 127;
if ($binaries !== []) {
    $collectorBinary = (string) reset($binaries);
    $collectorExit = $run([
        $collectorBinary,
        'tests/ci/collect-release-gate.php',
        '--reports-dir=' . $matrixReportRoot,
        '--output=build/release-gate.json',
        '--release=' . $releaseName,
    ], $baseEnvironment);
}

$gitIdentity = null;
try {
    $gitIdentity = GitTreeIdentity::capture(BASE_PATH);
} catch (Throwable $exception) {
    $configurationErrors[] = 'Git release identity unavailable: ' . $exception->getMessage();
}
$releaseIdentity = new ReleaseIdentity(BASE_PATH);
$commitSha = (string) ($gitIdentity['commit_sha'] ?? str_repeat('0', 40));
$passed = $configurationErrors === []
    && count($cells) === count(MandatorySuiteManifest::expectedCells($manifest))
    && !in_array('FAIL', array_column($cells, 'status'), true)
    && $collectorExit === 0;
$summary = [
    'schema' => 1,
    'release' => $releaseName,
    'commit_sha' => $commitSha,
    'tested_commit_sha' => $commitSha,
    'tag_commit_sha' => $commitSha,
    'build_commit_sha' => $commitSha,
    'release_manifest_commit_sha' => $commitSha,
    'tree_hash' => (string) ($gitIdentity['tree_hash'] ?? str_repeat('0', 40)),
    'clean_tree' => (bool) ($gitIdentity['clean_tree'] ?? false),
    'app_version' => $releaseIdentity->appVersion(),
    'schema_version' => $releaseIdentity->schemaVersion(),
    'mandatory_manifest_sha256' => hash_file('sha256', MandatorySuiteManifest::PATH),
    'release_manifest_digest' => null,
    'php_version' => PHP_VERSION,
    'db_engine' => 'matrix',
    'db_version' => 'matrix',
    'fixture_release_sha256' => (string) MandatorySuiteManifest::release($manifest)['legacy_archive_sha256'],
    'started_at' => $gateStartedAt,
    'completed_at' => gmdate(DATE_ATOM),
    'manifest' => [
        'path' => 'tests/mandatory-suites.json',
        'sha256' => hash_file('sha256', MandatorySuiteManifest::PATH),
    ],
    'php_binaries' => $binaries,
    'configuration_errors' => $configurationErrors,
    'cells' => $cells,
    'collector_exit_code' => $collectorExit,
    'duration' => round(microtime(true) - $gateStarted, 6),
    'status' => $passed ? 'PASS' : 'FAIL',
];
if (!is_dir($reportDirectory) && !mkdir($reportDirectory, 0770, true) && !is_dir($reportDirectory)) {
    throw new RuntimeException('Cannot create matrix report directory.');
}
file_put_contents(
    $reportDirectory . '/release-matrix.json',
    json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
    LOCK_EX,
);
$lines = [
    'VPN Cabinet full local release matrix',
    'Manifest: tests/mandatory-suites.json sha256=' . $summary['mandatory_manifest_sha256'],
];
foreach ($configurationErrors as $error) {
    $lines[] = '[FAIL] configuration - ' . $error;
}
foreach ($cells as $cell) {
    $lines[] = sprintf(
        '[%s] PHP %s / %s%s (%.3fs)',
        $cell['status'],
        $cell['php'],
        $cell['target'],
        $cell['database'] !== null ? ' / ' . $cell['database'] : '',
        $cell['duration'],
    );
}
$lines[] = 'Canonical evidence: build/release-gate.json collector_exit=' . $collectorExit;
$lines[] = 'RESULT: ' . $summary['status'];
$lines[] = $passed ? 'RELEASE_GATE_PASS' : 'RELEASE_GATE_FAIL';
$human = implode(PHP_EOL, $lines) . PHP_EOL;
file_put_contents($reportDirectory . '/release-matrix.txt', $human, LOCK_EX);
echo PHP_EOL . $human;
exit($passed ? 0 : 1);
