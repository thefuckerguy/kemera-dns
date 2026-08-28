<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("Запускайте установщик из командной строки.\n");
}

$root = dirname(__DIR__);
$envPath = $root . '/.env';
if (is_link($envPath)) {
    fwrite(STDERR, "Файл .env не должен быть символической ссылкой.\n");
    exit(1);
}
if (!is_file($envPath)) {
    fwrite(STDERR, "Файл .env не найден. Скопируйте .env.example в .env, заполните адреса, базу и токены.\n");
    exit(1);
}

$writeEnv = static function (string $path, string $contents): void {
    if (is_link($path) || !is_file($path)) {
        throw new RuntimeException('Небезопасный целевой файл .env.');
    }
    $temporaryPath = $path . '.installing-' . bin2hex(random_bytes(8));
    $previousUmask = umask(0077);
    try {
        $handle = fopen($temporaryPath, 'xb');
    } finally {
        umask($previousUmask);
    }
    if ($handle === false) {
        throw new RuntimeException('Не удалось создать временный .env.');
    }
    try {
        try {
            if (!chmod($temporaryPath, 0600)) {
                throw new RuntimeException('Не удалось ограничить права временного .env.');
            }
            $written = 0;
            $length = strlen($contents);
            while ($written < $length) {
                $chunk = fwrite($handle, substr($contents, $written));
                if ($chunk === false || $chunk === 0) {
                    throw new RuntimeException('Не удалось записать .env.');
                }
                $written += $chunk;
            }
            if (!fflush($handle) || (function_exists('fsync') && !fsync($handle))) {
                throw new RuntimeException('Не удалось синхронизировать .env.');
            }
        } finally {
            fclose($handle);
        }
    } catch (Throwable $exception) {
        @unlink($temporaryPath);
        throw $exception;
    }
    if (!rename($temporaryPath, $path)) {
        @unlink($temporaryPath);
        throw new RuntimeException('Не удалось атомарно обновить .env.');
    }
    if (!chmod($path, 0600)) {
        throw new RuntimeException('Не удалось ограничить права .env.');
    }
    clearstatcache(true, $path);
    if (((int) fileperms($path) & 0077) !== 0) {
        throw new RuntimeException('Файл .env должен быть доступен только владельцу.');
    }
};

$env = file_get_contents($envPath);
if ($env === false) {
    fwrite(STDERR, "Не удалось прочитать .env\n");
    exit(1);
}
if (preg_match('/^APP_INSTALLED\s*=\s*true\s*$/mi', $env) === 1) {
    fwrite(STDERR, "Установка уже завершена. Повторный bootstrap запрещён.\n");
    exit(1);
}
if (preg_match('/^APP_KEY=(?:base64:GENERATE_WITH_BIN_INSTALL)?\s*$/m', $env)) {
    $key = 'base64:' . base64_encode(random_bytes(32));
    $env = preg_replace('/^APP_KEY=.*$/m', 'APP_KEY=' . $key, $env);
    echo "APP_KEY сгенерирован.\n";
}
if (!is_string($env)) {
    fwrite(STDERR, "Не удалось подготовить .env\n");
    exit(1);
}
try {
    $writeEnv($envPath, $env);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
}

$databaseConnection = preg_match('/^DB_CONNECTION=mysql\s*$/mi', $env) ? 'mysql' : 'sqlite';
$extensions = ['curl', 'fileinfo', 'json', 'mbstring', 'openssl', 'pdo', 'sodium', 'zip', $databaseConnection === 'mysql' ? 'pdo_mysql' : 'pdo_sqlite'];
foreach ($extensions as $extension) {
    if (!extension_loaded($extension)) {
        fwrite(STDERR, "Не установлено расширение PHP: {$extension}\n");
        exit(1);
    }
}

require $root . '/bootstrap.php';

use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Install\InstallationState;

$configurationErrors = [];
$urls = [
    'APP_URL' => (string) Config::get('app.url'),
    'CABINET_URL' => (string) Config::get('app.cabinet_url'),
    'ADMIN_URL' => (string) Config::get('app.admin_url'),
    'SUBSCRIPTION_URL' => (string) Config::get('app.subscription_url'),
];
$hosts = [];
foreach ($urls as $name => $url) {
    $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
    if (parse_url($url, PHP_URL_SCHEME) !== 'https' || $host === '' || str_ends_with($host, '.example.ru')) {
        $configurationErrors[] = "{$name} должен содержать реальный HTTPS-адрес";
    }
    $hosts[$name] = $host;
}
if ($hosts['APP_URL'] !== $hosts['CABINET_URL']) {
    $configurationErrors[] = 'APP_URL должен совпадать с доменом CABINET_URL';
}
if (count(array_unique([$hosts['CABINET_URL'], $hosts['ADMIN_URL'], $hosts['SUBSCRIPTION_URL']])) !== 3) {
    $configurationErrors[] = 'CABINET_URL, ADMIN_URL и SUBSCRIPTION_URL должны быть тремя разными доменами';
}

