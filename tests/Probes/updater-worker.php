<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Update\UpdateService;

[$script, $role, $root, $package, $databasePath, $keyring, $barrier] = array_pad($argv, 7, '');
if (!in_array($role, ['leader', 'contender'], true) || in_array('', [$root, $package, $databasePath, $keyring, $barrier], true)) {
    throw new RuntimeException('Updater worker arguments are incomplete.');
}

$database = ['connection' => 'sqlite', 'path' => $databasePath];
Database::configure($database);
Config::set('database', $database);
Config::set('updates', [
    'max_zip_mb' => 16,
    'max_entries' => 2000,
    'max_file_mb' => 16,
    'max_uncompressed_mb' => 128,
    'max_compression_ratio' => 100,
    'max_manifest_bytes' => 1048576,
    'install_claim_seconds' => 900,
    'signature_clock_skew_seconds' => 300,
    'trust_level' => 'test',
    'keyring_path' => $keyring,
]);

$ready = $barrier . '/leader-ready';
$release = $barrier . '/release-leader';
$deadline = static fn (): float => microtime(true) + 10.0;
$waitFor = static function (string $path, float $until): void {
    while (!is_file($path)) {
        if (microtime(true) >= $until) {
            throw new RuntimeException('Updater worker barrier timeout: ' . basename($path));
        }
        usleep(10000);
    }
};

try {
    if ($role === 'leader') {
        $service = new UpdateService($root, static function (string $point) use ($ready, $release, $deadline, $waitFor): void {
            if ($point !== 'signature_verified') {
                return;
            }
            if (file_put_contents($ready, 'ready', LOCK_EX) === false) {
                throw new RuntimeException('Cannot publish updater leader barrier.');
            }
            $waitFor($release, $deadline());
        });
        $updateId = $service->installPackage(1, $package);
        echo json_encode(['role' => $role, 'result' => 'installed', 'update_id' => $updateId], JSON_THROW_ON_ERROR) . PHP_EOL;
        exit(0);
    }

    $waitFor($ready, $deadline());
    try {
        (new UpdateService($root))->installPackage(1, $package);
        $result = 'unexpected_install';
    } catch (RuntimeException $exception) {
        $result = $exception->getMessage();
    } finally {
        if (file_put_contents($release, 'release', LOCK_EX) === false) {
            throw new RuntimeException('Cannot release updater leader barrier.');
        }
    }
    echo json_encode(['role' => $role, 'result' => $result], JSON_THROW_ON_ERROR) . PHP_EOL;
    exit($result === 'update_in_progress' ? 0 : 1);
} catch (Throwable $exception) {
    if ($role === 'contender') {
        @file_put_contents($release, 'release', LOCK_EX);
    }
    fwrite(STDERR, $exception::class . ': ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
