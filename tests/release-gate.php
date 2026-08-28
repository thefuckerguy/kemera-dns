<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use Vpn\Cabinet\Tests\Framework\MandatorySuiteManifest;

$target = 'all';
$reportDirectory = BASE_PATH . '/build/reports';
$printMatrix = '';
$printDatabase = '';
$listSuites = false;
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--target=')) {
        $target = substr($argument, strlen('--target='));
    } elseif (str_starts_with($argument, '--report-dir=')) {
        $candidate = substr($argument, strlen('--report-dir='));
        $reportDirectory = str_starts_with($candidate, '/') ? $candidate : BASE_PATH . '/' . $candidate;
    } elseif (str_starts_with($argument, '--print-matrix=')) {
        $printMatrix = substr($argument, strlen('--print-matrix='));
    } elseif (str_starts_with($argument, '--print-database=')) {
        $printDatabase = substr($argument, strlen('--print-database='));
    } elseif ($argument === '--list-suites') {
        $listSuites = true;
    } else {
        fwrite(STDERR, 'Unknown release-gate argument: ' . $argument . PHP_EOL);
        exit(2);
    }
}
if (!in_array($target, ['sqlite', 'mysql', 'all'], true)) {
    fwrite(STDERR, "Use --target=sqlite|mysql|all\n");
    exit(2);
}

$manifest = MandatorySuiteManifest::load();
if ($printMatrix !== '') {
    $matrix = match ($printMatrix) {
        'php' => MandatorySuiteManifest::supportedPhp($manifest),
        'database' => $manifest['database_matrix'],
        default => throw new RuntimeException('Use --print-matrix=php|database'),
    };
    echo json_encode($matrix, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
    exit(0);
}
if ($printDatabase !== '') {
    foreach ($manifest['database_matrix'] as $database) {
        if ($database['name'] !== $printDatabase) {
            continue;
        }
        echo implode("\t", [
            $database['name'],
            $database['family'],
            $database['version'],
            $database['image'],
            (string) $database['port'],
        ]) . PHP_EOL;
        exit(0);
    }
    fwrite(STDERR, 'Unknown manifest database: ' . $printDatabase . PHP_EOL);
    exit(2);
}
if ($listSuites) {
    foreach (MandatorySuiteManifest::suites($manifest) as $suite) {
        printf(
            "%s\ttargets=%s\tdomains=%s\n",
            $suite['name'],
            implode(',', $suite['targets']),
            implode(',', $suite['domains']),
        );
    }
    exit(0);
}

/**
 * @param list<string> $command
 * @return array{exit_code:int,stdout:string,stderr:string,duration:float}
 */
$runProcess = static function (array $command): array {
    $started = microtime(true);
    $process = proc_open(
        $command,
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        BASE_PATH,
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start process: ' . implode(' ', $command));
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    return [
        'exit_code' => $exitCode,
        'stdout' => is_string($stdout) ? $stdout : '',
        'stderr' => is_string($stderr) ? $stderr : '',
        'duration' => microtime(true) - $started,
    ];
};

/** @var list<array{name:string,status:string,duration:float,message:string}> $checks */
$checks = [];
$check = static function (string $name, callable $callback) use (&$checks): bool {
    $started = microtime(true);
    try {
        $message = $callback();
        $checks[] = [
            'name' => $name,
            'status' => 'passed',
            'duration' => round(microtime(true) - $started, 6),
            'message' => is_string($message) ? $message : '',
        ];
        return true;
    } catch (Throwable $exception) {
        $checks[] = [
            'name' => $name,
            'status' => 'failed',
            'duration' => round(microtime(true) - $started, 6),
            'message' => $exception::class . ': ' . $exception->getMessage(),
        ];
        return false;
    }
};

$gateStarted = microtime(true);
$selectedTargets = $target === 'all' ? ['sqlite', 'mysql'] : [$target];
$selectedSuites = [];
foreach (MandatorySuiteManifest::suites($manifest) as $suite) {
    if (array_intersect($selectedTargets, $suite['targets']) !== []) {
        $selectedSuites[] = $suite;
    }
}

$check('manifest', static fn (): string => sprintf(
    '%d mandatory suites, %d critical domains',
    count($manifest['suites']),
    count($manifest['required_domains']),
));
$check('php-runtime', static function () use ($manifest): string {
    $runtime = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
    $supported = MandatorySuiteManifest::supportedPhp($manifest);
    if (!in_array($runtime, $supported, true)) {
        throw new RuntimeException('PHP ' . $runtime . ' is outside the release matrix: ' . implode(', ', $supported));
    }
    return 'PHP ' . PHP_VERSION;
});
$check('required-extensions', static function () use ($manifest, $selectedTargets): string {
    $required = [];
    foreach ($selectedTargets as $selectedTarget) {
        $required = array_merge($required, MandatorySuiteManifest::requiredExtensions($manifest, $selectedTarget));
    }
    $required = array_values(array_unique($required));
    $missing = array_values(array_filter(
        $required,
        static fn (string $extension): bool => !MandatorySuiteManifest::extensionAvailable($extension),
    ));
    if ($missing !== []) {
        throw new RuntimeException('Missing mandatory PHP extensions/drivers: ' . implode(', ', $missing));
    }
    return implode(', ', $required);
});
$check('php-lint', static function () use ($runProcess): string {
    if (!function_exists('proc_open')) {
        throw new RuntimeException('proc_open is required for the mandatory gate.');
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(BASE_PATH, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY,
    );
    $files = [];
    foreach ($iterator as $file) {
        if (!$file->isFile() || $file->isLink() || strtolower($file->getExtension()) !== 'php') {
            continue;
        }
        $relative = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen(BASE_PATH))), '/');
        if (preg_match('#^(?:build|storage|vendor)(?:/|$)#D', $relative) === 1) {
            continue;
        }
        $files[] = $file->getPathname();
    }
    sort($files, SORT_STRING);
    if ($files === []) {
        throw new RuntimeException('No PHP files were discovered for lint.');
    }
    foreach ($files as $file) {
        $result = $runProcess([PHP_BINARY, '-d', 'error_reporting=E_ALL', '-l', $file]);
        if ($result['exit_code'] !== 0) {
            throw new RuntimeException(
                'Lint failed for ' . substr($file, strlen(BASE_PATH) + 1) . ': '
                . trim($result['stderr'] . "\n" . $result['stdout'])
            );
        }
    }
    return count($files) . ' PHP files';
});

