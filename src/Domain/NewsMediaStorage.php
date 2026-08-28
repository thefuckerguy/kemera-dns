<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Domain;

use PDO;
use RuntimeException;
use Throwable;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;

final class NewsMediaStorage
{
    private const ACTIVE_STATUSES = ['reserved', 'ready', 'attached', 'orphaned', 'cleanup_pending'];

    public function __construct(private readonly mixed $faultInjector = null)
    {
    }

    /** @param array<string,mixed>|null $upload @return array{type:string,filename:string}|null */
    public function storeUploaded(int $adminId, ?array $upload): ?array
    {
        if ($upload === null || (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        $error = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);
        if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw new RuntimeException('Файл превышает лимит PHP. Увеличьте upload_max_filesize и post_max_size в aaPanel');
        }
        if ($error !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Не удалось загрузить медиафайл');
        }
        $temporary = (string) ($upload['tmp_name'] ?? '');
        if ($temporary === '' || !is_uploaded_file($temporary)) {
            throw new RuntimeException('Загруженный медиафайл не прошёл проверку');
        }
        return $this->storeFile($adminId, $temporary);
    }

    /** @return array{type:string,filename:string} */
    public function storeLocalFile(int $adminId, string $path): array
    {
        if (!is_file($path) || is_link($path)) {
            throw new RuntimeException('Локальный media fixture не найден.');
        }
        return $this->storeFile($adminId, $path);
    }

