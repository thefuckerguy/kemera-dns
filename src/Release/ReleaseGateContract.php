<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Release;

use DateTimeImmutable;
use RuntimeException;

final class ReleaseGateContract
{
    /**
     * @param array<string,mixed> $manifest
     * @param list<array<string,mixed>> $reports
     * @param array<string,mixed> $expected
     * @return array<string,mixed>
     */
    public static function evaluate(array $manifest, array $reports, array $expected): array
    {
        $errors = [];
        $expectedCommitSha = (string) ($expected['commit_sha'] ?? '');
        foreach (['tested_commit_sha', 'tag_commit_sha', 'build_commit_sha', 'release_manifest_commit_sha'] as $field) {
            if (!hash_equals($expectedCommitSha, (string) ($expected[$field] ?? $expectedCommitSha))) {
                $errors[] = 'Expected release identity violates commit invariant: ' . $field . '.';
            }
        }
        if (($expected['clean_tree'] ?? null) !== true) {
            $errors[] = 'Expected release identity is not a clean tree.';
        }
        if ((string) ($expected['release'] ?? '') === '') {
            $errors[] = 'Expected release name is missing.';
        }

        $reportsByCell = [];
        foreach ($reports as $report) {
            $cellId = (string) ($report['cell_id'] ?? '');
            if ($cellId === '' || isset($reportsByCell[$cellId])) {
                $errors[] = $cellId === '' ? 'Report without cell_id.' : 'Duplicate report for ' . $cellId . '.';
                continue;
            }
            $reportsByCell[$cellId] = $report;
        }

        $matrix = [];
        $totalPass = 0;
        $totalFail = 0;
        $totalSkip = 0;
        $startedAt = null;
        $completedAt = null;
        $releaseManifestDigest = null;
        $releaseManifestDigestInitialized = false;
        foreach (self::expectedCells($manifest) as $cell) {
            $cellId = $cell['cell_id'];
            $report = $reportsByCell[$cellId] ?? null;
            if (!is_array($report)) {
                $errors[] = 'Missing report for ' . $cellId . '.';
                $matrix[] = $cell + ['status' => 'FAIL', 'upgrade_status' => 'NOT_RUN', 'message' => 'missing report'];
                continue;
            }
            unset($reportsByCell[$cellId]);
            $reportSha256 = (string) ($report['_report_sha256'] ?? '');
            if (preg_match('/^[a-f0-9]{64}$/D', $reportSha256) !== 1) {
                $errors[] = $cellId . ' has no report SHA-256.';
            }
            foreach (['release', 'commit_sha', 'tree_hash', 'app_version', 'schema_version', 'mandatory_manifest_sha256', 'fixture_release_sha256'] as $field) {
                if (!hash_equals((string) ($expected[$field] ?? ''), (string) ($report[$field] ?? ''))) {
                    $errors[] = $cellId . ' has wrong ' . $field . '.';
                }
            }
            foreach (['tested_commit_sha', 'tag_commit_sha', 'build_commit_sha', 'release_manifest_commit_sha'] as $field) {
                $expectedSha = (string) ($expected[$field] ?? $expected['commit_sha'] ?? '');
                if (!hash_equals($expectedSha, (string) ($report[$field] ?? ''))) {
                    $errors[] = $cellId . ' violates commit invariant: ' . $field . '.';
                }
            }
            if (($report['clean_tree'] ?? null) !== true) {
                $errors[] = $cellId . ' was tested from a dirty tree.';
            }
            if (($report['php_minor'] ?? null) !== $cell['php']) {
                $errors[] = $cellId . ' has wrong PHP matrix dimension.';
            }
            if (!str_starts_with((string) ($report['php_version'] ?? ''), $cell['php'] . '.')) {
                $errors[] = $cellId . ' has invalid PHP runtime identity.';
            }
            if (($report['target'] ?? null) !== $cell['target']) {
                $errors[] = $cellId . ' has wrong target dimension.';
            }
            $database = is_array($report['database'] ?? null) ? $report['database'] : null;
            if ($cell['database'] === null) {
                if (
                    ($report['db_engine'] ?? null) !== 'sqlite'
                    || $database !== null
                    || in_array((string) ($report['db_version'] ?? ''), ['', 'unknown', 'unavailable'], true)
                ) {
                    $errors[] = $cellId . ' has wrong SQLite identity.';
                }
            } else {
                $databaseDefinition = self::database($manifest, $cell['database']);
                if (
                    $database === null
                    || ($report['db_engine'] ?? null) !== $databaseDefinition['family']
                    || ($database['family'] ?? null) !== $databaseDefinition['family']
                    || !str_starts_with((string) ($report['db_version'] ?? ''), (string) $databaseDefinition['version'])
                    || !str_starts_with((string) ($database['version'] ?? ''), (string) $databaseDefinition['version'])
                ) {
                    $errors[] = $cellId . ' has wrong database engine/version identity.';
                }
            }
            $cellTimes = [];
            foreach (['started_at', 'completed_at'] as $timeField) {
                try {
                    $time = new DateTimeImmutable((string) ($report[$timeField] ?? ''));
                    $cellTimes[$timeField] = $time;
                    if ($timeField === 'started_at' && ($startedAt === null || $time < $startedAt)) {
                        $startedAt = $time;
                    }
                    if ($timeField === 'completed_at' && ($completedAt === null || $time > $completedAt)) {
                        $completedAt = $time;
                    }
                } catch (\Throwable) {
                    $errors[] = $cellId . ' has invalid ' . $timeField . '.';
                }
            }
            if (
                isset($cellTimes['started_at'], $cellTimes['completed_at'])
                && $cellTimes['completed_at'] < $cellTimes['started_at']
            ) {
                $errors[] = $cellId . ' completed before it started.';
            }
            if (!array_key_exists('release_manifest_digest', $report)) {
                $errors[] = $cellId . ' has no release_manifest_digest field.';
            }
            $digest = $report['release_manifest_digest'] ?? null;
            if ($digest !== null) {
                if (!is_string($digest) || preg_match('/^[a-f0-9]{64}$/D', $digest) !== 1) {
                    $errors[] = $cellId . ' has invalid release_manifest_digest.';
                }
            }
            if ($releaseManifestDigestInitialized) {
                if ($releaseManifestDigest !== $digest) {
                    $errors[] = $cellId . ' has a different release manifest digest.';
                }
            } else {
                $releaseManifestDigest = is_string($digest) ? $digest : null;
                $releaseManifestDigestInitialized = true;
            }

            $expectedSuiteNames = self::suiteNamesForTarget($manifest, $cell['target']);
            $expectedSuiteSet = array_fill_keys($expectedSuiteNames, true);
            $suiteMap = [];
            foreach ((array) ($report['suites'] ?? []) as $suite) {
                if (!is_array($suite) || !is_string($suite['suite'] ?? null) || $suite['suite'] === '') {
                    $errors[] = $cellId . ' contains an invalid suite summary.';
                    continue;
                }
                $suiteName = $suite['suite'];
                if (!isset($expectedSuiteSet[$suiteName])) {
                    $errors[] = $cellId . ' contains unexpected suite ' . $suiteName . '.';
                    continue;
                }
                if (isset($suiteMap[$suiteName])) {
                    $errors[] = $cellId . ' contains duplicate suite ' . $suiteName . '.';
                    continue;
                }
                $suiteMap[$suiteName] = $suite;
            }

            $calculatedTotals = [
                'suites' => count($expectedSuiteNames),
                'tests' => 0,
                'passed' => 0,
                'failed' => 0,
                'skipped' => 0,
                'xfailed' => 0,
                'xpassed' => 0,
                'not_run' => 0,
            ];
            foreach ($expectedSuiteNames as $suiteName) {
                $suite = $suiteMap[$suiteName] ?? null;
                if (!is_array($suite)) {
                    $errors[] = $cellId . ' mandatory suite is not PASS: ' . $suiteName . '.';
                    $calculatedTotals['not_run']++;
                    continue;
                }
                $counts = self::resultCounts($suite, $cellId, $suiteName, $errors);
                foreach (['tests', 'passed', 'failed', 'skipped', 'xfailed', 'xpassed'] as $field) {
                    $calculatedTotals[$field] += $counts[$field];
                    if ((int) ($suite[$field] ?? -1) !== $counts[$field]) {
                        $errors[] = $cellId . ' suite ' . $suiteName . ' has inconsistent ' . $field . '.';
                    }
                }
                if (
                    ($suite['status'] ?? null) !== 'PASS'
                    || $counts['tests'] < 1
                    || $counts['passed'] !== $counts['tests']
                    || $counts['failed'] !== 0
                    || $counts['skipped'] !== 0
                    || $counts['xfailed'] !== 0
                    || $counts['xpassed'] !== 0
                ) {
                    $errors[] = $cellId . ' mandatory suite is not PASS: ' . $suiteName . '.';
                }
            }

            $totals = is_array($report['totals'] ?? null) ? $report['totals'] : [];
            foreach ($calculatedTotals as $field => $value) {
                if ((int) ($totals[$field] ?? -1) !== $value) {
                    $errors[] = $cellId . ' has inconsistent total ' . $field . '.';
                }
            }
            $cellPass = $calculatedTotals['passed'];
            $cellFail = $calculatedTotals['failed'];
            $cellSkip = $calculatedTotals['skipped'] + $calculatedTotals['xfailed'];
            $totalPass += $cellPass;
            $totalFail += $cellFail;
            $totalSkip += $cellSkip;
            if (
                ($report['status'] ?? null) !== 'PASS'
                || $cellPass < 1
                || $cellPass !== $calculatedTotals['tests']
                || $cellFail !== 0
                || $cellSkip !== 0
                || $calculatedTotals['xpassed'] !== 0
                || $calculatedTotals['not_run'] !== 0
            ) {
                $errors[] = $cellId . ' is not a strict PASS.';
            }

            $contractName = $cell['database'] === null ? 'sqlite_upgrade' : $cell['database'] . '_upgrade';
            $upgradeStatus = self::testStatus($suiteMap, $manifest['required_contracts'][$contractName] ?? []);
            if ($upgradeStatus !== 'PASS') {
                $errors[] = $cellId . ' legacy upgrade contract is not PASS: ' . $upgradeStatus . '.';
            }
            $matrix[] = [
                'cell_id' => $cellId,
                'php' => $cell['php'],
                'target' => $cell['target'],
                'database' => $cell['database'],
                'db_version' => (string) ($report['db_version'] ?? ''),
                'pass' => $cellPass,
                'fail' => $cellFail,
                'skip' => $cellSkip,
                'report_sha256' => $reportSha256,
                'upgrade_status' => $upgradeStatus,
                'status' => (string) ($report['status'] ?? 'FAIL'),
            ];
        }
        foreach (array_keys($reportsByCell) as $unexpected) {
            $errors[] = 'Unexpected report for ' . $unexpected . '.';
        }

        $totalFail += count($errors);
        $gateStatus = $errors === [] && $totalFail === 0 && $totalSkip === 0 ? 'PASS' : 'FAIL';
        $commitSha = (string) ($expected['commit_sha'] ?? '');
        return [
            'schema' => 1,
            'release' => (string) ($expected['release'] ?? ''),
            'commit_sha' => $commitSha,
            'tested_commit_sha' => (string) ($expected['tested_commit_sha'] ?? $commitSha),
            'tag_commit_sha' => (string) ($expected['tag_commit_sha'] ?? $commitSha),
            'build_commit_sha' => (string) ($expected['build_commit_sha'] ?? $commitSha),
            'release_manifest_commit_sha' => (string) ($expected['release_manifest_commit_sha'] ?? $commitSha),
            'tree_hash' => (string) ($expected['tree_hash'] ?? ''),
            'clean_tree' => $expected['clean_tree'] ?? true,
            'app_version' => (string) ($expected['app_version'] ?? ''),
            'schema_version' => (string) ($expected['schema_version'] ?? ''),
            'legacy_release_sha256' => (string) ($expected['fixture_release_sha256'] ?? ''),
            'mandatory_manifest_sha256' => (string) ($expected['mandatory_manifest_sha256'] ?? ''),
            'release_manifest_digest' => $releaseManifestDigest,
            'started_at' => $startedAt?->format(DATE_ATOM),
            'completed_at' => $completedAt?->format(DATE_ATOM),
            'matrix' => $matrix,
            'total_pass' => $totalPass,
            'total_fail' => $totalFail,
            'total_skip' => $totalSkip,
            'errors' => $errors,
            'gate_status' => $gateStatus,
        ];
    }

