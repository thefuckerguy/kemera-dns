<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}
if (!extension_loaded('zip') || !extension_loaded('sodium')) {
    fwrite(STDERR, "RELEASE_EVIDENCE_BLOCKED PHP ext-zip and ext-sodium are required\n");
    exit(1);
}

define('BASE_PATH', dirname(__DIR__));
spl_autoload_register(static function (string $class): void {
    $prefix = 'Vpn\\Cabinet\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $path = BASE_PATH . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($path)) {
        require $path;
    }
});

use Vpn\Cabinet\Release\GitTreeIdentity;
use Vpn\Cabinet\Release\ReleaseGateContract;

[$script, $artifactArgument, $gateArgument, $keyringArgument, $reportsArgument, $outputArgument] = array_pad($argv, 6, '');
if (in_array('', [$artifactArgument, $gateArgument, $keyringArgument, $reportsArgument, $outputArgument], true)) {
    fwrite(
        STDERR,
        "Usage: php bin/create-release-evidence.php artifact.zip release-gate.json /external/keyring.json build/reports release/0.4.0\n",
    );
    exit(2);
}

$absolute = static fn (string $path): string => str_starts_with($path, '/') ? $path : BASE_PATH . '/' . $path;
$artifactPath = $absolute($artifactArgument);
$gatePath = $absolute($gateArgument);
$keyringPath = $absolute($keyringArgument);
$reportsPath = $absolute($reportsArgument);
$outputPath = $absolute($outputArgument);