    public function attach(PDO $pdo, string $filename, int $broadcastId, int $adminId): void
    {
        $stmt = $pdo->prepare(
            'UPDATE news_media SET status="attached",broadcast_id=?,lease_token=NULL,lease_until=NULL,attached_at=?,updated_at=?,cleanup_error=NULL
             WHERE filename=? AND admin_id=? AND status="ready" AND broadcast_id IS NULL'
        );
        $now = Database::now();
        $stmt->execute([$broadcastId, $now, $now, $filename, $adminId]);
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('Media reservation потеряна до создания рассылки.');
        }
    }

    public function discard(string $filename): void
    {
        $path = $this->path($filename);
        Database::transaction(function (PDO $pdo) use ($filename, $path): void {
            $this->lockQuotaScopes($pdo, null);
            $stmt = $pdo->prepare(Database::forUpdate('SELECT * FROM news_media WHERE filename=?'));
            $stmt->execute([$filename]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row || !in_array((string) $row['status'], ['reserved', 'ready', 'orphaned'], true) || !empty($row['broadcast_id'])) {
                return;
            }
            if ((is_file($path) || is_link($path)) && !@unlink($path)) {
                $pdo->prepare('UPDATE news_media SET status="orphaned",cleanup_attempts=cleanup_attempts+1,cleanup_error=?,updated_at=? WHERE filename=?')
                    ->execute(['Не удалось удалить media artifact.', Database::now(), $filename]);
                return;
            }
            $pdo->prepare('DELETE FROM news_media WHERE filename=?')->execute([$filename]);
        });
    }

    /** @return array{removed:int,failed:int,reconciled:int} */
    public function cleanup(): array
    {
        $reconciled = $this->reconcileLegacyFiles();
        $retention = Database::after('-' . max(1, (int) Config::get('media.retention_days', 30)) . ' days');
        $now = Database::now();
        $stmt = Database::connection()->prepare(
            'SELECT DISTINCT m.filename,m.updated_at FROM news_media m
             LEFT JOIN broadcasts b ON b.media_filename=m.filename
             WHERE (m.status="reserved" AND m.lease_until IS NOT NULL AND m.lease_until<?)
                OR (m.status IN ("ready","orphaned") AND m.updated_at<?)
                OR (m.status="attached" AND m.broadcast_id IS NULL AND m.updated_at<?)
                OR (m.status="cleanup_pending" AND m.lease_until IS NOT NULL AND m.lease_until<?)
                OR (b.id IS NOT NULL AND b.status IN ("sent","canceled") AND COALESCE(b.finished_at,b.scheduled_at)<?)
             ORDER BY m.updated_at LIMIT 500'
        );
        $stmt->execute([$now, $retention, $retention, $now, $retention]);
        $removed = 0;
        $failed = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $filename) {
            $result = $this->cleanupOne((string) $filename, $retention, $now);
            $removed += $result === 'removed' ? 1 : 0;
            $failed += $result === 'failed' ? 1 : 0;
        }
        return compact('removed', 'failed', 'reconciled');
    }

    public function pathForServing(string $filename): string
    {
        return $this->path($filename);
    }

    /** @return array{type:string,filename:string} */
    private function storeFile(int $adminId, string $source): array
    {
        if ($adminId < 1 || !is_file($source) || is_link($source)) {
            throw new RuntimeException('Некорректный media source.');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($source) ?: '';
        $types = [
            'image/jpeg' => ['photo', 'jpg', 10 * 1024 * 1024],
            'image/png' => ['photo', 'png', 10 * 1024 * 1024],
            'image/webp' => ['photo', 'webp', 10 * 1024 * 1024],
            'video/mp4' => ['video', 'mp4', 50 * 1024 * 1024],
        ];
        if (!isset($types[$mime])) {
            throw new RuntimeException('Поддерживаются JPG, PNG, WEBP и MP4');
        }
        [$type, $extension, $maxBytes] = $types[$mime];
        $size = filesize($source);
        if ($size === false || $size < 1 || $size > $maxBytes) {
            throw new RuntimeException($type === 'photo' ? 'Фото должно быть не больше 10 МБ' : 'Видео должно быть не больше 50 МБ');
        }

        $this->ensureDirectory();
        $this->cleanup();
        $filename = Id::token(18) . '.' . $extension;
        $leaseToken = Id::token(24);
        $leaseUntil = date('Y-m-d H:i:s', time() + max(30, (int) Config::get('media.reservation_lease_seconds', 300)));
        $this->reserve($adminId, $filename, $type, (int) $size, $leaseToken, $leaseUntil);
        $target = $this->path($filename);
        try {
            $this->copyExclusive($source, $target, (int) $size);
            $this->injectFault('after_media_file_written');
            $stmt = Database::connection()->prepare(
                'UPDATE news_media SET status="ready",updated_at=?,cleanup_error=NULL WHERE filename=? AND status="reserved" AND lease_token=?'
            );
            $stmt->execute([Database::now(), $filename, $leaseToken]);
            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('Media reservation истекла до фиксации файла.');
            }
            return ['type' => $type, 'filename' => $filename];
        } catch (Throwable $exception) {
            $this->discard($filename);
            throw $exception;
        }
    }

    private function reserve(int $adminId, string $filename, string $type, int $size, string $leaseToken, string $leaseUntil): void
    {
        Database::transaction(function (PDO $pdo) use ($adminId, $filename, $type, $size, $leaseToken, $leaseUntil): void {
            $this->lockQuotaScopes($pdo, $adminId);
            $placeholders = implode(',', array_fill(0, count(self::ACTIVE_STATUSES), '?'));
            $global = $pdo->prepare('SELECT COUNT(*) file_count,COALESCE(SUM(size_bytes),0) used_bytes FROM news_media WHERE status IN (' . $placeholders . ')');
            $global->execute(self::ACTIVE_STATUSES);
            $globalUsage = $global->fetch(PDO::FETCH_ASSOC) ?: [];
            $admin = $pdo->prepare('SELECT COUNT(*) file_count,COALESCE(SUM(size_bytes),0) used_bytes FROM news_media WHERE admin_id=? AND status IN (' . $placeholders . ')');
            $admin->execute(array_merge([$adminId], self::ACTIVE_STATUSES));
            $adminUsage = $admin->fetch(PDO::FETCH_ASSOC) ?: [];
            if ((int) ($globalUsage['file_count'] ?? 0) + 1 > max(1, (int) Config::get('media.global_max_count', 5000))
                || (int) ($globalUsage['used_bytes'] ?? 0) + $size > max(1, (int) Config::get('media.global_max_bytes', 2147483648))) {
                throw new RuntimeException('Исчерпана глобальная квота media storage.');
            }
            if ((int) ($adminUsage['file_count'] ?? 0) + 1 > max(1, (int) Config::get('media.admin_max_count', 1000))
                || (int) ($adminUsage['used_bytes'] ?? 0) + $size > max(1, (int) Config::get('media.admin_max_bytes', 536870912))) {
                throw new RuntimeException('Исчерпана квота media storage для администратора.');
            }
            $pending = (int) $pdo->query('SELECT COALESCE(SUM(size_bytes),0) FROM news_media WHERE status="reserved"')->fetchColumn();
            $free = disk_free_space($this->directory());
            $reserve = max(0, (int) Config::get('media.free_space_reserve_bytes', 1073741824));
            if ($free === false || $free - $pending - $size < $reserve) {
                throw new RuntimeException('Недостаточно свободного места с учётом обязательного резерва.');
            }
            $now = Database::now();
            $pdo->prepare(
                'INSERT INTO news_media (filename,admin_id,media_type,size_bytes,status,lease_token,lease_until,created_at,updated_at)
                 VALUES (?,?,?, ?,"reserved",?,?,?,?)'
            )->execute([$filename, $adminId, $type, $size, $leaseToken, $leaseUntil, $now, $now]);
        });
    }

    private function lockQuotaScopes(PDO $pdo, ?int $adminId): void
    {
        $scopes = ['global'];
        if ($adminId !== null && $adminId > 0) {
            $scopes[] = 'admin:' . $adminId;
        }
        foreach ($scopes as $scope) {
            if (Database::isSqlite()) {
                $pdo->prepare(
                    'INSERT INTO news_media_quota_locks (scope_key,updated_at) VALUES (?,?)
                     ON CONFLICT(scope_key) DO UPDATE SET updated_at=excluded.updated_at'
                )->execute([$scope, Database::now()]);
            } else {
                $pdo->prepare(
                    'INSERT INTO news_media_quota_locks (scope_key,updated_at) VALUES (?,?)
                     ON DUPLICATE KEY UPDATE updated_at=VALUES(updated_at)'
                )->execute([$scope, Database::now()]);
            }
        }
        sort($scopes, SORT_STRING);
        $placeholders = implode(',', array_fill(0, count($scopes), '?'));
        $stmt = $pdo->prepare(Database::forUpdate('SELECT scope_key FROM news_media_quota_locks WHERE scope_key IN (' . $placeholders . ') ORDER BY scope_key'));
        $stmt->execute($scopes);
        $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    private function cleanupOne(string $filename, string $retention, string $now): string
    {
        $leaseToken = Id::token(24);
        $leaseUntil = date('Y-m-d H:i:s', time() + max(30, (int) Config::get('media.reservation_lease_seconds', 300)));
        $claimed = Database::transaction(function (PDO $pdo) use ($filename, $retention, $now, $leaseToken, $leaseUntil): bool {
            $this->lockQuotaScopes($pdo, null);
            $stmt = $pdo->prepare(Database::forUpdate('SELECT * FROM news_media WHERE filename=?'));
            $stmt->execute([$filename]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return false;
            }
            $references = $pdo->prepare('SELECT id,status,COALESCE(finished_at,scheduled_at) reference_at FROM broadcasts WHERE media_filename=?');
            $references->execute([$filename]);
            $referenced = $references->fetchAll(PDO::FETCH_ASSOC);
            $allReferencesExpired = $referenced !== [];
            foreach ($referenced as $reference) {
                if (!in_array((string) $reference['status'], ['sent', 'canceled'], true)
                    || (string) ($reference['reference_at'] ?? '') === ''
                    || (string) $reference['reference_at'] >= $retention) {
                    $allReferencesExpired = false;
                    break;
                }
            }
            $eligible = ((string) $row['status'] === 'reserved' && (string) ($row['lease_until'] ?? '') !== '' && (string) $row['lease_until'] < $now)
                || (in_array((string) $row['status'], ['ready', 'orphaned'], true) && (string) $row['updated_at'] < $retention)
                || ((string) $row['status'] === 'attached' && empty($row['broadcast_id']) && (string) $row['updated_at'] < $retention)
                || ((string) $row['status'] === 'cleanup_pending' && (string) ($row['lease_until'] ?? '') !== '' && (string) $row['lease_until'] < $now)
                || $allReferencesExpired;
            if ($referenced !== [] && !$allReferencesExpired) {
                return false;
            }
            if (!$eligible) {
                return false;
            }
            if ($referenced !== []) {
                $pdo->prepare('UPDATE broadcasts SET media_type=NULL,media_filename=NULL WHERE media_filename=?')
                    ->execute([$filename]);
            }
            $pdo->prepare(
                'UPDATE news_media SET status="cleanup_pending",broadcast_id=NULL,lease_token=?,lease_until=?,updated_at=? WHERE filename=?'
            )->execute([$leaseToken, $leaseUntil, Database::now(), $filename]);
            return true;
        });
        if (!$claimed) {
            return 'skipped';
        }

        $path = $this->path($filename);
        if ((is_file($path) || is_link($path)) && !@unlink($path)) {
            Database::connection()->prepare(
                'UPDATE news_media SET lease_token=NULL,lease_until=?,cleanup_attempts=cleanup_attempts+1,cleanup_error=?,updated_at=?
                 WHERE filename=? AND status="cleanup_pending" AND lease_token=?'
            )->execute([
                date('Y-m-d H:i:s', time() + max(30, (int) Config::get('media.reservation_lease_seconds', 300))),
                'Не удалось удалить orphan media.',
                Database::now(),
                $filename,
                $leaseToken,
            ]);
            return 'failed';
        }
        return Database::transaction(function (PDO $pdo) use ($filename, $leaseToken): string {
            $this->lockQuotaScopes($pdo, null);
            $stmt = $pdo->prepare('DELETE FROM news_media WHERE filename=? AND status="cleanup_pending" AND lease_token=?');
            $stmt->execute([$filename, $leaseToken]);
            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('Media cleanup lease потерян перед finalize.');
            }
            return 'removed';
        });
    }

    private function reconcileLegacyFiles(): int
    {
        $directory = $this->ensureDirectory();
        $known = [];
        foreach (Database::connection()->query('SELECT filename FROM news_media')->fetchAll(PDO::FETCH_COLUMN) as $filename) {
            $known[(string) $filename] = true;
        }
        $inserted = 0;
        foreach (glob($directory . '/*') ?: [] as $path) {
            if (!is_file($path) || is_link($path)) {
                continue;
            }
            $filename = basename($path);
            if (isset($known[$filename]) || preg_match('/^[A-Za-z0-9_-]{20,64}\.(?:jpg|png|webp|mp4)$/', $filename) !== 1) {
                continue;
            }
            $broadcast = Database::connection()->prepare('SELECT id,admin_id,media_type FROM broadcasts WHERE media_filename=? ORDER BY id LIMIT 1');
            $broadcast->execute([$filename]);
            $reference = $broadcast->fetch(PDO::FETCH_ASSOC) ?: null;
            $size = filesize($path);
            if ($size === false || $size < 1) {
                continue;
            }
            $createdAt = date('Y-m-d H:i:s', (int) (filemtime($path) ?: time()));
            try {
                $created = Database::transaction(function (PDO $pdo) use ($filename, $reference, $size, $createdAt): bool {
                    $this->lockQuotaScopes($pdo, null);
                    $exists = $pdo->prepare('SELECT 1 FROM news_media WHERE filename=?');
                    $exists->execute([$filename]);
                    if ($exists->fetchColumn() !== false) {
                        return false;
                    }
                    $pdo->prepare(
                        'INSERT INTO news_media (filename,admin_id,broadcast_id,media_type,size_bytes,status,created_at,attached_at,updated_at)
                         VALUES (?,?,?,?,?,?,?,?,?)'
                    )->execute([
                        $filename,
                        $reference['admin_id'] ?? null,
                        $reference['id'] ?? null,
                        $reference['media_type'] ?? (str_ends_with($filename, '.mp4') ? 'video' : 'photo'),
                        (int) $size,
                        $reference ? 'attached' : 'orphaned',
                        $createdAt,
                        $reference ? $createdAt : null,
                        $createdAt,
                    ]);
                    return true;
                });
                $inserted += $created ? 1 : 0;
                $known[$filename] = true;
            } catch (Throwable) {
                // Another worker reconciled the same legacy file first.
            }
        }
        return $inserted;
    }

    private function copyExclusive(string $source, string $target, int $expectedBytes): void
    {
        if (is_link($target) || file_exists($target)) {
            throw new RuntimeException('Media destination уже существует.');
        }
        $input = fopen($source, 'rb');
        $output = fopen($target, 'xb');
        if ($input === false || $output === false) {
            if (is_resource($input)) {
                fclose($input);
            }
            if (is_resource($output)) {
                fclose($output);
            }
            throw new RuntimeException('Не удалось безопасно создать media file.');
        }
        try {
            $copied = stream_copy_to_stream($input, $output, $expectedBytes + 1);
            if ($copied !== $expectedBytes || !fflush($output) || !chmod($target, 0640)) {
                throw new RuntimeException('Media file записан не полностью.');
            }
        } finally {
            fclose($input);
            fclose($output);
        }
    }

    private function ensureDirectory(): string
    {
        $directory = $this->directory();
        if (is_link($directory)) {
            throw new RuntimeException('Media storage не может быть symlink.');
        }
        if (!is_dir($directory) && !@mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('Не удалось создать хранилище новостей');
        }
        return $directory;
    }

    private function directory(): string
    {
        return rtrim((string) Config::get('media.storage_path', BASE_PATH . '/storage/news'), DIRECTORY_SEPARATOR);
    }

    private function path(string $filename): string
    {
        if (preg_match('/^[A-Za-z0-9_-]{20,64}\.(?:jpg|png|webp|mp4)$/', $filename) !== 1) {
            throw new RuntimeException('Некорректное имя media file.');
        }
        return $this->directory() . '/' . $filename;
    }

    private function injectFault(string $point): void
    {
        if (is_callable($this->faultInjector)) {
            ($this->faultInjector)($point);
        }
    }
}