    /** @return array<string,mixed> */
    public static function loadEvidence(string $path): array
    {
        if (!is_file($path) || is_link($path)) {
            throw new RuntimeException('Mandatory release-gate evidence is missing: ' . $path);
        }
        $raw = file_get_contents($path);
        if (!is_string($raw)) {
            throw new RuntimeException('Mandatory release-gate evidence cannot be read.');
        }
        $evidence = json_decode($raw, true, 128, JSON_THROW_ON_ERROR);
        if (!is_array($evidence)) {
            throw new RuntimeException('Mandatory release-gate evidence is invalid.');
        }
        return $evidence;
    }

    /** @param array<string,mixed> $evidence @param array<string,mixed> $identity */
    public static function assertBuildAllowed(array $evidence, array $identity): void
    {
        if (
            ($evidence['gate_status'] ?? null) !== 'PASS'
            || (int) ($evidence['total_fail'] ?? -1) !== 0
            || (int) ($evidence['total_skip'] ?? -1) !== 0
            || (int) ($evidence['total_pass'] ?? 0) < 1
            || ($evidence['clean_tree'] ?? null) !== true
            || !is_array($evidence['matrix'] ?? null)
            || $evidence['matrix'] === []
            || (array) ($evidence['errors'] ?? []) !== []
        ) {
            throw new RuntimeException('Production artifact is blocked: release gate is not a strict PASS.');
        }
        $expectedCellIds = $identity['expected_cell_ids'] ?? null;
        if (!is_array($expectedCellIds) || $expectedCellIds === []) {
            throw new RuntimeException('Production artifact is blocked: expected mandatory matrix is missing.');
        }
        $actualCellIds = [];
        foreach ($evidence['matrix'] as $cell) {
            if (
                !is_array($cell)
                || !is_string($cell['cell_id'] ?? null)
                || ($cell['status'] ?? null) !== 'PASS'
                || ($cell['upgrade_status'] ?? null) !== 'PASS'
                || (int) ($cell['pass'] ?? 0) < 1
                || (int) ($cell['fail'] ?? -1) !== 0
                || (int) ($cell['skip'] ?? -1) !== 0
                || in_array($cell['cell_id'], $actualCellIds, true)
            ) {
                throw new RuntimeException('Production artifact is blocked: mandatory matrix cell is invalid.');
            }
            $actualCellIds[] = $cell['cell_id'];
        }
        sort($expectedCellIds, SORT_STRING);
        sort($actualCellIds, SORT_STRING);
        if ($actualCellIds !== $expectedCellIds) {
            throw new RuntimeException('Production artifact is blocked: mandatory matrix coverage mismatch.');
        }
        foreach (['commit_sha', 'tested_commit_sha', 'tag_commit_sha', 'build_commit_sha', 'release_manifest_commit_sha'] as $field) {
            if (!hash_equals((string) ($identity['commit_sha'] ?? ''), (string) ($evidence[$field] ?? ''))) {
                throw new RuntimeException('Production artifact is blocked: commit identity mismatch in ' . $field . '.');
            }
        }
        foreach (['tree_hash', 'app_version', 'schema_version', 'mandatory_manifest_sha256', 'legacy_release_sha256'] as $field) {
            if (!hash_equals((string) ($identity[$field] ?? ''), (string) ($evidence[$field] ?? ''))) {
                throw new RuntimeException('Production artifact is blocked: release identity mismatch in ' . $field . '.');
            }
        }
        if (isset($identity['release']) && !hash_equals((string) $identity['release'], (string) ($evidence['release'] ?? ''))) {
            throw new RuntimeException('Production artifact is blocked: release name mismatch.');
        }
        if (($identity['clean_tree'] ?? null) !== true) {
            throw new RuntimeException('Production artifact is blocked: tagged build tree is dirty.');
        }
    }

