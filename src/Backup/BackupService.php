<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Backup;

use PDO;
use RuntimeException;
use Throwable;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;
use Vpn\Cabinet\Core\Logger;
use Vpn\Cabinet\Core\SettingsService;
use Vpn\Cabinet\Release\ReleaseIdentity;
use Vpn\Cabinet\Telegram\TelegramApi;
use ZipArchive;

final class BackupService
{
    private const FORMAT = 'vpn-cabinet-backup-v1';
    private const PAYLOAD_MAGIC = 'VPNCABINET1';
    private const PBKDF2_ITERATIONS = 200000;
    private const MAX_ENCRYPTION_BYTES = 128 * 1024 * 1024;
    private const SAFE_TABLES = [
        'plans' => '*',
        'plan_periods' => '*',
        'vpn_nodes' => 'id,name,base_url,api_mode,subscription_url_template,verify_tls,is_active,last_check_status,last_check_message,last_checked_at,created_at,updated_at',
        'vpn_node_settings' => '*',
        'vpn_inbounds' => '*',
        'vpn_inbound_order' => '*',
        'plan_targets' => '*',
        'support_faq_categories' => '*',
        'support_faq_items' => '*',
        'bot_menu_buttons' => '*',
        'reply_templates' => '*',
        'instructions' => '*',
        'subscription_notes' => '*',
        'catalog_products' => '*',
    ];

    public function __construct(
        private readonly TelegramApi $telegram = new TelegramApi(),
        private readonly SettingsService $settings = new SettingsService(),
        private readonly mixed $faultInjector = null,
    ) {
    }