$required = [
    'APP_KEY' => (string) Config::get('app.key'),
];
if (!Database::isSqlite()) {
    $required += [
        'DB_DATABASE' => (string) Config::get('database.database'),
        'DB_USERNAME' => (string) Config::get('database.username'),
        'DB_PASSWORD' => (string) Config::get('database.password'),
    ];
}
foreach ($required as $name => $value) {
    if ($value === '' || str_contains(strtolower($value), 'change_me')) {
        $configurationErrors[] = "{$name} не заполнен";
    }
}
$appKey = (string) Config::get('app.key');
$decodedKey = str_starts_with($appKey, 'base64:') ? base64_decode(substr($appKey, 7), true) : false;
if ($decodedKey === false || strlen($decodedKey) < 32) {
    $configurationErrors[] = 'APP_KEY должен быть base64-ключом не короче 32 байт';
}
if ($configurationErrors !== []) {
    fwrite(STDERR, "Исправьте .env перед установкой:\n- " . implode("\n- ", array_unique($configurationErrors)) . "\n");
    exit(1);
}

$schema = file_get_contents($root . (Database::isSqlite() ? '/database/schema.sqlite.sql' : '/database/schema.sql'));
$seed = file_get_contents($root . (Database::isSqlite() ? '/database/seed.sqlite.sql' : '/database/seed.sql'));
if ($schema === false || $seed === false) {
    fwrite(STDERR, "Не найдены SQL-файлы установки.\n");
    exit(1);
}

try {
    $pdo = Database::connection();
    $pdo->exec($schema);
    $pdo->exec($seed);
} catch (Throwable $exception) {
    fwrite(STDERR, "Ошибка базы данных: {$exception->getMessage()}\n");
    exit(1);
}

$options = getopt('', ['admin::', 'password::', 'name::']);
$username = trim((string) ($options['admin'] ?? ''));
if ($username === '') {
    $username = trim((string) readline('Логин владельца: '));
}
$displayName = trim((string) ($options['name'] ?? ''));
if ($displayName === '') {
    $displayName = trim((string) readline('Имя владельца: '));
}
$password = (string) ($options['password'] ?? '');
if ($password === '') {
    echo 'Пароль владельца: ';
    if (DIRECTORY_SEPARATOR === '/' && \function_exists('shell_exec')) {
        @shell_exec('stty -echo');
    }
    $password = trim((string) fgets(STDIN));
    if (DIRECTORY_SEPARATOR === '/' && \function_exists('shell_exec')) {
        @shell_exec('stty echo');
    }
    echo PHP_EOL;
}
if (!preg_match('/^[a-zA-Z0-9_.-]{3,64}$/', $username) || mb_strlen($password) < 12) {
    fwrite(STDERR, "Логин должен содержать 3–64 допустимых символа, пароль — не менее 12 символов.\n");
    exit(1);
}
$displayName = $displayName !== '' ? $displayName : $username;
$stmt = $pdo->prepare(Database::isSqlite()
    ? 'INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES (?,?,?,"owner",1)
       ON CONFLICT(username) DO UPDATE SET password_hash=excluded.password_hash,display_name=excluded.display_name,role="owner",is_active=1'
    : 'INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES (?,?,?,"owner",1)
       ON DUPLICATE KEY UPDATE password_hash=VALUES(password_hash),display_name=VALUES(display_name),role="owner",is_active=1');
$stmt->execute([$username, password_hash($password, PASSWORD_DEFAULT), $displayName]);

foreach ([$root . '/storage/logs', $root . '/storage/cache', $root . '/storage/updates', $root . '/storage/backups', $root . '/storage/backups/system', $root . '/storage/imports'] as $directory) {
    if (!is_dir($directory)) {
        mkdir($directory, 0770, true);
    }
}

$env = (string) file_get_contents($envPath);
$env = preg_replace('/^APP_INSTALLED=.*$/m', 'APP_INSTALLED=true', $env, -1, $installedFlagReplacements);
if (!is_string($env)) {
    fwrite(STDERR, "Не удалось завершить запись .env\n");
    exit(1);
}
if ($installedFlagReplacements === 0) {
    $env = rtrim($env, "\r\n") . "\nAPP_INSTALLED=true\n";
}
try {
    $writeEnv($envPath, $env);
    (new InstallationState())->seal();
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
}

echo "\nУстановка завершена.\n";
echo "1. Настройте три сайта aaPanel с document root: {$root}/public\n";
echo "2. Запустите: php {$root}/bin/set-telegram-webhook.php\n";
echo "3. Добавьте cron каждую минуту: php {$root}/bin/cron.php\n";
