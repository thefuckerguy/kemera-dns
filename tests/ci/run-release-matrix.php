<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Vpn\Cabinet\Tests\Framework\MandatorySuiteManifest;

$manifest = MandatorySuiteManifest::load();
$root = BASE_PATH;
$reportDirectory = $root . '/build/reports';
$gateStarted = microtime(true);

/** @return ?string */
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
$binaries = [];
$binaryErrors = [];
foreach (MandatorySuiteManifest::supportedPhp($manifest) as $version) {
    $variable = 'TEST_PHP_' . str_replace('.', '', $version) . '_BINARY';
    $configured = trim((string) (getenv($variable) ?: ''));
    $candidates = $configured !== ''
        ? [$configured]
        : ['php' . $version, 'php' . str_replace('.', '', $version), 'php'];
    $binary = null;
    foreach ($candidates as $candidate) {
        $binary = $findExecutable($candidate);
        if ($binary === null) {
            continue;
        }
        $probe = proc_open(
            [$binary, '-r', 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
        );
        if (!is_resource($probe)) {
            $binary = null;
            continue;
        }
        fclose($pipes[0]);
        $actual = trim((string) stream_get_contents($pipes[1]));
        $error = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($probe);
        if ($exitCode === 0 && $actual === $version) {
            break;
        }
        $binaryErrors[] = $variable . ' resolved to PHP ' . ($actual !== '' ? $actual : 'unknown')
            . ($error !== '' ? ': ' . $error : '');
        $binary = null;
    }
    if ($binary === null) {
        $binaryErrors[] = 'Set ' . $variable . ' to a PHP ' . $version . ' CLI binary.';
    } else {
        $binaries[$version] = $binary;
    }
}

$cells = [];
if ($binaryErrors === []) {
    foreach ($binaries as $version => $binary) {
        $sqliteStarted = microtime(true);
        $sqliteEnvironment = array_replace($baseEnvironment, [
            'TEST_PHP_BINARY' => $binary,
            'TEST_RELEASE_REPORT_DIR' => 'build/reports/matrix/php' . str_replace('.', '', $version) . '-sqlite',
        ]);
        $sqliteExit = $run(['bash', 'tests/ci/run-sqlite.sh'], $sqliteEnvironment);
        $cells[] = [
            'php' => $version,
            'target' => 'sqlite',
            'database' => null,
            'exit_code' => $sqliteExit,
            'duration' => round(microtime(true) - $sqliteStarted, 6),
            'status' => $sqliteExit === 0 ? 'passed' : 'failed',
        ];
        foreach ($manifest['database_matrix'] as $database) {
            $databaseStarted = microtime(true);
            $databaseEnvironment = array_replace($baseEnvironment, [
                'TEST_PHP_BINARY' => $binary,
                'TEST_RELEASE_REPORT_DIR' => 'build/reports/matrix/php' . str_replace('.', '', $version) . '-' . $database['name'],
            ]);
            $databaseExit = $run(
                ['bash', 'tests/ci/run-database-compose.sh', $database['name']],
                $databaseEnvironment,
            );
            $cells[] = [
                'php' => $version,
                'target' => 'mysql',
                'database' => $database['name'],
                'exit_code' => $databaseExit,
                'duration' => round(microtime(true) - $databaseStarted, 6),
                'status' => $databaseExit === 0 ? 'passed' : 'failed',
            ];
        }
    }
}

$passed = $binaryErrors === [] && !in_array('failed', array_column($cells, 'status'), true);
$summary = [
    'schema' => 1,
    'generated_at' => gmdate(DATE_ATOM),
    'manifest' => [
        'path' => 'tests/mandatory-suites.json',
        'sha256' => hash_file('sha256', MandatorySuiteManifest::PATH),
    ],
    'php_binaries' => $binaries,
    'configuration_errors' => $binaryErrors,
    'cells' => $cells,
    'duration' => round(microtime(true) - $gateStarted, 6),
    'status' => $passed ? 'passed' : 'failed',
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
    'Manifest: tests/mandatory-suites.json sha256=' . $summary['manifest']['sha256'],
];
foreach ($binaryErrors as $error) {
    $lines[] = '[FAILED] configuration - ' . $error;
}
foreach ($cells as $cell) {
    $lines[] = sprintf(
        '[%s] PHP %s / %s%s (%.3fs)',
        strtoupper($cell['status']),
        $cell['php'],
        $cell['target'],
        $cell['database'] !== null ? ' / ' . $cell['database'] : '',
        $cell['duration'],
    );
}
$lines[] = 'RESULT: ' . strtoupper($summary['status']);
$human = implode(PHP_EOL, $lines) . PHP_EOL;
file_put_contents($reportDirectory . '/release-matrix.txt', $human, LOCK_EX);
echo PHP_EOL . $human;
exit($passed ? 0 : 1);