    /** @param array<string,mixed> $manifest @return list<array{cell_id:string,php:string,target:string,database:?string}> */
    public static function expectedCells(array $manifest): array
    {
        $cells = [];
        foreach ((array) ($manifest['supported_php'] ?? []) as $php) {
            $php = (string) $php;
            $phpId = str_replace('.', '', $php);
            $cells[] = ['cell_id' => 'php' . $phpId . '-sqlite', 'php' => $php, 'target' => 'sqlite', 'database' => null];
            foreach ((array) ($manifest['database_matrix'] ?? []) as $database) {
                if (!is_array($database)) {
                    continue;
                }
                $name = (string) ($database['name'] ?? '');
                $version = (string) ($database['version'] ?? '');
                $cells[] = [
                    'cell_id' => 'php' . $phpId . '-' . $name . '-' . $version,
                    'php' => $php,
                    'target' => 'mysql',
                    'database' => $name,
                ];
            }
        }
        return $cells;
    }

    /** @param array<string,mixed> $manifest @return list<string> */
    private static function suiteNamesForTarget(array $manifest, string $target): array
    {
        $names = [];
        foreach ((array) ($manifest['suites'] ?? []) as $suite) {
            if (is_array($suite) && in_array($target, (array) ($suite['targets'] ?? []), true)) {
                $names[] = (string) ($suite['name'] ?? '');
            }
        }
        return $names;
    }