$databaseIdentity = null;
if (in_array('mysql', $selectedTargets, true)) {
    $check('database-service', static function () use (&$databaseIdentity): string {
        if (!MandatorySuiteManifest::extensionAvailable('pdo_mysql')) {
            throw new RuntimeException('pdo_mysql is required before database service validation.');
        }
        $required = [
            'TEST_MYSQL_HOST',
            'TEST_MYSQL_DATABASE',
            'TEST_MYSQL_USERNAME',
            'TEST_MYSQL_ADMIN_USERNAME',
            'TEST_MYSQL_EXPECTED_FAMILY',
            'TEST_MYSQL_EXPECTED_VERSION',
        ];
        $missing = [];
        foreach ($required as $name) {
            $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
            if ($value === false || trim((string) $value) === '') {
                $missing[] = $name;
            }
        }
        if ($missing !== []) {
            throw new RuntimeException('Missing mandatory database configuration: ' . implode(', ', $missing));
        }
        $host = (string) ($_ENV['TEST_MYSQL_HOST'] ?? $_SERVER['TEST_MYSQL_HOST'] ?? getenv('TEST_MYSQL_HOST'));
        $portValue = $_ENV['TEST_MYSQL_PORT'] ?? $_SERVER['TEST_MYSQL_PORT'] ?? getenv('TEST_MYSQL_PORT');
        $port = $portValue === false || trim((string) $portValue) === '' ? 3306 : (int) $portValue;
        $adminUsername = (string) ($_ENV['TEST_MYSQL_ADMIN_USERNAME'] ?? $_SERVER['TEST_MYSQL_ADMIN_USERNAME'] ?? getenv('TEST_MYSQL_ADMIN_USERNAME'));
        $adminPassword = (string) ($_ENV['TEST_MYSQL_ADMIN_PASSWORD'] ?? $_SERVER['TEST_MYSQL_ADMIN_PASSWORD'] ?? getenv('TEST_MYSQL_ADMIN_PASSWORD'));
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $host, $port),
            $adminUsername,
            $adminPassword,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $actualVersion = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
        $expectedFamily = strtolower((string) ($_ENV['TEST_MYSQL_EXPECTED_FAMILY'] ?? $_SERVER['TEST_MYSQL_EXPECTED_FAMILY'] ?? getenv('TEST_MYSQL_EXPECTED_FAMILY')));
        $expectedVersion = (string) ($_ENV['TEST_MYSQL_EXPECTED_VERSION'] ?? $_SERVER['TEST_MYSQL_EXPECTED_VERSION'] ?? getenv('TEST_MYSQL_EXPECTED_VERSION'));
        $actualFamily = str_contains(strtolower($actualVersion), 'mariadb') ? 'mariadb' : 'mysql';
        if ($actualFamily !== $expectedFamily || !str_starts_with($actualVersion, $expectedVersion)) {
            throw new RuntimeException(
                'Unexpected database service: expected ' . $expectedFamily . ' ' . $expectedVersion
                . ', got ' . $actualFamily . ' ' . $actualVersion
            );
        }
        $databaseIdentity = ['family' => $actualFamily, 'version' => $actualVersion, 'host' => $host, 'port' => $port];
        return $actualFamily . ' ' . $actualVersion;
    });
}

