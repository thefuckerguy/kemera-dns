<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Http;

use RuntimeException;
use Throwable;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;
use Vpn\Cabinet\Core\Web;
use Vpn\Cabinet\Install\BootstrapTokenService;
use Vpn\Cabinet\Install\InvalidBootstrapToken;
use Vpn\Cabinet\Install\InstallationState;
use Vpn\Cabinet\Install\InstallerAccessPolicy;

final class InstallerController
{
    private readonly BootstrapTokenService $bootstrapTokens;
    private readonly InstallationState $installationState;

    public function __construct(
        ?BootstrapTokenService $bootstrapTokens = null,
        ?InstallationState $installationState = null,
    ) {
        $this->bootstrapTokens = $bootstrapTokens ?? new BootstrapTokenService();
        $this->installationState = $installationState ?? new InstallationState();
    }

    public function show(): void
    {
        if ($this->disabled()) {
            $this->denyPermanently();
        }
        http_response_code(InstallerAccessPolicy::FRESH_ANONYMOUS_STATUS);
        $missing = $this->missingRequirements();
        $defaults = $this->domainDefaults();
        $this->render([
            'missing' => $missing,
            'defaults' => $defaults,
            'error' => 'Web-установщик закрыт. Для продолжения нужен одноразовый bootstrap token из CLI.',
        ]);
    }

    public function install(): void
    {
        if ($this->disabled()) {
            $this->denyPermanently();
        }
        Web::requireCsrf();
        $defaults = $this->safeDefaults($_POST);

        try {
            $credentials = $this->bootstrapTokens->consume(
                (string) ($_POST['bootstrap_token'] ?? ''),
                function (): array {
                    $missing = $this->missingRequirements();
                    if ($missing !== []) {
                        throw new RuntimeException('На сервере не хватает обязательных модулей PHP: ' . implode(', ', $missing) . '.');
                    }
                    $cabinet = $this->normalizeUrl((string) ($_POST['cabinet_domain'] ?? ''), 'кабинета');
                    $admin = $this->normalizeUrl((string) ($_POST['admin_domain'] ?? ''), 'админ-панели');
                    $subscription = $this->normalizeUrl((string) ($_POST['subscription_domain'] ?? ''), 'подписки');
                    $hosts = array_map(static fn (string $url): string => (string) parse_url($url, PHP_URL_HOST), [$cabinet, $admin, $subscription]);
                    if (count(array_unique($hosts)) !== 3) {
                        throw new RuntimeException('Укажите три разных домена.');
                    }
                    if (!is_writable(BASE_PATH)) {
                        throw new RuntimeException('Каталог проекта недоступен PHP для записи .env. В aaPanel назначьте владельцем сайта www.');
                    }

                    return $this->createInstallation($cabinet, $admin, $subscription);
                },
            );
            $this->render([
                'success' => true,
                'adminUrl' => $credentials['admin_url'] . '/admin',
                'cabinetUrl' => $credentials['cabinet_url'],
                'subscriptionUrl' => $credentials['subscription_url'],
                'username' => $credentials['username'],
                'password' => $credentials['password'],
            ]);
        } catch (InvalidBootstrapToken) {
            http_response_code(InstallerAccessPolicy::FRESH_ANONYMOUS_STATUS);
            $this->render([
                'missing' => [],
                'defaults' => $defaults,
                'error' => 'Доступ запрещён: bootstrap token недействителен, истёк, уже использован или занят другим запросом.',
            ]);
        } catch (Throwable $exception) {
            http_response_code(422);
            $this->render(['missing' => [], 'defaults' => $defaults, 'error' => $exception->getMessage()]);
        }
    }

    /** @return array{username:string,password:string,cabinet_url:string,admin_url:string,subscription_url:string} */
    private function createInstallation(string $cabinet, string $admin, string $subscription): array
    {
        foreach (['storage', 'storage/cache', 'storage/logs', 'storage/updates', 'storage/backups', 'storage/backups/system', 'storage/imports'] as $relative) {
            $directory = BASE_PATH . '/' . $relative;
            if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
                throw new RuntimeException('Не удалось создать ' . $relative);
            }
        }
        if (!is_writable(BASE_PATH . '/storage')) {
            throw new RuntimeException('Каталог storage недоступен PHP для записи.');
        }

