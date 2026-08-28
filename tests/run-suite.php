<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use Vpn\Cabinet\Tests\Framework\TestSuite;
use Vpn\Cabinet\Tests\Framework\MandatorySuiteManifest;

$manifest = MandatorySuiteManifest::load();
$suiteDefinitions = MandatorySuiteManifest::suites($manifest);
$available = array_column($suiteDefinitions, 'name');
$suiteName = '';
$junitPath = '';
$summaryJsonPath = '';
$failOnXfail = false;
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--list') {
        echo implode(PHP_EOL, $available) . PHP_EOL;
        exit(0);
    }
    if ($argument === '--fail-on-xfail') {
        $failOnXfail = true;
    } elseif (str_starts_with($argument, '--suite=')) {
        $suiteName = substr($argument, strlen('--suite='));
    } elseif (str_starts_with($argument, '--junit=')) {
        $junitPath = substr($argument, strlen('--junit='));
    } elseif (str_starts_with($argument, '--summary-json=')) {
        $summaryJsonPath = substr($argument, strlen('--summary-json='));
    }
}
if (!in_array($suiteName, $available, true)) {
    fwrite(STDERR, 'Use --suite=' . implode('|', $available) . PHP_EOL);
    exit(2);
}

$suite = new TestSuite($suiteName, failOnSkip: true, failOnXfail: $failOnXfail);
$definition = MandatorySuiteManifest::suite($manifest, $suiteName);
$registrationFiles = $definition['registration_files'];
foreach ($registrationFiles as $registrationFile) {
    $register = require __DIR__ . '/Suites/' . $registrationFile . '.php';
    if (!is_callable($register)) {
        fwrite(STDERR, 'Suite does not return a registration callback: ' . $registrationFile . PHP_EOL);
        exit(2);
    }
    $register($suite);
}
ob_start();
$status = $suite->run();
if ($junitPath !== '') {
    $suite->writeJunit($junitPath);
}
if ($summaryJsonPath !== '') {
    $suite->writeSummaryJson($summaryJsonPath);
}
ob_end_flush();
exit($status);
