<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}
if (!extension_loaded('zip') || !extension_loaded('sodium')) {
    fwrite(STDERR, "PRODUCTION_RELEASE_BLOCKED PHP ext-zip and ext-sodium are required\n");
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

[$script, $artifactArgument, $keyringArgument, $gateArgument, $evidenceArgument, $outputArgument, $sourceArgument] =
    array_pad($argv, 7, '');
if (in_array('', [$artifactArgument, $keyringArgument, $gateArgument, $evidenceArgument, $outputArgument], true)) {
    fwrite(
        STDERR,
        "Usage: php bin/audit-production-release.php artifact.zip /external/keyring.json release-gate.json RELEASE-EVIDENCE.json acceptance.md [tag-checkout]\n",
    );
    exit(2);
}

$absolute = static fn (string $path): string => str_starts_with($path, '/') ? $path : BASE_PATH . '/' . $path;
$artifactPath = $absolute($artifactArgument);
$keyringPath = $absolute($keyringArgument);
$gatePath = $absolute($gateArgument);
$evidencePath = $absolute($evidenceArgument);
$outputPath = $absolute($outputArgument);
$sourcePath = realpath($sourceArgument !== '' ? $absolute($sourceArgument) : BASE_PATH);
$blockers = [];
$gates = [
    'Source' => 'FAIL',
    'Full DB matrix' => 'FAIL',
    'Exact 0.3.42 upgrade / SQLite' => 'FAIL',
    'Exact 0.3.42 upgrade / MySQL' => 'FAIL',
    'Exact 0.3.42 upgrade / MariaDB' => 'FAIL',
    'Updater' => 'FAIL',
    'Production signature' => 'FAIL',
    'Signed tag' => 'FAIL',
    'Evidence-tree identity' => 'FAIL',
];
$release = [];
$evidence = [];
$gate = [];

/** @param list<string> $command @return array{exit:int,stdout:string,stderr:string} */
$run = static function (array $command): array {
    $process = proc_open(
        $command,
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        BASE_PATH,
        array_filter(getenv(), 'is_string'),
    );
    if (!is_resource($process)) {
        return ['exit' => 1, 'stdout' => '', 'stderr' => 'cannot start verifier'];
    }
    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return ['exit' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
};

try {
    if ($sourcePath === false || !is_dir($sourcePath)) {
        throw new RuntimeException('Exact production tag checkout is unavailable.');
    }
    foreach ([$artifactPath, $keyringPath, $gatePath, $evidencePath] as $path) {
        if (!is_file($path) || is_link($path)) {
            throw new RuntimeException('Audit input is missing or unsafe: ' . basename($path));
        }
    }

    $gate = ReleaseGateContract::loadEvidence($gatePath);
    $evidence = json_decode((string) file_get_contents($evidencePath), true, 256, JSON_THROW_ON_ERROR);
    if (!is_array($evidence)) {
        throw new RuntimeException('Release evidence root is invalid.');
    }
    $archive = new ZipArchive();
    if ($archive->open($artifactPath) !== true) {
        throw new RuntimeException('Production artifact cannot be opened.');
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
        throw new RuntimeException('Production release envelope is invalid.');
    }

    $verifier = $run([
        PHP_BINARY,
        BASE_PATH . '/bin/verify-release',
        $artifactPath,
        $keyringPath,
        $gatePath,
        $sourcePath,
    ]);
    $verifierPass = $verifier['exit'] === 0 && trim($verifier['stdout']) === 'PRODUCTION_RELEASE_VERIFIED';
    if (!$verifierPass) {
        $blockers[] = 'Independent package verifier did not return PRODUCTION_RELEASE_VERIFIED.';
    }

    $git = GitTreeIdentity::capture($sourcePath);
    $sourcePass = ($git['clean_tree'] ?? false) === true
        && hash_equals((string) ($git['commit_sha'] ?? ''), (string) ($release['commit_sha'] ?? ''))
        && hash_equals((string) ($git['tree_hash'] ?? ''), (string) ($release['tree_hash'] ?? ''));
    if ($sourcePass) {
        $gates['Source'] = 'PASS';
    } else {
        $blockers[] = 'Source checkout is dirty or differs from the artifact commit/tree.';
    }

    try {
        $tagCommit = GitTreeIdentity::assertReleaseTag(
            $sourcePath,
            (string) ($release['tag'] ?? ''),
            (string) ($release['app_version'] ?? ''),
        );
        if (!hash_equals($tagCommit, (string) ($release['commit_sha'] ?? ''))) {
            throw new RuntimeException('tag commit differs');
        }
        $gates['Signed tag'] = 'PASS';
    } catch (Throwable) {
        $blockers[] = 'Production tag is absent, unsigned, invalid, or does not point to the artifact commit.';
    }

    $matrix = is_array($gate['matrix'] ?? null) ? $gate['matrix'] : [];
    $mandatoryManifest = json_decode(
        (string) file_get_contents($sourcePath . '/tests/mandatory-suites.json'),
        true,
        128,
        JSON_THROW_ON_ERROR,
    );
    $expectedCells = is_array($mandatoryManifest)
        ? array_column(ReleaseGateContract::expectedCells($mandatoryManifest), 'cell_id')
        : [];
    $actualCells = [];
    $matrixPass = $matrix !== [];
    foreach ($matrix as $cell) {
        if (!is_array($cell)) {
            $matrixPass = false;
            continue;
        }
        $actualCells[] = (string) ($cell['cell_id'] ?? '');
        if (
            ($cell['status'] ?? null) !== 'PASS'
            || ($cell['upgrade_status'] ?? null) !== 'PASS'
            || (int) ($cell['fail'] ?? -1) !== 0
            || (int) ($cell['skip'] ?? -1) !== 0
            || preg_match('/^[a-f0-9]{64}$/D', (string) ($cell['report_sha256'] ?? '')) !== 1
        ) {
            $matrixPass = false;
        }
    }
    sort($actualCells, SORT_STRING);
    sort($expectedCells, SORT_STRING);
    $matrixPass = $matrixPass
        && $actualCells === $expectedCells
        && ($gate['gate_status'] ?? null) === 'PASS'
        && (int) ($gate['total_fail'] ?? -1) === 0
        && (int) ($gate['total_skip'] ?? -1) === 0;
    if ($matrixPass) {
        $gates['Full DB matrix'] = 'PASS';
    } else {
        $blockers[] = 'Full mandatory PHP/SQLite/MySQL/MariaDB matrix is not a strict PASS with report hashes.';
    }

    foreach (['sqlite' => 'SQLite', 'mysql' => 'MySQL', 'mariadb' => 'MariaDB'] as $engine => $label) {
        $status = (string) ($evidence['legacy_upgrade'][$engine] ?? 'FAIL');
        if ($status === 'PASS') {
            $gates['Exact 0.3.42 upgrade / ' . $label] = 'PASS';
        } else {
            $blockers[] = 'Exact 0.3.42 upgrade on ' . $label . ' is not PASS.';
        }
    }

    if ($verifierPass && ($evidence['verification']['updater'] ?? null) === 'PASS') {
        $gates['Updater'] = 'PASS';
    } else {
        $blockers[] = 'Updater verification against the production artifact is not PASS.';
    }
    if (
        $verifierPass
        && ($release['trust_level'] ?? null) === 'production'
        && ($evidence['verification']['production_signature'] ?? null) === 'PASS'
    ) {
        $gates['Production signature'] = 'PASS';
    } else {
        $blockers[] = 'Production Ed25519 signature/trust verification is not PASS.';
    }

    $artifactSha256 = hash_file('sha256', $artifactPath);
    $gateSha256 = hash_file('sha256', $gatePath);
    $evidenceIdentityPass = is_string($artifactSha256)
        && is_string($gateSha256)
        && hash_equals($artifactSha256, (string) ($evidence['artifact']['sha256'] ?? ''))
        && hash_equals($gateSha256, (string) ($evidence['artifact']['mandatory_gate_evidence_sha256'] ?? ''))
        && hash_equals((string) ($release['commit_sha'] ?? ''), (string) ($evidence['source']['commit_sha'] ?? ''))
        && hash_equals((string) ($release['tree_hash'] ?? ''), (string) ($evidence['source']['tree_hash'] ?? ''))
        && ($evidence['verification']['evidence_tree_identity'] ?? null) === 'PASS';
    if ($evidenceIdentityPass) {
        $gates['Evidence-tree identity'] = 'PASS';
    } else {
        $blockers[] = 'Release evidence does not identify the exact artifact, gate, commit and tree.';
    }
} catch (Throwable $exception) {
    $blockers[] = $exception->getMessage();
}

$blockers = array_values(array_unique($blockers));
$approved = $blockers === [] && count(array_filter($gates, static fn (string $status): bool => $status !== 'PASS')) === 0;
$decision = $approved ? 'PRODUCTION RELEASE APPROVED' : 'PRODUCTION RELEASE BLOCKED';
$lines = [
    '# VPN Cabinet 0.4.0 production acceptance audit',
    '',
    'This is a post-artifact audit of the exact production tag and package, not a retained aggregate verdict.',
    '',
    '- Tag: `' . (string) ($release['tag'] ?? '<unavailable>') . '`',
    '- Commit: `' . (string) ($release['commit_sha'] ?? '<unavailable>') . '`',
    '- Artifact: `' . basename($artifactPath) . '`',
    '- Mandatory failures: ' . (string) ($gate['total_fail'] ?? 'unknown'),
    '- Mandatory skips: ' . (string) ($gate['total_skip'] ?? 'unknown'),
    '',
    '## Gates',
    '',
    '| Gate | Status |',
    '|---|---|',
];
foreach ($gates as $name => $status) {
    $lines[] = '| ' . $name . ' | ' . $status . ' |';
}
$lines[] = '';
$lines[] = '## Final decision';
$lines[] = '';
$lines[] = '**' . $decision . '**';
$lines[] = '';
if ($approved) {
    $lines[] = '## Accepted known limitations';
    $lines[] = '';
    foreach (['SUB-01', 'SUB-02', 'SUB-03', 'CRON-01', 'ADMIN-01', 'INFRA-04', 'CSPR-06', 'PRIV-01', 'FUB-09/CSPR-04', 'T20 external/provider limitation'] as $limitation) {
        $lines[] = '- ' . $limitation;
    }
} else {
    $lines[] = '## Release blockers';
    $lines[] = '';
    foreach ($blockers as $blocker) {
        $lines[] = '- ' . $blocker;
    }
}

$outputDirectory = dirname($outputPath);
if (!is_dir($outputDirectory) && !mkdir($outputDirectory, 0770, true) && !is_dir($outputDirectory)) {
    fwrite(STDERR, "PRODUCTION_RELEASE_BLOCKED Cannot create acceptance output directory.\n");
    exit(1);
}
if (file_put_contents($outputPath, implode(PHP_EOL, $lines) . PHP_EOL, LOCK_EX) === false) {
    fwrite(STDERR, "PRODUCTION_RELEASE_BLOCKED Cannot write acceptance report.\n");
    exit(1);
}

echo $decision . PHP_EOL;
exit($approved ? 0 : 1);
