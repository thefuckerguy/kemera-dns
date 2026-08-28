<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/bootstrap.php';

use Vpn\Cabinet\Backup\BackupService;
use Vpn\Cabinet\Backup\PrivateOutputFile;

$fail = static function (string $message, int $status = 1): never {
    fwrite(STDERR, $message . PHP_EOL);
    exit($status);
};

$archivePath = (string) ($argv[1] ?? '');
$outputPath = (string) ($argv[2] ?? '');
if ($archivePath === '' || $outputPath === '' || !is_file($archivePath) || is_link($archivePath)) {
    $fail("Usage: php bin/decrypt-backup.php /path/full-backup.zip /path/decrypted-inner.zip [--password-fd=N]\nPassword is read from a protected FD or stdin.", 2);
}

$passwordFd = null;
foreach (array_slice($argv, 3) as $argument) {
    if (preg_match('/^--password-fd=([3-9]|[1-9][0-9]+)$/', (string) $argument, $match) === 1) {
        $passwordFd = (int) $match[1];
        continue;
    }
    $fail('Unknown argument', 2);
}

$passwordStream = STDIN;
$terminalEchoDisabled = false;
if ($passwordFd !== null) {
    $passwordStream = fopen('php://fd/' . $passwordFd, 'rb');
    if ($passwordStream === false) {
        $fail('Cannot open password FD');
    }
} elseif (function_exists('stream_isatty') && stream_isatty(STDIN)) {
    fwrite(STDOUT, "Backup password: ");
    $process = function_exists('proc_open')
        ? proc_open(['stty', '-echo'], [0 => STDIN, 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes)
        : false;
    if (!is_resource($process) || proc_close($process) !== 0) {
        $fail('Cannot disable terminal echo; use --password-fd=N');
    }
    $terminalEchoDisabled = true;
    register_shutdown_function(static function () use (&$terminalEchoDisabled): void {
        if (!$terminalEchoDisabled || !function_exists('proc_open')) {
            return;
        }
        $restore = proc_open(['stty', 'echo'], [0 => STDIN, 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (is_resource($restore)) {
            proc_close($restore);
        }
    });
}

try {
    $password = trim((string) fgets($passwordStream));
} finally {
    if ($passwordFd !== null && is_resource($passwordStream)) {
        fclose($passwordStream);
    }
    if ($terminalEchoDisabled && function_exists('proc_open')) {
        $restore = proc_open(['stty', 'echo'], [0 => STDIN, 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (is_resource($restore)) {
            proc_close($restore);
        }
        $terminalEchoDisabled = false;
        fwrite(STDOUT, PHP_EOL);
    }
}
if ($password === '') {
    $fail('Password is required');
}

$zip = new \ZipArchive();
if ($zip->open($archivePath) !== true) {
    $fail('Cannot open backup archive');
}
$payload = $zip->getFromName('payload.enc');
$manifestRaw = $zip->getFromName('manifest.json');
$zip->close();
if ($payload === false || $manifestRaw === false) {
    $fail('Backup archive does not contain payload.enc or manifest.json');
}
$manifest = json_decode($manifestRaw, true);
if (!is_array($manifest) || !hash_equals((string) ($manifest['payload_sha256'] ?? ''), hash('sha256', $payload))) {
    $fail('Backup payload checksum mismatch');
}

$plain = BackupService::decryptPayload($payload, $password);
PrivateOutputFile::write($outputPath, $plain);
unset($plain, $password);
fwrite(STDOUT, $outputPath . PHP_EOL);