$preflightPassed = !in_array('failed', array_column($checks, 'status'), true);
$suiteSummaries = [];
if ($preflightPassed) {
    $junitDirectory = BASE_PATH . '/build/junit';
    $suiteReportDirectory = $reportDirectory . '/suites';
    foreach ([$junitDirectory, $suiteReportDirectory] as $directory) {
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create report directory: ' . $directory);
        }
    }
    foreach ($selectedSuites as $suiteDefinition) {
        $name = $suiteDefinition['name'];
        $summaryPath = $suiteReportDirectory . '/' . $name . '.json';
        $result = $runProcess([
            PHP_BINARY,
            '-d',
            'error_reporting=E_ALL',
            '-d',
            'display_errors=1',
            BASE_PATH . '/tests/run-suite.php',
            '--suite=' . $name,
            '--fail-on-xfail',
            '--junit=' . $junitDirectory . '/' . $name . '.xml',
            '--summary-json=' . $summaryPath,
        ]);
        echo $result['stdout'];
        if ($result['stderr'] !== '') {
            fwrite(STDERR, $result['stderr']);
        }
        $summary = null;
        if (is_file($summaryPath)) {
            try {
                $decoded = json_decode((string) file_get_contents($summaryPath), true, 64, JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    $summary = $decoded;
                }
            } catch (Throwable) {
            }
        }
        if (!is_array($summary)) {
            $summary = [
                'suite' => $name,
                'tests' => 0,
                'passed' => 0,
                'failed' => 1,
                'skipped' => 0,
                'duration' => round($result['duration'], 6),
                'xfailed' => 0,
                'xpassed' => 0,
                'status' => 'failed',
                'message' => 'Suite process did not produce a valid JSON summary.',
            ];
        }
        $summary['process_exit_code'] = $result['exit_code'];
        if (
            $result['exit_code'] !== 0
            || (int) ($summary['tests'] ?? 0) < 1
            || (int) ($summary['failed'] ?? 0) > 0
            || (int) ($summary['skipped'] ?? 0) > 0
            || (int) ($summary['xfailed'] ?? 0) > 0
            || (int) ($summary['xpassed'] ?? 0) > 0
        ) {
            $summary['status'] = 'failed';
        }
        $suiteSummaries[] = $summary;
    }
} else {
    foreach ($selectedSuites as $suiteDefinition) {
        $suiteSummaries[] = [
            'suite' => $suiteDefinition['name'],
            'tests' => 0,
            'passed' => 0,
            'failed' => 0,
            'skipped' => 0,
            'duration' => 0.0,
            'xfailed' => 0,
            'xpassed' => 0,
            'status' => 'not_run',
            'message' => 'Mandatory preflight failed.',
            'process_exit_code' => null,
        ];
    }
}