    /** @param array<string,array<string,mixed>> $suites @param array<string,mixed> $contract */
    private static function testStatus(array $suites, array $contract): string
    {
        $suite = $suites[(string) ($contract['suite'] ?? '')] ?? null;
        if (!is_array($suite)) {
            return 'MISSING_SUITE';
        }
        foreach ((array) ($suite['results'] ?? []) as $result) {
            if (is_array($result) && ($result['name'] ?? null) === ($contract['test'] ?? null)) {
                return (string) ($result['status'] ?? 'INVALID');
            }
        }
        return 'MISSING_TEST';
    }

    /**
     * @param array<string,mixed> $suite
     * @param list<string> $errors
     * @return array{tests:int,passed:int,failed:int,skipped:int,xfailed:int,xpassed:int}
     */
    private static function resultCounts(array $suite, string $cellId, string $suiteName, array &$errors): array
    {
        $statusCounts = array_fill_keys(['PASS', 'FAIL', 'SKIP', 'XFAIL', 'XPASS'], 0);
        $resultNames = [];
        $results = $suite['results'] ?? null;
        if (!is_array($results) || !array_is_list($results)) {
            $errors[] = $cellId . ' suite ' . $suiteName . ' has invalid results.';
            $results = [];
        }
        foreach ($results as $result) {
            if (!is_array($result)) {
                $errors[] = $cellId . ' suite ' . $suiteName . ' contains an invalid result.';
                continue;
            }
            $name = (string) ($result['name'] ?? '');
            $status = (string) ($result['status'] ?? '');
            if ($name === '' || isset($resultNames[$name])) {
                $errors[] = $cellId . ' suite ' . $suiteName . ' has a missing or duplicate test name.';
            } else {
                $resultNames[$name] = true;
            }
            if (!array_key_exists($status, $statusCounts)) {
                $errors[] = $cellId . ' suite ' . $suiteName . ' has invalid result status.';
                continue;
            }
            $statusCounts[$status]++;
        }
        return [
            'tests' => count($results),
            'passed' => $statusCounts['PASS'],
            'failed' => $statusCounts['FAIL'] + $statusCounts['XPASS'],
            'skipped' => $statusCounts['SKIP'],
            'xfailed' => $statusCounts['XFAIL'],
            'xpassed' => $statusCounts['XPASS'],
        ];
    }

    /** @param array<string,mixed> $manifest @return array<string,mixed> */
    private static function database(array $manifest, string $name): array
    {
        foreach ((array) ($manifest['database_matrix'] ?? []) as $database) {
            if (is_array($database) && ($database['name'] ?? null) === $name) {
                return $database;
            }
        }
        throw new RuntimeException('Unknown database matrix entry: ' . $name);
    }
}