    /** @return array<string,mixed> */
    public function createFull(?int $adminId = null): array
    {
        $password = trim((string) ($this->settings->all()['backups.encryption_password'] ?? Config::get('backups.encryption_password', '')));
        if (mb_strlen($password) < 12) {
            throw new RuntimeException('Для полного бекапа задайте пароль шифрования длиной не менее 12 символов.');
        }
        $directory = $this->backupDirectory();
        $this->cleanupTemporaryRuns();
        $id = Id::uuid();
        $stamp = date('Ymd-His');
        $runDirectory = $this->createRunDirectory($id);
        $filename = 'vpn-cabinet-full-' . $stamp . '-' . substr(str_replace('-', '', $id), 0, 10) . '-v' . $this->version() . '.zip';
        $archivePath = $directory . '/' . $filename;
        register_shutdown_function(fn (): bool => $this->removeWorkDirectory($runDirectory));
        try {
            $innerPath = $this->createPrivateFile($runDirectory, 'inner.zip');
            $payloadPath = $this->createPrivateFile($runDirectory, 'payload.enc');
            $snapshotPath = $runDirectory . '/database.sqlite';
            $this->createExclusivePath($archivePath, 0600);
            $innerManifest = $this->createInnerArchive($innerPath, $snapshotPath, $runDirectory);
            $this->injectFault('plaintext_ready');
            $this->encryptFile($innerPath, $payloadPath, $password);
            $outerManifest = [
                'format' => self::FORMAT,
                'type' => 'full',
                'product' => 'vpn-cabinet',
                'version' => $this->version(),
                'created_at' => date(DATE_ATOM),
                'cipher' => 'AES-256-GCM',
                'kdf' => 'PBKDF2-HMAC-SHA256',
                'kdf_iterations' => self::PBKDF2_ITERATIONS,
                'payload' => 'payload.enc',
                'payload_sha256' => hash_file('sha256', $payloadPath),
                'inner_manifest_sha256' => hash('sha256', json_encode($innerManifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
            ];
            $zip = new ZipArchive();
            if ($zip->open($archivePath, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Не удалось создать полный ZIP-бекап.');
            }
            $zip->addFromString('manifest.json', json_encode($outerManifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $zip->addFromString('README.txt', "DNS Cabinet full backup\n\nФайл payload.enc зашифрован отдельным паролем резервных копий. Пароль не хранится в архиве и не отправляется в Telegram.\n");
            $zip->addFile($payloadPath, 'payload.enc');
            if (!$zip->close() || !chmod($archivePath, 0600)) {
                throw new RuntimeException('Не удалось безопасно завершить полный ZIP-бекап.');
            }
            $record = $this->register('full', $filename, $archivePath, $adminId);
            $this->cleanupRetention($this->retentionDays());
            return $record;
        } catch (Throwable $exception) {
            if (is_file($archivePath) && !is_link($archivePath)) {
                @unlink($archivePath);
            }
            throw $exception;
        } finally {
            $this->removeWorkDirectory($runDirectory);
        }
    }

    /** @return array<string,mixed> */
    public function createSettings(?int $adminId = null): array
    {
        $directory = $this->backupDirectory();
        $filename = 'vpn-cabinet-settings-' . date('Ymd-His') . '-' . substr(Id::token(6), 0, 10) . '-v' . $this->version() . '.zip';
        $path = $directory . '/' . $filename;
        $this->createExclusivePath($path, 0600);
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            @unlink($path);
            throw new RuntimeException('Не удалось создать архив настроек.');
        }
        $closed = false;
        $creationError = null;
        try {
            $safeSettings = $this->safeSettings();
            $manifest = [
                'format' => self::FORMAT,
                'type' => 'settings',
                'product' => 'vpn-cabinet',
                'version' => $this->version(),
                'created_at' => date(DATE_ATOM),
                'contains_users' => false,
                'contains_payments' => false,
                'contains_secrets' => false,
                'excluded_bearer_tables' => ['promo_codes'],
                'tables' => [],
            ];
            $zip->addFromString('settings.json', json_encode($safeSettings, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            foreach (self::SAFE_TABLES as $table => $columns) {
                if (!$this->tableExists($table)) {
                    continue;
                }
                $rows = Database::connection()->query('SELECT ' . $columns . ' FROM ' . $table)->fetchAll(PDO::FETCH_ASSOC);
                $manifest['tables'][$table] = count($rows);
                $zip->addFromString(
                    'tables/' . $table . '.json',
                    json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                );
            }
            $zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } catch (Throwable $exception) {
            $creationError = $exception;
        } finally {
            $closed = $zip->close();
        }
        if ($creationError !== null || !$closed || !chmod($path, 0600)) {
            @unlink($path);
            if ($creationError !== null) {
                throw $creationError;
            }
            throw new RuntimeException('Не удалось безопасно завершить архив настроек.');
        }
        $record = $this->register('settings', $filename, $path, $adminId);
        $this->cleanupRetention($this->retentionDays());
        return $record;
    }

    /** @return array<string,mixed> */
    public function send(string $id, ?string $chatId = null): array
    {
        $record = $this->record($id);
        $path = $this->validatedRecordPath($record);
        $stored = $this->settings->all();
        $chatId = trim((string) ($chatId ?? $stored['backups.telegram_chat_id'] ?? Config::get('backups.telegram_chat_id', '')));
        if (preg_match('/^-?\d{5,20}$/', $chatId) !== 1) {
            throw new RuntimeException('Укажите числовой ID Telegram-чата для резервных копий.');
        }
        try {
            $label = (string) $record['backup_type'] === 'settings' ? 'Безопасный бекап настроек DNS Cabinet' : 'Полный бекап DNS Cabinet';
            $message = $this->telegram->sendDocument(
                $chatId,
                $path,
                '<b>' . $label . '</b>' . "\n" . date('d.m.Y H:i') . ' · v' . $this->version()
                . ((string) $record['backup_type'] === 'full' ? "\n" . 'Пароль шифрования храните отдельно.' : '')
            );
            Database::connection()->prepare(
                'UPDATE backup_records SET status="sent",telegram_chat_id=?,telegram_message_id=?,error_message=NULL,sent_at=? WHERE id=?'
            )->execute([$chatId, (int) ($message['message_id'] ?? 0) ?: null, Database::now(), $id]);
            return $this->record($id);
        } catch (Throwable $exception) {
            Database::connection()->prepare('UPDATE backup_records SET status="failed",telegram_chat_id=?,error_message=? WHERE id=?')
                ->execute([$chatId, mb_substr($exception->getMessage(), 0, 5000), $id]);
            throw $exception;
        }
    }

    /** @return array<string,mixed> */
    public function runScheduled(): array
    {
        $values = $this->settings->all();
        if (($values['backups.auto_enabled'] ?? '0') !== '1') {
            return ['status' => 'disabled'];
        }
        $interval = max(3, min(720, (int) ($values['backups.interval_hours'] ?? 24)));
        $lastRun = strtotime((string) ($values['backups.last_run_at'] ?? '')) ?: 0;
        if ($lastRun > 0 && $lastRun > time() - ($interval * 3600)) {
            return ['status' => 'not_due'];
        }
        try {
            $record = $this->createFull();
            $record = $this->send((string) $record['id']);
            $this->settings->saveMany([
                'backups.last_run_at' => Database::now(),
                'backups.last_sent_at' => Database::now(),
                'backups.last_error' => '',
            ]);
            $this->cleanupRetention(max(1, min(365, (int) ($values['backups.retention_days'] ?? 14))));
            return ['status' => 'sent', 'id' => $record['id'], 'size' => (int) $record['size_bytes']];
        } catch (Throwable $exception) {
            $this->settings->saveMany([
                'backups.last_run_at' => Database::now(),
                'backups.last_error' => mb_substr($exception->getMessage(), 0, 1000),
            ]);
            Logger::error('Scheduled backup failed', ['error' => $exception->getMessage()]);
            return ['status' => 'failed', 'error' => $exception->getMessage()];
        }
    }

    /** @return list<array<string,mixed>> */
    public function records(int $limit = 30): array
    {
        $limit = max(1, min(200, $limit));
        return Database::connection()->query('SELECT * FROM backup_records ORDER BY created_at DESC LIMIT ' . $limit)->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string,mixed> */
    public function record(string $id): array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM backup_records WHERE id=?');
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Резервная копия не найдена.');
    }

    public function downloadPath(string $id): string
    {
        return $this->validatedRecordPath($this->record($id));
    }

    public function cleanupRetention(int $days): int
    {
        $threshold = Database::after('-' . max(1, min(365, $days)) . ' days');
        $stmt = Database::connection()->prepare('SELECT * FROM backup_records WHERE created_at<? AND storage_path IS NOT NULL');
        $stmt->execute([$threshold]);
        $removed = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $record) {
            try {
                $path = $this->validatedRecordPath($record);
                if (is_file($path)) {
                    if (!unlink($path)) {
                        throw new RuntimeException('Не удалось удалить файл резервной копии по retention.');
                    }
                    $removed++;
                }
                Database::connection()->prepare('UPDATE backup_records SET status="deleted",storage_path=NULL,cleanup_error=NULL WHERE id=?')->execute([$record['id']]);
            } catch (Throwable $exception) {
                Database::connection()->prepare(
                    'UPDATE backup_records SET status="cleanup_failed",cleanup_attempts=cleanup_attempts+1,cleanup_error=? WHERE id=?'
                )->execute([mb_substr($exception->getMessage(), 0, 2000), $record['id']]);
            }
        }
        return $removed;
    }

    public function cleanupTemporaryRuns(): int
    {
        $root = $this->temporaryRoot();
        $threshold = time() - max(60, (int) Config::get('backups.temp_stale_seconds', 3600));
        $removed = 0;
        foreach (glob($root . '/run-*') ?: [] as $path) {
            $modified = @filemtime($path);
            if (!is_dir($path) || is_link($path) || $modified === false || $modified > $threshold) {
                continue;
            }
            if ($this->removeWorkDirectory($path)) {
                $removed++;
            }
        }
        return $removed;
    }

    public static function decryptPayload(string $payload, string $password): string
    {
        $minimum = strlen(self::PAYLOAD_MAGIC) + 16 + 12 + 16 + 1;
        if (strlen($payload) < $minimum || !str_starts_with($payload, self::PAYLOAD_MAGIC)) {
            throw new RuntimeException('Неизвестный или повреждённый формат зашифрованного бекапа.');
        }
        $offset = strlen(self::PAYLOAD_MAGIC);
        $salt = substr($payload, $offset, 16);
        $offset += 16;
        $iv = substr($payload, $offset, 12);
        $offset += 12;
        $tag = substr($payload, $offset, 16);
        $cipher = substr($payload, $offset + 16);
        $key = hash_pbkdf2('sha256', $password, $salt, self::PBKDF2_ITERATIONS, 32, true);
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($plain === false) {
            throw new RuntimeException('Не удалось расшифровать бекап. Проверьте пароль и целостность файла.');
        }
        return $plain;
    }

    /** @return array<string,mixed> */
    private function createInnerArchive(string $innerPath, string $snapshotPath, string $runDirectory): array
    {
        $zip = new ZipArchive();
        if ($zip->open($innerPath, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Не удалось создать внутренний архив полного бекапа.');
        }
        $manifest = [
            'format' => self::FORMAT,
            'type' => 'full-inner',
            'product' => 'vpn-cabinet',
            'version' => $this->version(),
            'created_at' => date(DATE_ATOM),
            'database_driver' => Database::isSqlite() ? 'sqlite' : 'mysql',
            'files' => [],
        ];
        $portableWorkDirectory = null;
        $closed = false;
        try {
            if (Database::isSqlite()) {
                Database::connection()->exec('VACUUM INTO ' . Database::connection()->quote($snapshotPath));
                if (!chmod($snapshotPath, 0600)) {
                    throw new RuntimeException('Не удалось ограничить права SQLite snapshot.');
                }
                $zip->addFile($snapshotPath, 'database/database.sqlite');
                $manifest['files']['database/database.sqlite'] = hash_file('sha256', $snapshotPath);
            } else {
                $portableWorkDirectory = $this->addPortableDatabaseExport($zip, $manifest, $runDirectory);
            }
            $envPath = BASE_PATH . '/.env';
            if (is_file($envPath)) {
                $zip->addFile($envPath, 'recovery/.env');
                $manifest['files']['recovery/.env'] = hash_file('sha256', $envPath);
            }
            $newsDirectory = rtrim((string) Config::get('media.storage_path', BASE_PATH . '/storage/news'), DIRECTORY_SEPARATOR);
            if (is_dir($newsDirectory)) {
                $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($newsDirectory, \FilesystemIterator::SKIP_DOTS));
                foreach ($iterator as $file) {
                    if (!$file->isFile() || $file->isLink()) {
                        continue;
                    }
                    $relative = 'files/news/' . ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($newsDirectory))), '/');
                    $zip->addFile($file->getPathname(), $relative);
                    $manifest['files'][$relative] = hash_file('sha256', $file->getPathname());
                }
            }
            $zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } finally {
            $closed = $zip->close();
            if ($portableWorkDirectory !== null) {
                $this->removeWorkDirectory($portableWorkDirectory);
            }
        }
        if (!$closed) {
            throw new RuntimeException('Не удалось завершить внутренний архив полного бекапа.');
        }
        return $manifest;
    }

    /** @param array<string,mixed> $manifest */
    private function addPortableDatabaseExport(ZipArchive $zip, array &$manifest, string $runDirectory): string
    {
        $pdo = Database::connection();
        $tables = [];
        foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_NUM) as $row) {
            $table = (string) ($row[0] ?? '');
            if (preg_match('/^[A-Za-z0-9_]+$/', $table) === 1) {
                $tables[] = $table;
            }
        }
        $workDirectory = $runDirectory . '/mysql-export';
        if (!mkdir($workDirectory, 0700) || !chmod($workDirectory, 0700)) {
            throw new RuntimeException('Не удалось создать private каталог MySQL export.');
        }
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->beginTransaction();
        try {
            foreach ($tables as $table) {
                $schemaRow = $pdo->query('SHOW CREATE TABLE `' . $table . '`')->fetch(PDO::FETCH_NUM);
                $schema = (string) ($schemaRow[1] ?? '') . ";\n";
                $schemaRelative = 'database/schema/' . $table . '.sql';
                $zip->addFromString($schemaRelative, $schema);
                $manifest['files'][$schemaRelative] = hash('sha256', $schema);
                $path = $workDirectory . '/' . $table . '.jsonl';
                $handle = fopen($path, 'xb');
                if ($handle === false) {
                    throw new RuntimeException('Не удалось создать переносимый дамп таблицы ' . $table . '.');
                }
                if (!chmod($path, 0600)) {
                    fclose($handle);
                    throw new RuntimeException('Не удалось ограничить права переносимого дампа ' . $table . '.');
                }
                try {
                    $statement = $pdo->query('SELECT * FROM `' . $table . '`');
                    while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
                        $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
                        if (!$this->writeAll($handle, $line)) {
                            throw new RuntimeException('Не удалось полностью записать переносимый дамп ' . $table . '.');
                        }
                    }
                    if (!fflush($handle) || (function_exists('fsync') && !fsync($handle))) {
                        throw new RuntimeException('Не удалось синхронизировать переносимый дамп ' . $table . '.');
                    }
                } finally {
                    fclose($handle);
                }
                $relative = 'database/data/' . $table . '.jsonl';
                $zip->addFile($path, $relative);
                $manifest['files'][$relative] = hash_file('sha256', $path);
            }
            $pdo->commit();
            return $workDirectory;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->removeWorkDirectory($workDirectory);
            throw $exception;
        }
    }

    private function encryptFile(string $source, string $target, string $password): void
    {
        $size = (int) filesize($source);
        if ($size < 1 || $size > self::MAX_ENCRYPTION_BYTES) {
            throw new RuntimeException('Полный бекап слишком велик для безопасного шифрования и отправки через Telegram.');
        }
        $plain = file_get_contents($source);
        if ($plain === false) {
            throw new RuntimeException('Не удалось прочитать внутренний архив бекапа.');
        }
        $salt = random_bytes(16);
        $iv = random_bytes(12);
        $key = hash_pbkdf2('sha256', $password, $salt, self::PBKDF2_ITERATIONS, 32, true);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        unset($plain, $key);
        if ($cipher === false || strlen($tag) !== 16) {
            throw new RuntimeException('Не удалось зашифровать полный бекап.');
        }
        $handle = fopen($target, 'c+b');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new RuntimeException('Не удалось открыть зашифрованный payload.');
        }
        $payload = self::PAYLOAD_MAGIC . $salt . $iv . $tag . $cipher;
        try {
            if (!ftruncate($handle, 0) || !$this->writeAll($handle, $payload) || !fflush($handle) || !chmod($target, 0600)) {
                throw new RuntimeException('Не удалось сохранить зашифрованный бекап.');
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @return array<string,string> */
    private function safeSettings(): array
    {
        $safe = [];
        foreach ($this->settings->all() as $key => $value) {
            if (!array_key_exists($key, SettingsService::FIELDS) || SettingsService::FIELDS[$key]) {
                continue;
            }
            if (
                str_starts_with($key, 'cryptopay.')
                || str_starts_with($key, 'yookassa.')
                || str_starts_with($key, 'mail.smtp_')
                || in_array($key, ['backups.telegram_chat_id', 'backups.last_run_at', 'backups.last_sent_at', 'backups.last_error'], true)
                || str_starts_with($key, 'telegram.detected_')
                || $key === 'telegram.support_forum_id'
            ) {
                continue;
            }
            $safe[$key] = (string) $value;
        }
        ksort($safe);
        return $safe;
    }

    /** @return array<string,mixed> */
    private function register(string $type, string $filename, string $path, ?int $adminId): array
    {
        $id = Id::uuid();
        Database::connection()->prepare(
            'INSERT INTO backup_records
             (id,backup_type,status,filename,storage_path,size_bytes,sha256,created_by_admin_id,created_at)
             VALUES (?, ?,"created",?,?,?,?,?,?)'
        )->execute([
            $id,
            $type,
            $filename,
            $path,
            (int) filesize($path),
            hash_file('sha256', $path),
            $adminId,
            Database::now(),
        ]);
        return $this->record($id);
    }

    private function validatedRecordPath(array $record): string
    {
        $stored = (string) ($record['storage_path'] ?? '');
        if ($stored === '' || !is_file($stored)) {
            throw new RuntimeException('Файл резервной копии удалён или недоступен.');
        }
        $base = realpath($this->backupDirectory());
        $path = realpath($stored);
        if ($base === false || $path === false || !str_starts_with($path, $base . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Некорректный путь резервной копии.');
        }
        return $path;
    }

    private function tableExists(string $table): bool
    {
        if (Database::isSqlite()) {
            $stmt = Database::connection()->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?");
            $stmt->execute([$table]);
            return $stmt->fetchColumn() !== false;
        }
        $stmt = Database::connection()->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=? LIMIT 1');
        $stmt->execute([$table]);
        return $stmt->fetchColumn() !== false;
    }

    private function backupDirectory(): string
    {
        $directory = BASE_PATH . '/storage/backups/system';
        $this->ensureDirectory($directory);
        return $directory;
    }

    private function retentionDays(): int
    {
        $values = $this->settings->all();
        return max(1, min(365, (int) ($values['backups.retention_days'] ?? Config::get('backups.retention_days', 14))));
    }

    private function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) && !@mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('Не удалось создать каталог резервных копий.');
        }
    }

    private function temporaryRoot(): string
    {
        $root = rtrim((string) Config::get('backups.temp_root', sys_get_temp_dir() . '/vpn-cabinet-backups'), DIRECTORY_SEPARATOR);
        if ($root === '' || is_link($root)) {
            throw new RuntimeException('Некорректный temporary root резервных копий.');
        }
        if (!is_dir($root) && !@mkdir($root, 0700, true) && !is_dir($root)) {
            throw new RuntimeException('Не удалось создать temporary root резервных копий.');
        }
        if (!chmod($root, 0700)) {
            throw new RuntimeException('Не удалось ограничить temporary root резервных копий.');
        }
        $resolvedRoot = realpath($root);
        $backupRoot = realpath(BASE_PATH . '/storage/backups/system');
        if ($resolvedRoot === false || ($backupRoot !== false && ($resolvedRoot === $backupRoot || str_starts_with($resolvedRoot, $backupRoot . DIRECTORY_SEPARATOR)))) {
            throw new RuntimeException('Temporary root резервных копий не может находиться в persistent backup root.');
        }
        return $resolvedRoot;
    }

    private function createRunDirectory(string $id): string
    {
        $directory = $this->temporaryRoot() . '/run-' . preg_replace('/[^A-Za-z0-9-]/', '', $id) . '-' . Id::token(6);
        if (!mkdir($directory, 0700) || !chmod($directory, 0700)) {
            throw new RuntimeException('Не удалось создать private temporary каталог резервной копии.');
        }
        return $directory;
    }

    private function createPrivateFile(string $directory, string $name): string
    {
        $path = $directory . '/' . $name;
        $this->createExclusivePath($path, 0600);
        return $path;
    }

    private function createExclusivePath(string $path, int $mode): void
    {
        if (is_link($path) || file_exists($path)) {
            throw new RuntimeException('Безопасный output path уже существует.');
        }
        $previousUmask = umask(0077);
        try {
            $handle = fopen($path, 'x+b');
        } finally {
            umask($previousUmask);
        }
        if ($handle === false) {
            throw new RuntimeException('Не удалось эксклюзивно создать private файл.');
        }
        try {
            if (!chmod($path, $mode)) {
                throw new RuntimeException('Не удалось ограничить права private файла.');
            }
        } finally {
            fclose($handle);
        }
    }

    private function writeAll(mixed $handle, string $bytes): bool
    {
        $offset = 0;
        $length = strlen($bytes);
        while ($offset < $length) {
            $written = fwrite($handle, substr($bytes, $offset));
            if ($written === false || $written === 0) {
                return false;
            }
            $offset += $written;
        }
        return true;
    }

    private function removeWorkDirectory(string $directory): bool
    {
        if (!is_dir($directory) || is_link($directory)) {
            return !file_exists($directory);
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            $path = $entry->getPathname();
            if ($entry->isDir() && !$entry->isLink()) {
                @rmdir($path);
            } else {
                @unlink($path);
            }
        }
        return @rmdir($directory) || !is_dir($directory);
    }

    private function injectFault(string $point): void
    {
        if (is_callable($this->faultInjector)) {
            ($this->faultInjector)($point);
        }
    }

    private function version(): string
    {
        return ReleaseIdentity::current()->appVersion();
    }
}