/** @param list<string> $command @param array<string,string> $environment @return array{exit:int,stdout:string,stderr:string} */
$run = static function (array $command, array $environment = []): array {
    $process = proc_open(
        $command,
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        BASE_PATH,
        array_replace(array_filter(getenv(), 'is_string'), $environment),
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start evidence command.');
    }
    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return ['exit' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
};

try {
    foreach ([$artifactPath, $gatePath, $keyringPath] as $path) {
        if (!is_file($path) || is_link($path)) {
            throw new RuntimeException('Evidence input is missing or unsafe: ' . basename($path));
        }
    }
    if (!is_dir($reportsPath)) {
        throw new RuntimeException('Matrix report root is missing.');
    }

    $verifier = $run(
        [PHP_BINARY, BASE_PATH . '/bin/verify-release', $artifactPath, $keyringPath, $gatePath, BASE_PATH],
    );
    if ($verifier['exit'] !== 0 || trim($verifier['stdout']) !== 'PRODUCTION_RELEASE_VERIFIED') {
        throw new RuntimeException('Independent package verifier failed: ' . trim($verifier['stderr'] . ' ' . $verifier['stdout']));
    }

    $gate = ReleaseGateContract::loadEvidence($gatePath);
    if (($gate['gate_status'] ?? null) !== 'PASS') {
        throw new RuntimeException('Release gate evidence is not PASS.');
    }
    $archive = new ZipArchive();
    if ($archive->open($artifactPath) !== true) {
        throw new RuntimeException('Cannot open production artifact.');
    }
    try {
        $releaseRaw = $archive->getFromName('release.json');
        if (!is_string($releaseRaw)) {
            throw new RuntimeException('Production artifact has no release.json.');
        }
        $release = json_decode($releaseRaw, true, 256, JSON_THROW_ON_ERROR);
    } finally {
        $archive->close();
    }
    if (!is_array($release)) {
        throw new RuntimeException('Production release manifest is invalid.');
    }

    $reportFilesByHash = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($reportsPath, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY,
    );
    foreach ($iterator as $file) {
        if (!$file->isFile() || !str_ends_with($file->getFilename(), '.json')) {
            continue;
        }
        $hash = hash_file('sha256', $file->getPathname());
        if (is_string($hash)) {
            $reportFilesByHash[$hash] = $file->getPathname();
        }
    }

    $matrix = [];
    $antiRollbackCells = [];
    $updaterCells = [];
    $upgradeByEngine = ['sqlite' => [], 'mysql' => [], 'mariadb' => []];
    foreach ((array) ($gate['matrix'] ?? []) as $cell) {
        if (!is_array($cell)) {
            throw new RuntimeException('Invalid matrix evidence cell.');
        }
        $reportHash = (string) ($cell['report_sha256'] ?? '');
        $reportPath = $reportFilesByHash[$reportHash] ?? null;
        if (!is_string($reportPath)) {
            throw new RuntimeException('Cannot resolve matrix report by SHA-256: ' . (string) ($cell['cell_id'] ?? 'unknown'));
        }
        $report = json_decode((string) file_get_contents($reportPath), true, 256, JSON_THROW_ON_ERROR);
        if (!is_array($report)) {
            throw new RuntimeException('Resolved matrix report is invalid.');
        }
        $engine = (string) (($cell['database'] ?? null) ?: 'sqlite');
        $upgradeByEngine[$engine][] = (string) ($cell['upgrade_status'] ?? 'NOT_RUN');
        foreach ((array) ($report['suites'] ?? []) as $suite) {
            if (!is_array($suite)) {
                continue;
            }
            if (($suite['suite'] ?? null) === 'zip') {
                $updaterCells[] = (string) ($suite['status'] ?? 'NOT_RUN');
            }
            foreach ((array) ($suite['results'] ?? []) as $result) {
                if (
                    is_array($result)
                    && ($result['name'] ?? null) === 'RB-02 anti-rollback allows 0.3.x app and 0.3.61 schema to advance to 0.4.0 and 0.3.62'
                ) {
                    $antiRollbackCells[] = (string) ($result['status'] ?? 'NOT_RUN');
                }
            }
        }
        $matrix[] = [
            'cell_id' => (string) $cell['cell_id'],
            'php' => (string) $cell['php'],
            'target' => (string) $cell['target'],
            'database' => $cell['database'],
            'db_version' => (string) $cell['db_version'],
            'pass' => (int) $cell['pass'],
            'fail' => (int) $cell['fail'],
            'skip' => (int) $cell['skip'],
            'upgrade_status' => (string) $cell['upgrade_status'],
            'status' => (string) $cell['status'],
            'report_sha256' => $reportHash,
        ];
    }

    $allPass = static fn (array $statuses, int $minimum = 1): bool =>
        count($statuses) >= $minimum && count(array_filter($statuses, static fn (string $status): bool => $status !== 'PASS')) === 0;
    $git = GitTreeIdentity::capture(BASE_PATH);
    $tagCommit = GitTreeIdentity::assertReleaseTag(BASE_PATH, (string) $release['tag'], (string) $release['app_version']);
    $fixtureManifestPath = BASE_PATH . '/tests/Fixtures/releases/0.3.42/manifest.json';
    $fixtureManifestSha256 = hash_file('sha256', $fixtureManifestPath);
    $artifactSha256 = hash_file('sha256', $artifactPath);
    $gateSha256 = hash_file('sha256', $gatePath);
    if (!is_string($fixtureManifestSha256) || !is_string($artifactSha256) || !is_string($gateSha256)) {
        throw new RuntimeException('Cannot hash final evidence inputs.');
    }

    $evidence = [
        'schema' => 1,
        'decision_scope' => 'vpn-cabinet-production-release-0.4.0',
        'generated_at' => gmdate(DATE_ATOM),
        'source' => [
            'tag' => (string) $release['tag'],
            'tag_signature_verification' => 'PASS',
            'commit_sha' => (string) $release['commit_sha'],
            'tag_commit_sha' => $tagCommit,
            'tree_hash' => (string) $release['tree_hash'],
            'clean_tree' => (bool) ($git['clean_tree'] ?? false),
        ],
        'versions' => [
            'app' => (string) $release['app_version'],
            'schema' => (string) $release['schema_version'],
        ],
        'legacy_upgrade' => [
            'old_archive_sha256' => (string) $release['legacy_source_release_sha256'],
            'fixture_manifest_sha256' => $fixtureManifestSha256,
            'sqlite' => $allPass($upgradeByEngine['sqlite'], 2) ? 'PASS' : 'FAIL',
            'mysql' => $allPass($upgradeByEngine['mysql'], 2) ? 'PASS' : 'FAIL',
            'mariadb' => $allPass($upgradeByEngine['mariadb'], 2) ? 'PASS' : 'FAIL',
        ],
        'matrix' => $matrix,
        'artifact' => [
            'filename' => basename($artifactPath),
            'sha256' => $artifactSha256,
            'payload_sha256' => (string) $release['payload_sha256'],
            'source_manifest_digest' => (string) $release['source_manifest_digest'],
            'mandatory_gate_evidence_sha256' => $gateSha256,
            'signing_key_id' => (string) $release['signing_key_id'],
            'signing_key_fingerprint' => (string) $release['signing_key_fingerprint'],
            'trust_level' => (string) $release['trust_level'],
        ],
        'verification' => [
            'package_verifier' => 'PRODUCTION_RELEASE_VERIFIED',
            'updater' => $allPass($updaterCells, 2) ? 'PASS' : 'FAIL',
            'production_signature' => 'PASS',
            'anti_rollback' => $allPass($antiRollbackCells, 2) ? 'PASS' : 'FAIL',
            'evidence_tree_identity' => (
                ($git['clean_tree'] ?? false) === true
                && hash_equals((string) $git['commit_sha'], (string) $release['commit_sha'])
                && hash_equals((string) $git['tree_hash'], (string) $release['tree_hash'])
            ) ? 'PASS' : 'FAIL',
        ],
        'mandatory_failures' => (int) ($gate['total_fail'] ?? -1),
        'mandatory_skips' => (int) ($gate['total_skip'] ?? -1),
    ];
    $verificationValues = array_values($evidence['verification']);
    if (
        $evidence['mandatory_failures'] !== 0
        || $evidence['mandatory_skips'] !== 0
        || in_array('FAIL', $verificationValues, true)
        || in_array('FAIL', array_values(array_intersect_key($evidence['legacy_upgrade'], array_flip(['sqlite', 'mysql', 'mariadb']))), true)
    ) {
        throw new RuntimeException('Final evidence contains a mandatory failure.');
    }

    if (!is_dir($outputPath) && !mkdir($outputPath, 0770, true) && !is_dir($outputPath)) {
        throw new RuntimeException('Cannot create release evidence directory.');
    }
    $jsonPath = $outputPath . '/RELEASE-EVIDENCE.json';
    $markdownPath = $outputPath . '/RELEASE-EVIDENCE.md';
    $json = json_encode($evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    if (file_put_contents($jsonPath, $json, LOCK_EX) === false) {
        throw new RuntimeException('Cannot write release evidence JSON.');
    }

    $lines = [
        '# VPN Cabinet 0.4.0 production release evidence',
        '',
        '- Tag: `' . $evidence['source']['tag'] . '` (`git verify-tag`: PASS)',
        '- Commit: `' . $evidence['source']['commit_sha'] . '`',
        '- Tree: `' . $evidence['source']['tree_hash'] . '`',
        '- Versions: app `' . $evidence['versions']['app'] . '`, schema `' . $evidence['versions']['schema'] . '`',
        '- Exact 0.3.42 upgrade: SQLite PASS, MySQL PASS, MariaDB PASS',
        '- Artifact: `' . $evidence['artifact']['filename'] . '`, SHA-256 `' . $evidence['artifact']['sha256'] . '`',
        '- Payload SHA-256: `' . $evidence['artifact']['payload_sha256'] . '`',
        '- Source manifest digest: `' . $evidence['artifact']['source_manifest_digest'] . '`',
        '- Signing key: `' . $evidence['artifact']['signing_key_id'] . '` / `' . $evidence['artifact']['signing_key_fingerprint'] . '`',
        '- Trust level: `production`',
        '- Independent verifier: `PRODUCTION_RELEASE_VERIFIED`',
        '- Anti-rollback: PASS',
        '- Mandatory failures: 0',
        '- Mandatory skips: 0',
        '',
        '## Runtime matrix',
        '',
        '| Cell | PHP | Database | Pass | Fail | Skip | Upgrade | Report SHA-256 |',
        '|---|---|---|---:|---:|---:|---|---|',
    ];
    foreach ($matrix as $cell) {
        $lines[] = sprintf(
            '| %s | %s | %s %s | %d | %d | %d | %s | `%s` |',
            $cell['cell_id'],
            $cell['php'],
            $cell['database'] ?? 'SQLite',
            $cell['db_version'],
            $cell['pass'],
            $cell['fail'],
            $cell['skip'],
            $cell['upgrade_status'],
            $cell['report_sha256'],
        );
    }
    if (file_put_contents($markdownPath, implode(PHP_EOL, $lines) . PHP_EOL, LOCK_EX) === false) {
        throw new RuntimeException('Cannot write release evidence Markdown.');
    }
    echo 'RELEASE_EVIDENCE_CREATED ' . $jsonPath . PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, 'RELEASE_EVIDENCE_BLOCKED ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
