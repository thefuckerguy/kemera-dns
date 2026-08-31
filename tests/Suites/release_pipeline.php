<?php

declare(strict_types=1);

use Vpn\Cabinet\Release\ReleaseGateContract;
use Vpn\Cabinet\Tests\Framework\MandatorySuiteManifest;
use Vpn\Cabinet\Tests\Framework\TestContext;
use Vpn\Cabinet\Tests\Framework\TestSuite;
use Vpn\Cabinet\Tests\Support\Process;

return static function (TestSuite $suite): void {
    $manifest = MandatorySuiteManifest::load();
    $commit = str_repeat('a', 40);
    $tree = str_repeat('b', 40);
    $manifestHash = str_repeat('c', 64);
    $fixtureHash = (string) MandatorySuiteManifest::release($manifest)['legacy_archive_sha256'];
    $expected = [
        'release' => 'v0.4.0',
        'commit_sha' => $commit,
        'tested_commit_sha' => $commit,
        'tag_commit_sha' => $commit,
        'build_commit_sha' => $commit,
        'release_manifest_commit_sha' => $commit,
        'tree_hash' => $tree,
        'clean_tree' => true,
        'app_version' => '0.4.0',
        'schema_version' => '0.3.62',
        'mandatory_manifest_sha256' => $manifestHash,
        'fixture_release_sha256' => $fixtureHash,
        'legacy_release_sha256' => $fixtureHash,
        'expected_cell_ids' => array_column(MandatorySuiteManifest::expectedCells($manifest), 'cell_id'),
    ];

    $createReports = static function () use ($manifest, $expected): array {
        $reports = [];
        foreach (MandatorySuiteManifest::expectedCells($manifest) as $cell) {
            $suiteSummaries = [];
            foreach (MandatorySuiteManifest::suites($manifest, $cell['target']) as $definition) {
                $results = [[
                    'name' => 'contract placeholder',
                    'status' => 'PASS',
                    'duration' => 0.001,
                    'message' => '',
                ]];
                $contractName = $cell['database'] === null ? 'sqlite_upgrade' : $cell['database'] . '_upgrade';
                $contract = $manifest['required_contracts'][$contractName];
                if ($definition['name'] === $contract['suite']) {
                    $results[] = [
                        'name' => $contract['test'],
                        'status' => 'PASS',
                        'duration' => 0.001,
                        'message' => '',
                    ];
                }
                $suiteSummaries[] = [
                    'suite' => $definition['name'],
                    'tests' => count($results),
                    'passed' => count($results),
                    'failed' => 0,
                    'skipped' => 0,
                    'xfailed' => 0,
                    'xpassed' => 0,
                    'status' => 'PASS',
                    'results' => $results,
                ];
            }
            $database = $cell['database'] !== null ? MandatorySuiteManifest::database($manifest, $cell['database']) : null;
            $pass = array_sum(array_column($suiteSummaries, 'passed'));
            $reports[] = array_merge($expected, [
                '_report_sha256' => hash('sha256', $cell['cell_id']),
                'cell_id' => $cell['cell_id'],
                'target' => $cell['target'],
                'php_minor' => $cell['php'],
                'php_version' => $cell['php'] . '.99-test',
                'db_engine' => $database['family'] ?? 'sqlite',
                'db_version' => $database['version'] ?? '3.99-test',
                'database' => $database === null ? null : [
                    'family' => $database['family'],
                    'version' => $database['version'] . '-test',
                    'host' => '127.0.0.1',
                    'port' => $database['port'],
                ],
                'fixture_release_sha256' => $expected['fixture_release_sha256'],
                'started_at' => '2026-08-31T10:00:00+00:00',
                'completed_at' => '2026-08-31T10:01:00+00:00',
                'release_manifest_digest' => null,
                'suites' => $suiteSummaries,
                'totals' => [
                    'suites' => count($suiteSummaries),
                    'tests' => $pass,
                    'passed' => $pass,
                    'failed' => 0,
                    'skipped' => 0,
                    'xfailed' => 0,
                    'xpassed' => 0,
                    'not_run' => 0,
                ],
                'status' => 'PASS',
            ]);
        }
        return $reports;
    };

    $assertBlocked = static function (TestContext $test, array $reports, string $message) use ($manifest, $expected): void {
        $evidence = ReleaseGateContract::evaluate($manifest, $reports, $expected);
        $test->assertSame('FAIL', $evidence['gate_status'], $message);
        $test->expectException(
            RuntimeException::class,
            static fn () => ReleaseGateContract::assertBuildAllowed($evidence, $expected),
            'Production artifact is blocked',
        );
    };

    $suite->test('RELEASE-PIPELINE strict green matrix authorizes artifact build', static function (TestContext $test) use ($createReports, $manifest, $expected): void {
        $evidence = ReleaseGateContract::evaluate($manifest, $createReports(), $expected);
        $test->assertSame('PASS', $evidence['gate_status']);
        $test->assertSame(0, $evidence['total_fail']);
        $test->assertSame(0, $evidence['total_skip']);
        ReleaseGateContract::assertBuildAllowed($evidence, $expected);
    });

    foreach (['mysql' => 'MySQL', 'mariadb' => 'MariaDB', 'sqlite' => 'SQLite'] as $engine => $label) {
        $suite->test('RELEASE-PIPELINE ' . $label . ' failure blocks artifact build', static function (TestContext $test) use ($createReports, $assertBlocked, $engine): void {
            $reports = $createReports();
            foreach ($reports as &$report) {
                if ($report['db_engine'] === $engine) {
                    $report['status'] = 'FAIL';
                    $report['totals']['failed'] = 1;
                    break;
                }
            }
            unset($report);
            $assertBlocked($test, $reports, $engine . ' failure was not blocking');
        });
    }

    $suite->test('RELEASE-PIPELINE legacy upgrade failure blocks artifact build', static function (TestContext $test) use ($createReports, $assertBlocked, $manifest): void {
        $reports = $createReports();
        foreach ($reports as &$report) {
            if ($report['db_engine'] !== 'mysql') {
                continue;
            }
            $contract = $manifest['required_contracts']['mysql_upgrade'];
            foreach ($report['suites'] as &$summary) {
                if ($summary['suite'] !== $contract['suite']) {
                    continue;
                }
                foreach ($summary['results'] as &$result) {
                    if ($result['name'] === $contract['test']) {
                        $result['status'] = 'FAIL';
                    }
                }
                unset($result);
                $summary['status'] = 'FAIL';
                $summary['failed'] = 1;
            }
            unset($summary);
            $report['status'] = 'FAIL';
            $report['totals']['failed'] = 1;
            break;
        }
        unset($report);
        $assertBlocked($test, $reports, 'Legacy upgrade failure was not blocking');
    });

    $suite->test('RELEASE-PIPELINE mandatory skip blocks artifact build', static function (TestContext $test) use ($createReports, $assertBlocked): void {
        $reports = $createReports();
        $reports[0]['status'] = 'FAIL';
        $reports[0]['totals']['passed']--;
        $reports[0]['totals']['skipped'] = 1;
        $reports[0]['suites'][0]['status'] = 'FAIL';
        $reports[0]['suites'][0]['passed']--;
        $reports[0]['suites'][0]['skipped'] = 1;
        $reports[0]['suites'][0]['results'][0]['status'] = 'SKIP';
        $assertBlocked($test, $reports, 'Mandatory SKIP was not blocking');
    });

    $suite->test('RELEASE-PIPELINE commit mismatch blocks artifact build', static function (TestContext $test) use ($createReports, $assertBlocked): void {
        $reports = $createReports();
        $reports[0]['tested_commit_sha'] = str_repeat('d', 40);
        $assertBlocked($test, $reports, 'Commit mismatch was not blocking');
    });

    $suite->test('RELEASE-PIPELINE tested tagged built identity mismatch blocks artifact build', static function (TestContext $test) use ($createReports, $manifest, $expected): void {
        $mismatched = $expected;
        $mismatched['build_commit_sha'] = str_repeat('d', 40);
        $evidence = ReleaseGateContract::evaluate($manifest, $createReports(), $mismatched);
        $test->assertSame('FAIL', $evidence['gate_status']);
        $test->expectException(
            RuntimeException::class,
            static fn () => ReleaseGateContract::assertBuildAllowed($evidence, $mismatched),
            'Production artifact is blocked',
        );
    });

    $suite->test('RELEASE-PIPELINE dirty tagged tree blocks artifact build', static function (TestContext $test) use ($createReports, $assertBlocked): void {
        $reports = $createReports();
        $reports[0]['clean_tree'] = false;
        $assertBlocked($test, $reports, 'Dirty tagged tree was not blocking');
    });

    $suite->test('RELEASE-PIPELINE missing report blocks artifact build', static function (TestContext $test) use ($createReports, $assertBlocked): void {
        $reports = $createReports();
        array_pop($reports);
        $assertBlocked($test, $reports, 'Missing report was not blocking');
    });

    $suite->test('RELEASE-PIPELINE report with wrong tree hash blocks artifact build', static function (TestContext $test) use ($createReports, $assertBlocked): void {
        $reports = $createReports();
        $reports[0]['tree_hash'] = str_repeat('e', 40);
        $assertBlocked($test, $reports, 'Wrong report tree hash was not blocking');
    });

    $suite->test('RELEASE-PIPELINE report without SHA-256 identity blocks artifact build', static function (TestContext $test) use ($createReports, $assertBlocked): void {
        $reports = $createReports();
        unset($reports[0]['_report_sha256']);
        $assertBlocked($test, $reports, 'Report without SHA-256 identity was not blocking');
    });

    $suite->test('RELEASE-PIPELINE missing canonical evidence file blocks artifact build', static function (TestContext $test): void {
        $missing = $test->tempDir('release-evidence-missing') . '/release-gate.json';
        $test->expectException(RuntimeException::class, static fn () => ReleaseGateContract::loadEvidence($missing), 'evidence is missing');
    });

    $suite->test('RELEASE-PIPELINE production builder cannot publish without gate evidence', static function (TestContext $test): void {
        $test->requireExtension('zip');
        $test->requireExtension('sodium');
        $directory = $test->tempDir('release-builder-blocked');
        $key = $directory . '/signing.key';
        file_put_contents($key, base64_encode(random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES)), LOCK_EX);
        chmod($key, 0600);
        $artifact = $directory . '/forbidden.zip';
        $result = Process::run([
            PHP_BINARY,
            BASE_PATH . '/bin/make-update.php',
            BASE_PATH,
            $artifact,
            '0.3.42',
            'release-pipeline-test-key',
            $key,
        ], [], 60);
        $test->assertTrue($result['exit_code'] !== 0, 'Production builder accepted missing gate evidence.');
        $test->assertContains('Production artifact', $result['stderr']);
        $test->assertFalse(is_file($artifact), 'Blocked production build left an artifact.');
    });

    $suite->test('RELEASE-PIPELINE workflow hard dependency is signed tag gate build sign audit publish', static function (TestContext $test): void {
        $workflow = (string) file_get_contents(BASE_PATH . '/.github/workflows/release.yml');
        $test->assertContains('verify-production-tag:', $workflow);
        $test->assertContains('needs: verify-production-tag', $workflow);
        $test->assertContains('release-gate:', $workflow);
        $test->assertContains('needs: release-gate', $workflow);
        $test->assertContains('needs: build', $workflow);
        $test->assertContains('needs: sign', $workflow);
        $test->assertContains('bin/create-release-evidence.php', $workflow);
        $test->assertContains('bin/audit-production-release.php', $workflow);
    });
};