$totals = [
    'suites' => count($suiteSummaries),
    'tests' => array_sum(array_column($suiteSummaries, 'tests')),
    'passed' => array_sum(array_column($suiteSummaries, 'passed')),
    'failed' => array_sum(array_column($suiteSummaries, 'failed')),
    'skipped' => array_sum(array_column($suiteSummaries, 'skipped')),
    'duration' => round(array_sum(array_column($suiteSummaries, 'duration')), 6),
    'not_run' => count(array_filter($suiteSummaries, static fn (array $summary): bool => $summary['status'] === 'not_run')),
];
$gatePassed = $preflightPassed
    && $totals['not_run'] === 0
    && !in_array('failed', array_column($suiteSummaries, 'status'), true);
$report = [
    'schema' => 1,
    'generated_at' => gmdate(DATE_ATOM),
    'target' => $target,
    'php' => PHP_VERSION,
    'supported_php' => MandatorySuiteManifest::supportedPhp($manifest),
    'manifest' => [
        'path' => 'tests/mandatory-suites.json',
        'sha256' => hash_file('sha256', MandatorySuiteManifest::PATH),
    ],
    'database' => $databaseIdentity,
    'checks' => $checks,
    'suites' => $suiteSummaries,
    'totals' => $totals,
    'duration' => round(microtime(true) - $gateStarted, 6),
    'status' => $gatePassed ? 'passed' : 'failed',
];

if (!is_dir($reportDirectory) && !mkdir($reportDirectory, 0770, true) && !is_dir($reportDirectory)) {
    throw new RuntimeException('Cannot create release report directory: ' . $reportDirectory);
}
$jsonPath = $reportDirectory . '/release-gate-' . $target . '.json';
$textPath = $reportDirectory . '/release-gate-' . $target . '.txt';
$json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
if (file_put_contents($jsonPath, $json, LOCK_EX) === false) {
    throw new RuntimeException('Cannot write machine-readable release report.');
}

$lines = [
    'VPN Cabinet mandatory release gate',
    'Target: ' . $target,
    'PHP: ' . PHP_VERSION,
    'Manifest: tests/mandatory-suites.json sha256=' . $report['manifest']['sha256'],
    '',
    'Preflight:',
];
foreach ($checks as $item) {
    $lines[] = sprintf(
        '  [%s] %-22s %7.3fs%s',
        strtoupper($item['status']),
        $item['name'],
        $item['duration'],
        $item['message'] !== '' ? ' - ' . $item['message'] : '',
    );
}
$lines[] = '';
$lines[] = 'Suites:';
$lines[] = '  suite                tests passed failed skipped duration status';
foreach ($suiteSummaries as $summary) {
    $lines[] = sprintf(
        '  %-20s %5d %6d %6d %7d %7.3fs %s',
        $summary['suite'],
        $summary['tests'],
        $summary['passed'],
        $summary['failed'],
        $summary['skipped'],
        $summary['duration'],
        strtoupper($summary['status']),
    );
}
$lines[] = '';
$lines[] = sprintf(
    'TOTAL suites=%d tests=%d passed=%d failed=%d skipped=%d not_run=%d duration=%.3fs',
    $totals['suites'],
    $totals['tests'],
    $totals['passed'],
    $totals['failed'],
    $totals['skipped'],
    $totals['not_run'],
    $report['duration'],
);
$lines[] = 'RESULT: ' . strtoupper($report['status']);
$lines[] = 'Machine report: ' . substr($jsonPath, strlen(BASE_PATH) + 1);
$humanReport = implode(PHP_EOL, $lines) . PHP_EOL;
if (file_put_contents($textPath, $humanReport, LOCK_EX) === false) {
    throw new RuntimeException('Cannot write human-readable release report.');
}
echo PHP_EOL . $humanReport;
exit($gatePassed ? 0 : 1);