        $databasePath = BASE_PATH . '/storage/database.sqlite';
        if (is_file($databasePath)) {
            throw new RuntimeException('Обнаружена существующая storage/database.sqlite. Удалите её только если это незавершённая новая установка.');
        }
        if (is_file(BASE_PATH . '/.env') || is_link(BASE_PATH . '/.env')) {
            throw new RuntimeException('Обнаружен .env. Web-установка для этого deployment отключена.');
        }

        $appKey = 'base64:' . base64_encode(random_bytes(32));
        $password = Id::token(18);
        $username = 'admin';
        $temporaryEnv = BASE_PATH . '/.env.installing-' . bin2hex(random_bytes(8));
        $createdDatabase = false;

        try {
            Database::configure(['connection' => 'sqlite', 'path' => $databasePath]);
            $pdo = Database::connection();
            $createdDatabase = true;
            $schema = file_get_contents(BASE_PATH . '/database/schema.sqlite.sql');
            $seed = file_get_contents(BASE_PATH . '/database/seed.sqlite.sql');
            if ($schema === false || $seed === false) {
                throw new RuntimeException('Не найдены файлы быстрой установки.');
            }
            $pdo->exec($schema);
            $pdo->exec($seed);
            $stmt = $pdo->prepare('INSERT INTO admins (username,password_hash,display_name,role,is_active) VALUES (?,?,?,"owner",1)');
            $stmt->execute([$username, password_hash($password, PASSWORD_DEFAULT), 'Владелец']);

            $env = $this->envContents($cabinet, $admin, $subscription, $databasePath, $appKey);
            $this->writeEnvFile($temporaryEnv, $env);
            @chmod($databasePath, 0660);
            $this->installationState->seal();
            return [
                'username' => $username,
                'password' => $password,
                'cabinet_url' => $cabinet,
                'admin_url' => $admin,
                'subscription_url' => $subscription,
            ];
        } catch (Throwable $exception) {
            @unlink($temporaryEnv);
            if ($createdDatabase && !is_file(BASE_PATH . '/.env')) {
                @unlink($databasePath);
                @unlink($databasePath . '-wal');
                @unlink($databasePath . '-shm');
            }
            throw $exception;
        }
    }

    private function envContents(string $cabinet, string $admin, string $subscription, string $databasePath, string $appKey): string
    {
        $values = [
            'APP_NAME' => 'DNS Cabinet',
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'APP_INSTALLED' => 'true',
            'APP_URL' => $cabinet,
            'CABINET_URL' => $cabinet,
            'ADMIN_URL' => $admin,
            'SUBSCRIPTION_URL' => $subscription,
            'APP_TIMEZONE' => 'Europe/Moscow',
            'APP_KEY' => $appKey,
            'SESSION_NAME' => 'vpn_cabinet',
            'DB_CONNECTION' => 'sqlite',
            'DB_PATH' => $databasePath,
            'TELEGRAM_BOT_TOKEN' => '',
            'TELEGRAM_BOT_USERNAME' => '',
            'TELEGRAM_WEBHOOK_SECRET' => '',
            'TELEGRAM_SUPPORT_FORUM_ID' => '',
            'CRYPTOPAY_TOKEN' => '',
            'CRYPTOPAY_API_URL' => 'https://pay.crypt.bot/api',
            'YOOKASSA_SHOP_ID' => '',
            'YOOKASSA_SECRET_KEY' => '',
            'YOOKASSA_VAT_CODE' => '1',
            'YOOKASSA_RECEIPT_ENABLED' => 'true',
            'TRUST_PROXY' => 'false',
            'DEVICE_ID_HEADERS' => 'x-hwid,x-device-id,x-client-id,x-installation-id',
            'SUBSCRIPTION_CACHE_SECONDS' => '30',
            'MAX_UPDATE_ZIP_MB' => '50',
            'MAX_UPDATE_ENTRIES' => '2000',
            'MAX_UPDATE_FILE_MB' => '16',
            'MAX_UPDATE_UNCOMPRESSED_MB' => '128',
            'MAX_UPDATE_COMPRESSION_RATIO' => '100',
            'MAX_UPDATE_MANIFEST_BYTES' => '1048576',
            'UPDATE_INSTALL_CLAIM_SECONDS' => '900',
            'UPDATE_SIGNATURE_CLOCK_SKEW_SECONDS' => '300',
            'UPDATE_KEYRING_PATH' => dirname(BASE_PATH) . '/vpn-cabinet-update-keys.json',
        ];
        $lines = [];
        foreach ($values as $key => $value) {
            $lines[] = $key . '=' . $value;
        }
        return implode("\n", $lines) . "\n";
    }

    private function normalizeUrl(string $input, string $label): string
    {
        $input = trim(mb_strtolower($input));
        if ($input === '') {
            throw new RuntimeException('Укажите домен ' . $label . '.');
        }
        $url = str_contains($input, '://') ? $input : 'https://' . $input;
        $parts = parse_url($url);
        $host = (string) ($parts['host'] ?? '');
        $path = (string) ($parts['path'] ?? '');
        if (($parts['scheme'] ?? '') !== 'https' || $host === '' || ($path !== '' && $path !== '/') || isset($parts['query'], $parts['fragment'], $parts['user'], $parts['pass'])) {
            throw new RuntimeException('Домен ' . $label . ' должен быть HTTPS-адресом без пути.');
        }
        if (preg_match('/^[a-z0-9.-]+$/', $host) !== 1 || !str_contains($host, '.') || str_starts_with($host, '.') || str_ends_with($host, '.')) {
            throw new RuntimeException('Некорректный домен ' . $label . '.');
        }
        return 'https://' . $host . (isset($parts['port']) ? ':' . (int) $parts['port'] : '');
    }

    /** @return list<string> */
    private function missingRequirements(): array
    {
        $missing = [];
        foreach (['curl', 'fileinfo', 'json', 'mbstring', 'openssl', 'pdo', 'pdo_sqlite', 'sodium', 'zip'] as $extension) {
            if (!extension_loaded($extension)) {
                $missing[] = 'PHP ' . $extension;
            }
        }
        return $missing;
    }

    /** @return array<string,string> */
    private function domainDefaults(): array
    {
        $host = strtolower(preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')) ?? '');
        return [
            'cabinet_domain' => $host,
            'admin_domain' => $host !== '' ? 'admin.' . $host : '',
            'subscription_domain' => $host !== '' ? 'sub.' . $host : '',
        ];
    }

    private function disabled(): bool
    {
        return $this->installationState->isSealed();
    }

    /** @param array<string,mixed> $input @return array<string,string> */
    private function safeDefaults(array $input): array
    {
        return [
            'cabinet_domain' => trim((string) ($input['cabinet_domain'] ?? '')),
            'admin_domain' => trim((string) ($input['admin_domain'] ?? '')),
            'subscription_domain' => trim((string) ($input['subscription_domain'] ?? '')),
        ];
    }

    private function denyPermanently(): never
    {
        http_response_code(InstallerAccessPolicy::PERMANENTLY_DISABLED_STATUS);
        exit('Not found');
    }

    private function writeEnvFile(string $temporaryPath, string $contents): void
    {
        $envPath = BASE_PATH . '/.env';
        if (is_link($temporaryPath) || is_link($envPath) || file_exists($temporaryPath) || file_exists($envPath)) {
            throw new RuntimeException('Безопасное создание .env невозможно: целевой файл уже существует.');
        }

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

        if (!link($temporaryPath, $envPath)) {
            throw new RuntimeException('Не удалось атомарно активировать .env.');
        }
        @unlink($temporaryPath);
        clearstatcache(true, $envPath);
        if (((int) fileperms($envPath) & 0077) !== 0) {
            throw new RuntimeException('Файл .env должен быть доступен только владельцу.');
        }
    }

    private function render(array $data): void
    {
        extract($data, EXTR_SKIP);
        require BASE_PATH . '/views/install.php';
    }
}
