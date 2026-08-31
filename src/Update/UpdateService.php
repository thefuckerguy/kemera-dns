<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Update;

use Closure;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;
use Vpn\Cabinet\Core\Logger;
use Vpn\Cabinet\Database\SchemaParityRepair;
use Vpn\Cabinet\Database\MysqlMigrationNormalizer;
use Vpn\Cabinet\Release\ReleaseIdentity;
use ZipArchive;

final class UpdateService
{
    private const PRODUCT = 'vpn-cabinet';
    private const OUTER_ENTRIES = ['payload.zip', 'release.json', 'release.sig'];
    private const UPDATER_STATE_MIGRATION = 'database/migrations/0.3.51_signed_recoverable_updater.sql';
    private const PHASE_RANK = [
        'claimed' => 10,
        'archive_stored' => 20,
        'staged' => 30,
        'backup_verified' => 40,
        'maintenance_enabled' => 50,
        'files_committed' => 60,
        'migrations_started' => 70,
        'smoke_passed' => 90,
        'installed_pending_release' => 95,
        'maintenance_disabled' => 97,
        'manual_recovery_required' => 100,
    ];

    private readonly string $basePath;
    private readonly ?Closure $faultInjector;
    private readonly MaintenanceMode $maintenance;

    public function __construct(?string $basePath = null, ?callable $faultInjector = null)
    {
        $this->basePath = rtrim($basePath ?? BASE_PATH, '/');
        $this->faultInjector = $faultInjector !== null ? Closure::fromCallable($faultInjector) : null;
        $this->maintenance = new MaintenanceMode($this->basePath);
    }

    public function installUpload(int $adminId, array $upload): int
    {
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($upload['tmp_name'] ?? ''))) {
            throw new RuntimeException('ZIP-архив не загружен или загрузка завершилась ошибкой');
        }
        $size = (int) ($upload['size'] ?? 0);
        if ($size < 1 || $size > $this->maxPackageBytes()) {
            throw new UpdateValidationException(
                UpdateValidationException::PACKAGE_TOO_LARGE,
                'Размер архива превышает разрешенный лимит',
            );
        }
        $originalName = basename((string) ($upload['name'] ?? 'update.zip'));
        if (strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) !== 'zip') {
            throw new RuntimeException('Разрешены только ZIP-архивы');
        }

        return $this->withOsLock(fn (): int => $this->installSource(
            $adminId,
            (string) $upload['tmp_name'],
            $originalName,
            true,
        ));
    }

    /**
     * Controlled local entry point for CLI recovery drills and isolated tests.
     * The archive still passes the complete signature, anti-rollback and ZIP policy.
     */
    public function installPackage(int $adminId, string $archivePath, string $archiveName = 'update.zip'): int
    {
        if (!is_file($archivePath) || is_link($archivePath)) {
            throw new RuntimeException('Signed update package не найден или является symlink');
        }
        $size = filesize($archivePath);
        if ($size === false || $size < 1 || $size > $this->maxPackageBytes()) {
            throw new UpdateValidationException(
                UpdateValidationException::PACKAGE_TOO_LARGE,
                'Размер архива превышает разрешенный лимит',
            );
        }
        return $this->withOsLock(fn (): int => $this->installSource($adminId, $archivePath, basename($archiveName), false));
    }

    public function validateArchive(string $archivePath): array
    {
        $package = $this->inspectPackage($archivePath);
        try {
            return $package['manifest'];
        } finally {
            $this->unlinkChecked($package['payload_path'], false);
        }
    }

    private function installSource(int $adminId, string $sourcePath, string $originalName, bool $uploaded): int
    {
        $package = $this->inspectPackage($sourcePath);
        $previousSchemaVersion = (new ReleaseIdentity($this->basePath))->schemaVersion();
        $archivePath = null;
        $stagePath = null;
        $backupPath = null;
        $updateId = null;
        $claimToken = Id::token(32);
        $phase = 'verified';
        $maintenanceEnabled = false;
        $databasePhaseStarted = false;
        try {
            $this->assertUpgradeAllowed($package['manifest'], false);
            $this->bootstrapUpdaterState($package);
            $this->assertUpgradeAllowed($package['manifest']);
            $this->injectFault('signature_verified');

            [$updateId, $claimToken] = $this->claimInstall(
                $adminId,
                $originalName,
                $package,
                $claimToken,
            );
            $phase = 'claimed';
            $this->checkpoint($updateId, $claimToken, $phase);

            self::ensureDir($this->basePath . '/storage/updates');
            self::ensureDir($this->basePath . '/storage/backups');
            $archivePath = $this->basePath . '/storage/updates/' . date('Ymd-His') . '-' . $updateId . '-' . Id::token(6) . '.zip';
            if ($uploaded) {
                if (file_exists($archivePath) || is_link($archivePath)) {
                    throw new RuntimeException('Коллизия пути проверенного архива');
                }
                if (!move_uploaded_file($sourcePath, $archivePath)) {
                    throw new RuntimeException('Не удалось сохранить проверенный архив');
                }
            } else {
                $this->copyFileChecked($sourcePath, $archivePath, 0600, true);
            }
            if (!hash_equals($package['package_sha256'], $this->fileHash($archivePath))) {
                throw new RuntimeException('Архив изменился после проверки подписи');
            }
            $phase = 'archive_stored';
            $this->checkpoint($updateId, $claimToken, $phase);

            $stagePath = $this->stagePayload($package['payload_path'], $package['manifest'], $updateId, $claimToken);
            $phase = 'staged';
            $this->checkpoint($updateId, $claimToken, $phase);

            $backupPath = $this->createVerifiedBackup($package['manifest'], $updateId);
            $this->updateRecord($updateId, ['backup_path' => $backupPath]);
            $phase = 'backup_verified';
            $this->checkpoint($updateId, $claimToken, $phase);

            $this->maintenance->enable($updateId, $claimToken, 'maintenance_enabled');
            $maintenanceEnabled = true;
            $phase = 'maintenance_enabled';
            $this->checkpoint($updateId, $claimToken, $phase);

            $this->installStagedFiles($stagePath, $package['manifest'], $updateId, $claimToken);
            $phase = 'files_committed';
            $this->checkpoint($updateId, $claimToken, $phase);

            $migrations = (array) ($package['manifest']['migrations'] ?? []);
            if ($migrations !== []) {
                $databasePhaseStarted = true;
                $phase = 'migrations_started';
                $this->checkpoint($updateId, $claimToken, $phase);
                foreach ($migrations as $migration) {
                    if (
                        preg_match('#^database/migrations/(\d+\.\d+\.\d+)_#D', (string) $migration, $matches) === 1
                        && version_compare($matches[1], $previousSchemaVersion, '<=')
                    ) {
                        continue;
                    }
                    $this->injectFault('before_migration:' . basename((string) $migration));
                    $spec = $this->fileSpecification($package['manifest']['files'][$migration] ?? null, (string) $migration);
                    $sql = file_get_contents($stagePath . '/' . $migration);
                    if (
                        $sql === false
                        || ($spec['size'] >= 0 && strlen($sql) !== $spec['size'])
                        || !hash_equals($spec['sha256'], hash('sha256', $sql))
                    ) {
                        throw new RuntimeException('Staged migration не найдена или не прошла signed hash: ' . $migration);
                    }
                    $sql = $this->prepareMigrationSql($sql);
                    if (trim($sql) !== '') {
                        Database::connection()->exec($sql);
                    }
                    $phase = 'migration_applied:' . basename((string) $migration);
                    $this->checkpoint($updateId, $claimToken, $phase);
                }
            }
            $this->injectFault('after_migrations_complete');

            $this->postInstallSmoke($package['manifest']);
            $phase = 'smoke_passed';
            $this->checkpoint($updateId, $claimToken, $phase);

            $this->markInstalledPendingRelease($updateId, $claimToken);
            $phase = 'installed_pending_release';
            $this->injectFault('after_installed_pending_release');
            $this->maintenance->disable();
            $maintenanceEnabled = false;
            $phase = 'maintenance_disabled';
            $this->injectFault('after_maintenance_disabled');
            $this->releaseInstalledClaim($updateId, $claimToken);
            try {
                $this->removeTree($stagePath);
            } catch (Throwable $cleanupError) {
                Logger::warning('Installed update stage cleanup failed', ['update_id' => $updateId, 'type' => $cleanupError::class]);
            }
            if (function_exists('opcache_reset')) {
                @opcache_reset();
            }
            return $updateId;
        } catch (Throwable $exception) {
            if ($updateId === null) {
                throw $exception;
            }

            if ($databasePhaseStarted) {
                $this->markManualRecovery($updateId, $claimToken, $phase, $exception, $archivePath, $backupPath, $stagePath);
                throw new RuntimeException(
                    'Обновление остановлено после начала DB-фазы; требуется manual recovery: ' . $exception->getMessage(),
                    0,
                    $exception,
                );
            }

            if ($maintenanceEnabled || self::phaseRank($phase) >= self::phaseRank('maintenance_enabled')) {
                try {
                    if ($backupPath === null) {
                        throw new RuntimeException('Отсутствует проверенный файловый backup');
                    }
                    $this->restoreBackupVerified($backupPath);
                    $this->maintenance->disable();
                    $maintenanceEnabled = false;
                    $this->markRolledBack($updateId, $claimToken, $exception);
                    if ($stagePath !== null) {
                        $this->removeTree($stagePath);
                    }
                    throw new RuntimeException('Обновление не установлено; файловый rollback проверен: ' . $exception->getMessage(), 0, $exception);
                } catch (Throwable $rollbackError) {
                    if ($rollbackError->getPrevious() === $exception && str_contains($rollbackError->getMessage(), 'rollback проверен')) {
                        throw $rollbackError;
                    }
                    $this->markManualRecovery($updateId, $claimToken, $phase, $rollbackError, $archivePath, $backupPath, $stagePath);
                    throw new RuntimeException(
                        'Файловый rollback не подтвержден; требуется manual recovery: ' . $rollbackError->getMessage(),
                        0,
                        $exception,
                    );
                }
            }

            $this->markFailedBeforeMutation($updateId, $claimToken, $exception);
            if ($stagePath !== null) {
                $this->removeTree($stagePath);
            }
            throw $exception;
        } finally {
            $this->unlinkChecked($package['payload_path'], false);
        }
    }

    /** @return array{manifest:array,release:array,payload_path:string,payload_sha256:string,package_sha256:string} */
    private function inspectPackage(string $archivePath): array
    {
        if (!is_file($archivePath) || is_link($archivePath)) {
            throw new RuntimeException('Signed update package не найден или является symlink');
        }
        $packageSize = filesize($archivePath);
        if ($packageSize === false || $packageSize < 1 || $packageSize > $this->maxPackageBytes()) {
            throw new UpdateValidationException(
                UpdateValidationException::PACKAGE_TOO_LARGE,
                'Размер signed update package превышает лимит',
            );
        }
        $zip = new ZipArchive();
        if ($zip->open($archivePath) !== true) {
            throw new RuntimeException('ZIP-архив поврежден или не поддерживается');
        }
        $payloadPath = null;
        try {
            $releaseLimit = (int) Config::get('updates.max_manifest_bytes', 1048576) + 65536;
            $this->preflightZip(
                $zip,
                8,
                $this->maxPackageBytes(),
                $this->maxPackageBytes() + $releaseLimit + 2048,
                2.0,
                self::OUTER_ENTRIES,
            );
            $releaseRaw = $this->readEntry($zip, 'release.json', $releaseLimit);
            $signature = $this->readEntry($zip, 'release.sig', 1024);
            $release = json_decode($releaseRaw, true, 128, JSON_THROW_ON_ERROR);
            if (!is_array($release) || (int) ($release['schema'] ?? 0) !== 2 || ($release['product'] ?? '') !== self::PRODUCT) {
                throw new RuntimeException('Некорректный signed release envelope');
            }
            $manifest = $release['manifest'] ?? null;
            if (!is_array($manifest)) {
                throw new RuntimeException('В signed release отсутствует manifest');
            }
            $this->validateManifestShape($manifest);
            $this->injectFault('manifest_parsed');
            foreach (['app_version', 'schema_version', 'manifest_digest'] as $identityField) {
                if (!hash_equals((string) $manifest[$identityField], (string) ($release[$identityField] ?? ''))) {
                    throw new RuntimeException($identityField . ' в release envelope и manifest не совпадает');
                }
            }
            foreach (['tag', 'trust_level', 'source_manifest_digest', 'legacy_source_release_sha256', 'signing_key_id', 'signing_key_fingerprint'] as $identityField) {
                if (
                    !hash_equals((string) ($manifest[$identityField] ?? ''), (string) ($release[$identityField] ?? ''))
                    || !hash_equals((string) ($manifest[$identityField] ?? ''), (string) ($manifest['build'][$identityField] ?? ''))
                ) {
                    throw new RuntimeException($identityField . ' в release envelope/manifest/build metadata не совпадает');
                }
            }
            if (
                !hash_equals((string) ($release['key_id'] ?? ''), (string) ($release['signing_key_id'] ?? ''))
                || !hash_equals((string) ($release['archive_sha256'] ?? ''), (string) ($release['payload_sha256'] ?? ''))
                || !hash_equals((string) ($release['manifest_digest'] ?? ''), (string) ($release['source_manifest_digest'] ?? ''))
                || !hash_equals(
                    CanonicalJson::encode($manifest['migration_manifest'] ?? null),
                    CanonicalJson::encode($release['migration_manifest'] ?? null),
                )
            ) {
                throw new RuntimeException('Signed release identity aliases не совпадают');
            }
            $manifestGateDigest = $manifest['mandatory_gate_evidence_sha256'] ?? null;
            $releaseGateDigest = $release['mandatory_gate_evidence_sha256'] ?? null;
            $buildGateDigest = $manifest['build']['mandatory_gate_evidence_sha256'] ?? null;
            if (
                $manifestGateDigest !== $releaseGateDigest
                || $manifestGateDigest !== $buildGateDigest
                || (string) ($release['release_gate_sha256'] ?? '') !== (string) ($manifestGateDigest ?? '')
            ) {
                throw new RuntimeException('Mandatory gate evidence digest не совпадает');
            }
            if (!hash_equals(CanonicalJson::encode($manifest['build']), CanonicalJson::encode($release['build'] ?? null))) {
                throw new RuntimeException('Build metadata в release envelope и manifest не совпадает');
            }
            if (($manifest['build']['provenance'] ?? '') === 'git') {
                foreach (['commit_sha', 'tree_hash', 'mandatory_manifest_sha256', 'release_gate_sha256'] as $identityField) {
                    if (!hash_equals((string) ($manifest['build'][$identityField] ?? ''), (string) ($release[$identityField] ?? ''))) {
                        throw new RuntimeException($identityField . ' в release envelope и build metadata не совпадает');
                    }
                }
            }
            if (!hash_equals((string) $manifest['build']['build_timestamp'], (string) ($release['issued_at'] ?? ''))) {
                throw new RuntimeException('Build timestamp и issued_at release envelope не совпадают');
            }
            if (preg_match('/^[a-f0-9]{64}$/', (string) ($release['archive_sha256'] ?? '')) !== 1) {
                throw new RuntimeException('Некорректный archive digest в release envelope');
            }

            $payloadPath = $this->temporaryFile('vpn-update-payload-');
            $payloadStream = $this->streamEntryToFile(
                $zip,
                'payload.zip',
                $payloadPath,
                $this->maxPackageBytes(),
                null,
            );
            $payloadDigest = $payloadStream['sha256'];
            if (!hash_equals((string) $release['archive_sha256'], $payloadDigest)) {
                throw new UpdateValidationException(
                    UpdateValidationException::PAYLOAD_DIGEST_MISMATCH,
                    'Archive digest payload.zip не совпадает',
                );
            }
            $this->injectFault('payload_digest_verified');
            ReleaseSignature::verify(
                $release,
                $signature,
                $this->externalKeyringPath(),
                (int) Config::get('updates.signature_clock_skew_seconds', 300),
                (string) Config::get('updates.trust_level', 'production'),
            );
            $this->injectFault('publisher_signature_verified');

            $payload = new ZipArchive();
            if ($payload->open($payloadPath) !== true) {
                throw new RuntimeException('Подписанный payload.zip поврежден');
            }
            try {
                $expectedEntries = array_merge(['update.json'], array_keys($manifest['files']));
                $this->preflightZip(
                    $payload,
                    (int) Config::get('updates.max_entries', 2000),
                    $this->maxFileBytes(),
                    (int) Config::get('updates.max_uncompressed_mb', 128) * 1024 * 1024,
                    (float) Config::get('updates.max_compression_ratio', 100),
                    $expectedEntries,
                );
                $payloadManifestRaw = $this->readEntry($payload, 'update.json', (int) Config::get('updates.max_manifest_bytes', 1048576));
                $payloadManifest = json_decode($payloadManifestRaw, true, 128, JSON_THROW_ON_ERROR);
                if (!is_array($payloadManifest) || !hash_equals(CanonicalJson::encode($manifest), CanonicalJson::encode($payloadManifest))) {
                    throw new UpdateValidationException(
                        UpdateValidationException::PAYLOAD_MANIFEST_MISMATCH,
                        'Manifest в payload.zip не совпадает с подписанным manifest',
                    );
                }
                foreach ($manifest['files'] as $path => $specification) {
                    $spec = $this->fileSpecification($specification, (string) $path);
                    $contentHash = $this->hashEntry(
                        $payload,
                        (string) $path,
                        $this->maxFileBytes(),
                        $spec['size'] >= 0 ? $spec['size'] : null,
                    );
                    if (!hash_equals($spec['sha256'], $contentHash)) {
                        throw new RuntimeException('Не совпадает SHA-256 файла ' . $path);
                    }
                }
                $version = trim($this->readEntry($payload, 'VERSION', 256));
                if (!hash_equals((string) $manifest['app_version'], $version)) {
                    throw new RuntimeException('Файл VERSION не совпадает с signed release version');
                }
                $schemaVersion = trim($this->readEntry($payload, 'SCHEMA_VERSION', 256));
                if (!hash_equals((string) $manifest['schema_version'], $schemaVersion)) {
                    throw new RuntimeException('Файл SCHEMA_VERSION не совпадает с signed schema version');
                }
                $metadata = json_decode(
                    $this->readEntry($payload, ReleaseIdentity::METADATA_FILE, 65536),
                    true,
                    32,
                    JSON_THROW_ON_ERROR,
                );
                if (!is_array($metadata) || !hash_equals(CanonicalJson::encode($manifest['build']), CanonicalJson::encode($metadata))) {
                    throw new RuntimeException('Package release metadata не совпадает с signed build metadata');
                }
            } finally {
                if (!$payload->close()) {
                    throw new RuntimeException('Не удалось закрыть payload.zip после проверки');
                }
            }
            $this->injectFault('package_validated');

            return [
                'manifest' => $manifest,
                'release' => $release,
                'payload_path' => $payloadPath,
                'payload_sha256' => $payloadDigest,
                'package_sha256' => $this->fileHash($archivePath),
            ];
        } catch (Throwable $exception) {
            if ($payloadPath !== null) {
                $this->unlinkChecked($payloadPath, false);
            }
            throw $exception;
        } finally {
            if (!$zip->close()) {
                throw new RuntimeException('Не удалось закрыть signed update package');
            }
        }
    }

    private function validateManifestShape(array $manifest): void
    {
        if (
            ($manifest['product'] ?? '') !== self::PRODUCT
            || !isset(
                $manifest['app_version'],
                $manifest['schema_version'],
                $manifest['min_app_version'],
                $manifest['manifest_digest'],
                $manifest['source_manifest_digest'],
                $manifest['tag'],
                $manifest['trust_level'],
                $manifest['legacy_source_release_sha256'],
                $manifest['signing_key_id'],
                $manifest['signing_key_fingerprint'],
                $manifest['migration_manifest'],
                $manifest['build'],
                $manifest['files'],
            )
            || !is_array($manifest['files'])
            || $manifest['files'] === []
            || array_is_list($manifest['files'])
            || !is_array($manifest['build'])
        ) {
            throw new RuntimeException('Некорректный manifest обновления');
        }
        foreach (['app_version', 'schema_version', 'min_app_version'] as $versionField) {
            ReleaseIdentity::assertVersion((string) $manifest[$versionField], $versionField);
        }
        if (
            !hash_equals((string) $manifest['manifest_digest'], (string) $manifest['source_manifest_digest'])
            || !in_array((string) $manifest['trust_level'], ReleaseSignature::TRUST_LEVELS, true)
            || preg_match('/^[A-Za-z0-9._-]{1,96}$/D', (string) $manifest['signing_key_id']) !== 1
            || preg_match('/^sha256:[a-f0-9]{64}$/D', (string) $manifest['signing_key_fingerprint']) !== 1
            || (
                (string) $manifest['trust_level'] === 'production'
                && preg_match('/^[a-f0-9]{64}$/D', (string) $manifest['legacy_source_release_sha256']) !== 1
            )
            || !is_array($manifest['migration_manifest'])
            || !array_is_list($manifest['migration_manifest'])
        ) {
            throw new RuntimeException('Некорректная production identity в manifest обновления');
        }
        $build = $manifest['build'];
        if ((int) ($build['schema'] ?? 0) !== 2 || ($build['product'] ?? '') !== self::PRODUCT) {
            throw new RuntimeException('Некорректный формат build metadata');
        }
        $buildTimestamp = (string) ($build['build_timestamp'] ?? '');
        try {
            new \DateTimeImmutable($buildTimestamp);
        } catch (Throwable) {
            throw new RuntimeException('Некорректный build_timestamp');
        }
        if ($buildTimestamp === '') {
            throw new RuntimeException('Пустой build_timestamp');
        }
        $commitSha = $build['commit_sha'] ?? null;
        if ($commitSha !== null && preg_match('/^[a-f0-9]{40,64}$/D', (string) $commitSha) !== 1) {
            throw new RuntimeException('Некорректный commit_sha');
        }
        if (!in_array((string) ($build['git_state'] ?? ''), ['clean', 'dirty', 'unavailable'], true)) {
            throw new RuntimeException('Некорректный git_state');
        }
        if (!in_array((string) ($build['provenance'] ?? ''), ['git', 'history_unavailable'], true)) {
            throw new RuntimeException('Некорректная provenance boundary');
        }
        if (($build['provenance'] ?? '') === 'git' && ($commitSha === null || $build['git_state'] === 'unavailable')) {
            throw new RuntimeException('Git provenance требует commit_sha и clean/dirty state');
        }
        if (($build['provenance'] ?? '') === 'history_unavailable' && ($commitSha !== null || $build['git_state'] !== 'unavailable')) {
            throw new RuntimeException('History-unavailable provenance требует null commit_sha и unavailable state');
        }
        if (($manifest['trust_level'] ?? '') === 'production' && (
            ($build['provenance'] ?? '') !== 'git'
            || ($build['test_build'] ?? true) !== false
            || ($build['clean_tree'] ?? null) !== true
        )) {
            throw new RuntimeException('Production trust требует clean Git provenance и non-test build');
        }
        if (($build['provenance'] ?? '') === 'git') {
            if (preg_match('/^[a-f0-9]{40,64}$/D', (string) ($build['tree_hash'] ?? '')) !== 1) {
                throw new RuntimeException('Некорректный tree_hash');
            }
            if (preg_match('/^[a-f0-9]{64}$/D', (string) ($build['mandatory_manifest_sha256'] ?? '')) !== 1) {
                throw new RuntimeException('Некорректный mandatory manifest SHA-256');
            }
            $testBuild = ($build['test_build'] ?? false) === true;
            if (!$testBuild && (
                ($build['clean_tree'] ?? null) !== true
                || ($build['trust_level'] ?? null) !== 'production'
                || preg_match('/^v\d+\.\d+\.\d+(?:-prod)?$/D', (string) ($build['tag'] ?? '')) !== 1
                || preg_match('/^[a-f0-9]{64}$/D', (string) ($build['release_gate_sha256'] ?? '')) !== 1
                || !hash_equals(
                    (string) $build['release_gate_sha256'],
                    (string) ($build['mandatory_gate_evidence_sha256'] ?? '')
                )
            )) {
                throw new RuntimeException('Production Git release нарушает clean/trust/gate contract');
            }
        }
        if (!isset($manifest['files']['VERSION'], $manifest['files']['SCHEMA_VERSION'], $manifest['files'][ReleaseIdentity::METADATA_FILE])) {
            throw new RuntimeException('Signed update обязан содержать VERSION, SCHEMA_VERSION и release metadata');
        }
        $normalizedPaths = [];
        foreach ($manifest['files'] as $path => $specification) {
            $normalized = ArchivePathPolicy::normalize((string) $path);
            if ($normalized !== (string) $path || isset($normalizedPaths[strtolower($normalized)])) {
                throw new RuntimeException('Дублирующийся или неканонический путь manifest: ' . $path);
            }
            $normalizedPaths[strtolower($normalized)] = true;
            $this->fileSpecification($specification, (string) $path);
        }
        $migrations = $manifest['migrations'] ?? [];
        if (!is_array($migrations) || !array_is_list($migrations)) {
            throw new RuntimeException('Список migrations должен быть canonical list');
        }
        $packagedMigrations = array_values(array_filter(
            array_keys($manifest['files']),
            static fn (string $path): bool =>
                str_starts_with($path, 'database/migrations/') && str_ends_with($path, '.sql'),
        ));
        sort($packagedMigrations, SORT_NATURAL);
        $orderedMigrations = $migrations;
        sort($orderedMigrations, SORT_NATURAL);
        if ($migrations !== $orderedMigrations || $migrations !== $packagedMigrations) {
            throw new RuntimeException('Manifest migrations не совпадают с canonical package migration set');
        }
        $expectedMigrationManifest = [];
        foreach ($migrations as $migration) {
            $expectedMigrationManifest[] = [
                'path' => (string) $migration,
                'sha256' => (string) ($manifest['files'][(string) $migration]['sha256'] ?? ''),
            ];
        }
        if (!hash_equals(
            CanonicalJson::encode($expectedMigrationManifest),
            CanonicalJson::encode($manifest['migration_manifest']),
        )) {
            throw new RuntimeException('Ordered migration manifest/hashes не совпадает с package files');
        }
        $seenMigrations = [];
        $migrationVersions = [];
        $latestMigrationVersion = null;
        foreach ($migrations as $migration) {
            $migration = ArchivePathPolicy::normalize((string) $migration);
            if (
                !array_key_exists($migration, $manifest['files'])
                || !str_starts_with($migration, 'database/migrations/')
                || !str_ends_with($migration, '.sql')
                || isset($seenMigrations[$migration])
            ) {
                throw new RuntimeException('Некорректная миграция ' . $migration);
            }
            $seenMigrations[$migration] = true;
            if (preg_match('#^database/migrations/(\d+\.\d+\.\d+)_#D', $migration, $matches) !== 1) {
                throw new RuntimeException('Migration не содержит canonical schema version: ' . $migration);
            }
            if (version_compare($matches[1], (string) $manifest['schema_version'], '>')) {
                throw new RuntimeException('Migration новее signed schema_version: ' . $migration);
            }
            if (isset($migrationVersions[$matches[1]])) {
                throw new RuntimeException('Двусмысленный migration ordering для schema version ' . $matches[1]);
            }
            $migrationVersions[$matches[1]] = true;
            $latestMigrationVersion = $matches[1];
        }
        if (
            $latestMigrationVersion !== null
            && !hash_equals((string) $manifest['schema_version'], $latestMigrationVersion)
        ) {
            throw new RuntimeException(
                'Signed schema_version ' . $manifest['schema_version']
                . ' не совпадает с latest package migration ' . $latestMigrationVersion,
            );
        }
        $manifestDigest = ReleaseManifest::digest(
            $manifest['files'],
            (string) $manifest['app_version'],
            (string) $manifest['schema_version'],
        );
        if (!hash_equals($manifestDigest, (string) $manifest['manifest_digest'])) {
            throw new UpdateValidationException(
                UpdateValidationException::MANIFEST_DIGEST_MISMATCH,
                'Manifest digest не соответствует canonical file manifest',
            );
        }
        if (!hash_equals($manifestDigest, (string) ($manifest['build']['manifest_digest'] ?? ''))) {
            throw new UpdateValidationException(
                UpdateValidationException::MANIFEST_DIGEST_MISMATCH,
                'Build metadata manifest digest mismatch',
            );
        }
        foreach (['app_version', 'schema_version'] as $field) {
            if (!hash_equals((string) $manifest[$field], (string) ($manifest['build'][$field] ?? ''))) {
                throw new RuntimeException('Build metadata ' . $field . ' mismatch');
            }
        }
        foreach (['tag', 'trust_level', 'source_manifest_digest', 'legacy_source_release_sha256', 'signing_key_id', 'signing_key_fingerprint', 'migration_manifest'] as $field) {
            if (!hash_equals(
                CanonicalJson::encode($manifest[$field] ?? null),
                CanonicalJson::encode($manifest['build'][$field] ?? null),
            )) {
                throw new RuntimeException('Build metadata ' . $field . ' mismatch');
            }
        }
    }

    /** @return array{sha256:string,size:int,mode:int} */
    private function fileSpecification(mixed $specification, string $path): array
    {
        if (
            is_string($specification)
            || (
                is_array($specification)
                && (!array_key_exists('size', $specification) || !array_key_exists('mode', $specification))
            )
        ) {
            throw new UpdateValidationException(
                UpdateValidationException::UNSUPPORTED_LEGACY_PACKAGE,
                'Legacy hash-only file specification не поддерживается: ' . $path,
            );
        }
        if (!is_array($specification)) {
            throw new RuntimeException('Некорректное описание файла ' . $path);
        }
        $hash = strtolower((string) ($specification['sha256'] ?? ''));
        $size = (int) ($specification['size'] ?? -1);
        $mode = (int) ($specification['mode'] ?? 0644);
        if (preg_match('/^[a-f0-9]{64}$/', $hash) !== 1 || $size < 0 || $mode < 0600 || $mode > 0775) {
            throw new RuntimeException('Некорректные hash/size/mode для ' . $path);
        }
        return ['sha256' => $hash, 'size' => $size, 'mode' => $mode];
    }

    private function preflightZip(
        ZipArchive $zip,
        int $maxEntries,
        int $maxIndividualBytes,
        int $maxTotalBytes,
        float $maxCompressionRatio,
        array $expectedEntries,
    ): void {
        if ($zip->numFiles < 1 || $zip->numFiles > max(1, $maxEntries)) {
            throw new RuntimeException('ZIP entry count превышает лимит');
        }
        $seen = [];
        $total = 0;
        $totalCompressed = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);
            $stat = $zip->statIndex($index);
            if ($name === false || !is_array($stat) || str_ends_with($name, '/')) {
                throw new RuntimeException('ZIP содержит неподдерживаемую directory/entry запись');
            }
            $normalized = ArchivePathPolicy::normalize($name);
            if ($normalized !== $name) {
                throw new RuntimeException('ZIP содержит неканонический путь ' . $name);
            }
            $identity = strtolower($normalized);
            if (isset($seen[$identity])) {
                throw new RuntimeException('ZIP содержит duplicate path ' . $name);
            }
            $seen[$identity] = true;
            $this->assertRegularZipEntry($zip, $index, $name);
            $size = (int) ($stat['size'] ?? -1);
            $compressed = (int) ($stat['comp_size'] ?? -1);
            if ($size < 0 || $compressed < 0 || $size > $maxIndividualBytes) {
                throw new RuntimeException('ZIP individual uncompressed size превышает лимит: ' . $name);
            }
            $total += $size;
            $totalCompressed += $compressed;
            if ($total > $maxTotalBytes) {
                throw new RuntimeException('ZIP total uncompressed size превышает лимит');
            }
            if ($size > 0 && $size / max(1, $compressed) > $maxCompressionRatio) {
                throw new RuntimeException('ZIP compression ratio превышает лимит: ' . $name);
            }
        }
        if ($total > 0 && $total / max(1, $totalCompressed) > $maxCompressionRatio) {
            throw new RuntimeException('ZIP total compression ratio превышает лимит');
        }

        $expected = [];
        foreach ($expectedEntries as $entry) {
            $expected[strtolower(ArchivePathPolicy::normalize((string) $entry))] = true;
        }
        ksort($expected);
        ksort($seen);
        if (array_keys($seen) !== array_keys($expected)) {
            throw new RuntimeException('ZIP содержит отсутствующие или незаявленные entries');
        }
    }

    private function assertRegularZipEntry(ZipArchive $zip, int $index, string $name): void
    {
        if (!method_exists($zip, 'getExternalAttributesIndex')) {
            throw new RuntimeException('Версия ext-zip не позволяет безопасно проверить тип entries');
        }
        $opsys = 0;
        $attributes = 0;
        if (!$zip->getExternalAttributesIndex($index, $opsys, $attributes)) {
            throw new RuntimeException('Не удалось прочитать ZIP attributes для ' . $name);
        }
        if ($opsys === ZipArchive::OPSYS_UNIX) {
            $type = ($attributes >> 16) & 0170000;
            if ($type !== 0 && $type !== 0100000) {
                throw new RuntimeException('ZIP symlink/special entry запрещен: ' . $name);
            }
        }
    }

    private function stagePayload(string $payloadPath, array $manifest, int $updateId, string $claimToken): string
    {
        $stagingRoot = $this->basePath . '/storage/updates/staged';
        self::ensureDir($stagingRoot);
        $stagePath = $stagingRoot . '/' . $updateId . '-' . substr(hash('sha256', $claimToken), 0, 16);
        if (file_exists($stagePath) || is_link($stagePath) || !mkdir($stagePath, 0700, true)) {
            throw new RuntimeException('Не удалось создать уникальный staged release');
        }
        $zip = new ZipArchive();
        if ($zip->open($payloadPath) !== true) {
            throw new RuntimeException('Не удалось открыть payload для staging');
        }
        try {
            foreach ($manifest['files'] as $relative => $specification) {
                $spec = $this->fileSpecification($specification, (string) $relative);
                $target = $stagePath . '/' . $relative;
                self::ensureDir(dirname($target));
                $streamed = $this->streamEntryToFile(
                    $zip,
                    (string) $relative,
                    $target,
                    $this->maxFileBytes(),
                    $spec['size'] >= 0 ? $spec['size'] : null,
                );
                if (!hash_equals($spec['sha256'], $streamed['sha256']) || !chmod($target, $spec['mode'])) {
                    throw new RuntimeException('Staged file verification failed: ' . $relative);
                }
            }
        } catch (Throwable $exception) {
            $this->removeTree($stagePath);
            throw $exception;
        } finally {
            if (!$zip->close()) {
                throw new RuntimeException('Не удалось закрыть payload после staging');
            }
        }
        return $stagePath;
    }

    private function createVerifiedBackup(array $manifest, int $updateId): string
    {
        $backupPath = $this->basePath . '/storage/backups/update-' . $updateId . '-' . date('Ymd-His') . '.zip';
        $metadata = ['schema' => 1, 'new_files' => [], 'new_directories' => [], 'files' => []];
        $contents = [];
        foreach (array_keys($manifest['files']) as $relative) {
            $target = $this->targetPath((string) $relative, false);
            $parent = dirname((string) $relative);
            while ($parent !== '.' && $parent !== '') {
                if (!is_dir($this->basePath . '/' . $parent)) {
                    $metadata['new_directories'][$parent] = $parent;
                }
                $next = dirname($parent);
                if ($next === $parent) {
                    break;
                }
                $parent = $next;
            }
            if (!file_exists($target)) {
                $metadata['new_files'][] = $relative;
                continue;
            }
            if (is_link($target) || !is_file($target)) {
                throw new RuntimeException('Backup target должен быть обычным файлом: ' . $relative);
            }
            $content = file_get_contents($target);
            if ($content === false) {
                throw new RuntimeException('Не удалось прочитать файл для backup: ' . $relative);
            }
            $contents[$relative] = $content;
            $permissions = fileperms($target);
            if ($permissions === false) {
                throw new RuntimeException('Не удалось прочитать права файла для backup: ' . $relative);
            }
            $metadata['files'][$relative] = [
                'sha256' => hash('sha256', $content),
                'mode' => $permissions & 0777,
            ];
        }
        $metadata['new_directories'] = array_values($metadata['new_directories']);
        usort($metadata['new_directories'], static fn (string $left, string $right): int => strlen($right) <=> strlen($left));

        $zip = new ZipArchive();
        if ($zip->open($backupPath, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException('Не удалось создать резервную копию');
        }
        try {
            if (!$zip->addFromString('__backup.json', CanonicalJson::encode($metadata))) {
                throw new RuntimeException('Не удалось записать metadata резервной копии');
            }
            foreach ($contents as $relative => $content) {
                if (!$zip->addFromString('files/' . $relative, $content)) {
                    throw new RuntimeException('Не удалось добавить в backup файл ' . $relative);
                }
            }
            if (!$zip->close()) {
                throw new RuntimeException('Не удалось завершить резервную копию');
            }
        } catch (Throwable $exception) {
            try {
                $zip->close();
            } catch (Throwable) {
            }
            $this->unlinkChecked($backupPath, false);
            throw $exception;
        }
        try {
            if (!chmod($backupPath, 0600)) {
                throw new RuntimeException('Не удалось ограничить права резервной копии');
            }
            clearstatcache(true, $backupPath);
            $permissions = fileperms($backupPath);
            if ($permissions === false || (($permissions & 0077) !== 0)) {
                throw new RuntimeException('Резервная копия доступна посторонним пользователям');
            }
            $this->verifyBackup($backupPath);
        } catch (Throwable $exception) {
            $this->unlinkChecked($backupPath, false);
            throw $exception;
        }
        return $backupPath;
    }

    private function verifyBackup(string $backupPath): array
    {
        $zip = new ZipArchive();
        if ($zip->open($backupPath) !== true) {
            throw new RuntimeException('Не удалось открыть резервную копию для проверки');
        }
        try {
            $raw = $this->readEntry($zip, '__backup.json', 4 * 1024 * 1024);
            $metadata = json_decode($raw, true, 128, JSON_THROW_ON_ERROR);
            if (
                !is_array($metadata)
                || (int) ($metadata['schema'] ?? 0) !== 1
                || !is_array($metadata['files'] ?? null)
                || !is_array($metadata['new_files'] ?? null)
                || !is_array($metadata['new_directories'] ?? null)
            ) {
                throw new RuntimeException('Некорректная metadata резервной копии');
            }
            foreach ($metadata['files'] as $relative => $spec) {
                ArchivePathPolicy::normalize((string) $relative);
                $entry = 'files/' . $relative;
                $stat = $zip->statName($entry);
                $maxBytes = is_array($stat) ? (int) ($stat['size'] ?? -1) : -1;
                if ($maxBytes < 0) {
                    throw new RuntimeException('Backup не прочитал размер файла ' . $relative);
                }
                $hash = $this->hashEntry($zip, $entry, $maxBytes, null);
                if (!hash_equals((string) ($spec['sha256'] ?? ''), $hash)) {
                    throw new RuntimeException('Backup hash mismatch: ' . $relative);
                }
            }
            foreach ($metadata['new_files'] as $relative) {
                ArchivePathPolicy::normalize((string) $relative);
            }
            foreach ($metadata['new_directories'] as $relative) {
                ArchivePathPolicy::normalize((string) $relative . '/placeholder');
            }
            return $metadata;
        } finally {
            if (!$zip->close()) {
                throw new RuntimeException('Не удалось закрыть резервную копию после проверки');
            }
        }
    }

    private function restoreBackupVerified(string $backupPath): void
    {
        $metadata = $this->verifyBackup($backupPath);
        $zip = new ZipArchive();
        if ($zip->open($backupPath) !== true) {
            throw new RuntimeException('Не удалось открыть резервную копию для rollback');
        }
        try {
            foreach ($metadata['new_files'] as $relative) {
                $target = $this->targetPath((string) $relative, false);
                if (is_link($target)) {
                    throw new RuntimeException('Rollback обнаружил symlink: ' . $relative);
                }
                if (file_exists($target) && !unlink($target)) {
                    throw new RuntimeException('Rollback не удалил новый файл ' . $relative);
                }
            }
            foreach ($metadata['files'] as $relative => $spec) {
                $target = $this->targetPath((string) $relative, true);
                $temporary = $target . '.rollback-' . bin2hex(random_bytes(6));
                $entry = 'files/' . $relative;
                $stat = $zip->statName($entry);
                $maxBytes = is_array($stat) ? (int) ($stat['size'] ?? -1) : -1;
                if ($maxBytes < 0) {
                    throw new RuntimeException('Rollback не прочитал размер файла ' . $relative);
                }
                $this->streamEntryToFile($zip, $entry, $temporary, $maxBytes, null);
                if (!chmod($temporary, (int) ($spec['mode'] ?? 0644)) || !rename($temporary, $target)) {
                    @unlink($temporary);
                    throw new RuntimeException('Rollback не восстановил файл ' . $relative);
                }
            }
            foreach ($metadata['new_directories'] as $relative) {
                $directory = $this->basePath . '/' . $relative;
                if (is_link($directory) || (is_dir($directory) && !rmdir($directory))) {
                    throw new RuntimeException('Rollback не удалил новый каталог ' . $relative);
                }
            }
        } finally {
            if (!$zip->close()) {
                throw new RuntimeException('Не удалось закрыть backup после rollback');
            }
        }
        foreach ($metadata['new_files'] as $relative) {
            if (file_exists($this->targetPath((string) $relative, false))) {
                throw new RuntimeException('Rollback verification: новый файл остался ' . $relative);
            }
        }
        foreach ($metadata['files'] as $relative => $spec) {
            $target = $this->targetPath((string) $relative, false);
            $permissions = fileperms($target);
            if (
                !hash_equals((string) $spec['sha256'], $this->fileHash($target))
                || $permissions === false
                || (($permissions & 0777) !== (int) ($spec['mode'] ?? 0644))
            ) {
                throw new RuntimeException('Rollback verification: hash не восстановлен ' . $relative);
            }
        }
    }

    private function installStagedFiles(string $stagePath, array $manifest, int $updateId, string $claimToken): void
    {
        foreach ($manifest['files'] as $relative => $specification) {
            $spec = $this->fileSpecification($specification, (string) $relative);
            $source = $stagePath . '/' . $relative;
            if (is_link($source) || !is_file($source) || !hash_equals($spec['sha256'], $this->fileHash($source))) {
                throw new RuntimeException('Staged file изменился перед commit: ' . $relative);
            }
            $target = $this->targetPath((string) $relative, true);
            $temporary = dirname($target) . '/.' . basename($target) . '.update-' . $updateId . '-' . substr(hash('sha256', $claimToken), 0, 8);
            $this->copyFileChecked($source, $temporary, $spec['mode'], true);
            if (!rename($temporary, $target)) {
                @unlink($temporary);
                throw new RuntimeException('Не удалось атомарно установить файл ' . $relative);
            }
            clearstatcache(true, $target);
            if (!hash_equals($spec['sha256'], $this->fileHash($target))) {
                throw new RuntimeException('Hash установленного файла не совпадает: ' . $relative);
            }
        }
    }

    private function postInstallSmoke(array $manifest): void
    {
        $identity = new ReleaseIdentity($this->basePath);
        if (!hash_equals((string) $manifest['app_version'], $identity->appVersion())) {
            throw new RuntimeException('Smoke check: VERSION не активирован');
        }
        if (!hash_equals((string) $manifest['schema_version'], $identity->schemaVersion())) {
            throw new RuntimeException('Smoke check: SCHEMA_VERSION не активирован');
        }
        if (!hash_equals(CanonicalJson::encode($manifest['build']), CanonicalJson::encode($identity->summary()))) {
            throw new RuntimeException('Smoke check: release metadata не активирована');
        }
        foreach ($manifest['files'] as $relative => $specification) {
            $spec = $this->fileSpecification($specification, (string) $relative);
            $target = $this->targetPath((string) $relative, false);
            $permissions = is_file($target) ? fileperms($target) : false;
            if (
                !is_file($target)
                || is_link($target)
                || !hash_equals($spec['sha256'], $this->fileHash($target))
                || $permissions === false
                || (($permissions & 0777) !== $spec['mode'])
            ) {
                throw new RuntimeException('Smoke check: установленный файл поврежден ' . $relative);
            }
        }
        if ((int) Database::connection()->query('SELECT 1')->fetchColumn() !== 1) {
            throw new RuntimeException('Smoke check: database недоступна');
        }
    }

    private function assertUpgradeAllowed(array $manifest, bool $requireRecoveryState = true): void
    {
        $currentIdentity = new ReleaseIdentity($this->basePath);
        $currentVersion = $currentIdentity->appVersion();
        $currentSchemaVersion = $currentIdentity->schemaVersion();
        $version = (string) $manifest['app_version'];
        if (version_compare($version, $currentVersion, '<=')) {
            throw new UpdateValidationException(
                UpdateValidationException::ANTI_ROLLBACK,
                'Anti-rollback: версия должна быть выше current version ' . $currentVersion,
            );
        }
        if (version_compare($currentVersion, (string) $manifest['min_app_version'], '<')) {
            throw new RuntimeException('Обновление требует app_version не ниже ' . $manifest['min_app_version']);
        }
        if (version_compare((string) $manifest['schema_version'], $currentSchemaVersion, '<')) {
            throw new UpdateValidationException(
                UpdateValidationException::ANTI_ROLLBACK,
                'Schema rollback запрещен: target ' . $manifest['schema_version'] . ', current ' . $currentSchemaVersion,
            );
        }
        $highWater = $currentVersion;
        try {
            $columns = $requireRecoveryState ? 'version,status,recovery_state' : 'version,status';
            $rows = Database::connection()->query('SELECT ' . $columns . ' FROM app_updates')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                if ($requireRecoveryState && ($row['recovery_state'] ?? '') === 'manual_recovery_required') {
                    throw new RuntimeException('manual_recovery_required: завершите recovery предыдущего обновления');
                }
                if (
                    ($row['status'] ?? '') !== 'installed'
                    && (!$requireRecoveryState || ($row['recovery_state'] ?? '') !== 'manual_recovery_required')
                ) {
                    continue;
                }
                $installedVersion = ReleaseIdentity::assertVersion((string) $row['version'], 'app_updates.version');
                if (version_compare($installedVersion, $highWater, '>')) {
                    $highWater = $installedVersion;
                }
            }
        } catch (PDOException $exception) {
            throw new RuntimeException('T11 database migration не применена: ' . $exception->getMessage(), 0, $exception);
        }
        if (version_compare($version, $highWater, '<=')) {
            throw new UpdateValidationException(
                UpdateValidationException::ANTI_ROLLBACK,
                'Anti-rollback: версия должна быть выше high-water mark ' . $highWater,
            );
        }
    }

    /**
     * The signed updater introduced its durable claim columns in 0.3.51. A real
     * 0.3.42 database cannot create the first claim until that additive,
     * repeat-safe migration exists, so bootstrap only this verified package
     * entry before the normal claimed install. A retry safely completes any
     * partial DDL and the regular ordered migration pass treats it as a no-op.
     *
     * @param array{manifest:array,payload_path:string} $package
     */
    private function bootstrapUpdaterState(array $package): void
    {
        if ($this->updaterStateReady()) {
            return;
        }
        $migrations = $package['manifest']['migrations'] ?? [];
        $specification = $package['manifest']['files'][self::UPDATER_STATE_MIGRATION] ?? null;
        if (!is_array($migrations) || !in_array(self::UPDATER_STATE_MIGRATION, $migrations, true) || $specification === null) {
            throw new RuntimeException('Signed package не может bootstrap legacy updater state');
        }
        $spec = $this->fileSpecification($specification, self::UPDATER_STATE_MIGRATION);
        $payload = new ZipArchive();
        if ($payload->open((string) $package['payload_path']) !== true) {
            throw new RuntimeException('Не удалось открыть verified payload для updater-state bootstrap');
        }
        try {
            $sql = $this->readEntry($payload, self::UPDATER_STATE_MIGRATION, $this->maxFileBytes());
        } finally {
            if (!$payload->close()) {
                throw new RuntimeException('Не удалось закрыть payload после updater-state bootstrap');
            }
        }
        if (strlen($sql) !== $spec['size'] || !hash_equals($spec['sha256'], hash('sha256', $sql))) {
            throw new RuntimeException('Updater-state migration не прошла signed hash/size check');
        }
        $prepared = $this->prepareMigrationSql($sql);
        if (trim($prepared) !== '') {
            Database::connection()->exec($prepared);
        }
        if (!$this->updaterStateReady()) {
            throw new RuntimeException('Updater-state bootstrap не создал durable claim contract');
        }
    }

    private function updaterStateReady(): bool
    {
        foreach (['release_key_id', 'payload_sha256', 'phase', 'recovery_state', 'recovery_artifact'] as $column) {
            if (!$this->columnExists('app_updates', $column)) {
                return false;
            }
        }
        return $this->tableExists('update_install_claims');
    }

    /** @return array{0:int,1:string} */
    private function claimInstall(int $adminId, string $archiveName, array $package, string $claimToken): array
    {
        $leaseUntil = date('Y-m-d H:i:s', time() + max(60, (int) Config::get('updates.install_claim_seconds', 900)));
        $result = Database::transaction(function (PDO $pdo) use ($adminId, $archiveName, $package, $claimToken, $leaseUntil): array {
            $stmt = $pdo->prepare(Database::forUpdate('SELECT * FROM update_install_claims WHERE lock_name=?'));
            $stmt->execute(['global']);
            $claim = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($claim) {
                $active = strtotime((string) ($claim['lease_until'] ?? '')) >= time();
                $unsafeStale = self::phaseRank((string) ($claim['phase'] ?? '')) >= self::phaseRank('maintenance_enabled');
                if ($active) {
                    return ['blocked' => 'update_in_progress'];
                }
                if ($unsafeStale) {
                    if ((int) ($claim['update_id'] ?? 0) > 0) {
                        $pdo->prepare("UPDATE app_updates SET status='failed', recovery_state='manual_recovery_required', error_message=? WHERE id=?")
                            ->execute(['Обнаружен stale install claim после mutating phase', (int) $claim['update_id']]);
                    }
                    return [
                        'blocked' => 'manual_recovery_required',
                        'update_id' => (int) ($claim['update_id'] ?? 0),
                        'owner_token' => (string) ($claim['owner_token'] ?? ''),
                    ];
                }
                if ((int) ($claim['update_id'] ?? 0) > 0) {
                    $pdo->prepare("UPDATE app_updates SET status='failed', recovery_state='none', error_message=? WHERE id=?")
                        ->execute(['Stale install claim до mutating phase безопасно освобожден', (int) $claim['update_id']]);
                }
                $pdo->prepare('DELETE FROM update_install_claims WHERE lock_name=?')->execute(['global']);
            }

            $manifestJson = json_encode($package['manifest'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $insert = $pdo->prepare(
                "INSERT INTO app_updates
                 (admin_id,version,previous_version,archive_name,archive_sha256,status,manifest,release_key_id,payload_sha256,phase,recovery_state)
                 VALUES (?,?,?,?,?,'validated',?,?,?,'validated','none')"
            );
            $insert->execute([
                $adminId,
                (string) $package['manifest']['app_version'],
                (new ReleaseIdentity($this->basePath))->appVersion(),
                $archiveName,
                $package['package_sha256'],
                $manifestJson,
                (string) $package['release']['key_id'],
                $package['payload_sha256'],
            ]);
            $updateId = (int) $pdo->lastInsertId();
            try {
                $pdo->prepare(
                    'INSERT INTO update_install_claims (lock_name,owner_token,update_id,phase,lease_until,acquired_at,updated_at)
                     VALUES (?,?,?,?,?,?,?)'
                )->execute(['global', $claimToken, $updateId, 'validated', $leaseUntil, Database::now(), Database::now()]);
            } catch (PDOException $exception) {
                throw new RuntimeException('update_in_progress', 0, $exception);
            }
            return ['update_id' => $updateId];
        });
        if (isset($result['blocked'])) {
            if (
                $result['blocked'] === 'manual_recovery_required'
                && (int) ($result['update_id'] ?? 0) > 0
                && !$this->maintenance->isEnabled()
            ) {
                try {
                    $this->maintenance->enable(
                        (int) $result['update_id'],
                        (string) ($result['owner_token'] ?? ''),
                        'manual_recovery_required',
                    );
                } catch (Throwable $exception) {
                    throw new RuntimeException(
                        'manual_recovery_required: maintenance mode не восстановлен',
                        0,
                        $exception,
                    );
                }
            }
            throw new RuntimeException((string) $result['blocked']);
        }
        return [(int) $result['update_id'], $claimToken];
    }

    private function checkpoint(int $updateId, string $claimToken, string $phase): void
    {
        $leaseUntil = date('Y-m-d H:i:s', time() + max(60, (int) Config::get('updates.install_claim_seconds', 900)));
        Database::transaction(function (PDO $pdo) use ($updateId, $claimToken, $phase, $leaseUntil): void {
            $claim = $pdo->prepare(
                "UPDATE update_install_claims SET phase=?,lease_until=?,updated_at=?
                 WHERE lock_name='global' AND owner_token=? AND update_id=?"
            );
            $claim->execute([$phase, $leaseUntil, Database::now(), $claimToken, $updateId]);
            if ($claim->rowCount() !== 1) {
                throw new RuntimeException('DB install claim потерян');
            }
            $pdo->prepare("UPDATE app_updates SET status='installing',phase=? WHERE id=?")->execute([$phase, $updateId]);
        });
        $this->injectFault('after_' . $phase);
    }

    private function markInstalledPendingRelease(int $updateId, string $claimToken): void
    {
        Database::transaction(function (PDO $pdo) use ($updateId, $claimToken): void {
            $claim = $pdo->prepare(
                "UPDATE update_install_claims SET phase='installed_pending_release',lease_until=?,updated_at=?
                 WHERE lock_name='global' AND owner_token=? AND update_id=?"
            );
            $claim->execute([
                date('Y-m-d H:i:s', time() + max(60, (int) Config::get('updates.install_claim_seconds', 900))),
                Database::now(),
                $claimToken,
                $updateId,
            ]);
            if ($claim->rowCount() !== 1) {
                throw new RuntimeException('Не удалось сохранить pending-release DB claim');
            }
            $pdo->prepare(
                "UPDATE app_updates SET status='installed',phase='installed_pending_release',recovery_state='none',installed_at=?,error_message=NULL WHERE id=?"
            )->execute([Database::now(), $updateId]);
        });
    }

    private function releaseInstalledClaim(int $updateId, string $claimToken): void
    {
        Database::transaction(function (PDO $pdo) use ($updateId, $claimToken): void {
            $delete = $pdo->prepare("DELETE FROM update_install_claims WHERE lock_name='global' AND owner_token=? AND update_id=?");
            $delete->execute([$claimToken, $updateId]);
            if ($delete->rowCount() !== 1) {
                throw new RuntimeException('Не удалось освободить DB install claim');
            }
            $updated = $pdo->prepare("UPDATE app_updates SET phase='installed' WHERE id=? AND status='installed'");
            $updated->execute([$updateId]);
            if ($updated->rowCount() !== 1) {
                throw new RuntimeException('Не удалось финализировать installed update record');
            }
        });
    }

    private function markRolledBack(int $updateId, string $claimToken, Throwable $error): void
    {
        Database::transaction(function (PDO $pdo) use ($updateId, $claimToken, $error): void {
            $pdo->prepare("DELETE FROM update_install_claims WHERE lock_name='global' AND owner_token=? AND update_id=?")
                ->execute([$claimToken, $updateId]);
            $pdo->prepare(
                "UPDATE app_updates SET status='rolled_back',phase='rolled_back',recovery_state='verified_file_rollback',error_message=? WHERE id=?"
            )->execute([mb_substr($error->getMessage(), 0, 5000), $updateId]);
        });
    }

    private function markFailedBeforeMutation(int $updateId, string $claimToken, Throwable $error): void
    {
        Database::transaction(function (PDO $pdo) use ($updateId, $claimToken, $error): void {
            $pdo->prepare("DELETE FROM update_install_claims WHERE lock_name='global' AND owner_token=? AND update_id=?")
                ->execute([$claimToken, $updateId]);
            $pdo->prepare("UPDATE app_updates SET status='failed',recovery_state='none',error_message=? WHERE id=?")
                ->execute([mb_substr($error->getMessage(), 0, 5000), $updateId]);
        });
    }

    private function markManualRecovery(
        int $updateId,
        string $claimToken,
        string $phase,
        Throwable $error,
        ?string $archivePath,
        ?string $backupPath,
        ?string $stagePath,
    ): void {
        try {
            if (!$this->maintenance->isEnabled()) {
                $this->maintenance->enable($updateId, $claimToken, 'manual_recovery_required');
            }
        } catch (Throwable) {
            // DB state below remains authoritative if the shared marker cannot be written.
        }
        $artifact = json_encode([
            'archive_path' => $archivePath,
            'backup_path' => $backupPath,
            'stage_path' => $stagePath,
            'phase' => $phase,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        Database::transaction(function (PDO $pdo) use ($updateId, $claimToken, $phase, $error, $artifact): void {
            $pdo->prepare(
                "UPDATE app_updates SET status='failed',phase=?,recovery_state='manual_recovery_required',recovery_artifact=?,error_message=? WHERE id=?"
            )->execute([$phase, $artifact, mb_substr($error->getMessage(), 0, 5000), $updateId]);
            $pdo->prepare(
                "UPDATE update_install_claims SET phase='manual_recovery_required',lease_until=?,updated_at=?
                 WHERE lock_name='global' AND owner_token=? AND update_id=?"
            )->execute([date('Y-m-d H:i:s', time() + 86400), Database::now(), $claimToken, $updateId]);
        });
    }

    private function updateRecord(int $updateId, array $values): void
    {
        $allowed = ['backup_path'];
        foreach ($values as $column => $value) {
            if (!in_array($column, $allowed, true)) {
                throw new RuntimeException('Unsupported app_updates column');
            }
            Database::connection()->prepare('UPDATE app_updates SET ' . $column . '=? WHERE id=?')->execute([$value, $updateId]);
        }
    }

    private function withOsLock(callable $callback): mixed
    {
        self::ensureDir($this->basePath . '/storage');
        $path = $this->basePath . '/storage/update-install.lock';
        if (is_link($path)) {
            throw new RuntimeException('OS update lock не должен быть symlink');
        }
        $handle = fopen($path, 'c+b');
        if ($handle === false || !chmod($path, 0600)) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            throw new RuntimeException('Не удалось открыть OS update lock');
        }
        $descriptor = fstat($handle);
        $pathname = lstat($path);
        if (
            $descriptor === false
            || $pathname === false
            || is_link($path)
            || ((((int) ($descriptor['mode'] ?? 0)) & 0170000) !== 0100000)
            || (int) ($descriptor['nlink'] ?? 0) !== 1
            || ($descriptor['dev'] ?? null) !== ($pathname['dev'] ?? null)
            || ($descriptor['ino'] ?? null) !== ($pathname['ino'] ?? null)
        ) {
            fclose($handle);
            throw new RuntimeException('OS update lock path изменился во время открытия');
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new RuntimeException('update_in_progress');
        }
        try {
            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function externalKeyringPath(): string
    {
        $configured = (string) Config::get('updates.keyring_path', dirname($this->basePath) . '/vpn-cabinet-update-keys.json');
        $keyring = realpath($configured);
        $root = realpath($this->basePath);
        if ($keyring === false || $root === false || ArchivePathPolicy::isContained($root, $keyring)) {
            throw new RuntimeException('Public update keyring должен находиться вне update paths');
        }
        return $keyring;
    }

    private function targetPath(string $relative, bool $createParents): string
    {
        $relative = ArchivePathPolicy::normalize($relative);
        $root = realpath($this->basePath);
        if ($root === false) {
            throw new RuntimeException('Не удалось canonicalize корень приложения');
        }
        $segments = explode('/', $relative);
        array_pop($segments);
        $current = $root;
        foreach ($segments as $segment) {
            $current .= '/' . $segment;
            if (is_link($current)) {
                throw new RuntimeException('Symlink в целевом пути обновления: ' . $relative);
            }
            if (file_exists($current) && !is_dir($current)) {
                throw new RuntimeException('Компонент целевого пути не является каталогом: ' . $relative);
            }
            if (!file_exists($current) && $createParents && !mkdir($current, 0770)) {
                throw new RuntimeException('Не удалось создать целевой каталог: ' . $relative);
            }
            if (is_dir($current)) {
                $canonical = realpath($current);
                if ($canonical === false || !ArchivePathPolicy::isContained($root, $canonical)) {
                    throw new RuntimeException('Целевой путь выходит из корня приложения: ' . $relative);
                }
            }
        }
        $target = $root . '/' . $relative;
        if (is_link($target)) {
            throw new RuntimeException('Целевой файл обновления не должен быть symlink: ' . $relative);
        }
        return $target;
    }

    private function readEntry(ZipArchive $zip, string $name, int $maxBytes): string
    {
        $stream = $zip->getStream($name);
        if (!is_resource($stream)) {
            throw new RuntimeException('Не удалось открыть ZIP entry ' . $name);
        }
        $contents = '';
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, min(65536, $maxBytes + 1 - strlen($contents)));
                if ($chunk === false) {
                    throw new RuntimeException('Ошибка чтения ZIP entry ' . $name);
                }
                $contents .= $chunk;
                if (strlen($contents) > $maxBytes) {
                    throw new RuntimeException('ZIP entry превышает лимит: ' . $name);
                }
            }
        } finally {
            fclose($stream);
        }
        return $contents;
    }

    private function hashEntry(ZipArchive $zip, string $name, int $maxBytes, ?int $expectedBytes): string
    {
        if ($maxBytes < 0 || ($expectedBytes !== null && $expectedBytes < 0)) {
            throw new RuntimeException('Некорректный лимит ZIP entry: ' . $name);
        }
        $stream = $zip->getStream($name);
        if (!is_resource($stream)) {
            throw new RuntimeException('Не удалось открыть ZIP entry ' . $name);
        }
        $hash = hash_init('sha256');
        $bytes = 0;
        try {
            while (!feof($stream)) {
                $remaining = $maxBytes - $bytes;
                $readBytes = $remaining >= 65536 ? 65536 : $remaining + 1;
                $chunk = fread($stream, $readBytes);
                if ($chunk === false) {
                    throw new RuntimeException('Ошибка чтения ZIP entry ' . $name);
                }
                $bytes += strlen($chunk);
                if ($bytes > $maxBytes) {
                    throw new RuntimeException('ZIP entry превышает лимит: ' . $name);
                }
                hash_update($hash, $chunk);
            }
        } finally {
            fclose($stream);
        }
        if ($expectedBytes !== null && $expectedBytes >= 0 && $bytes !== $expectedBytes) {
            throw new UpdateValidationException(
                UpdateValidationException::PAYLOAD_SIZE_MISMATCH,
                'Размер ZIP entry не совпадает с manifest: ' . $name,
            );
        }
        return hash_final($hash);
    }

    /** @return array{sha256:string,bytes:int} */
    private function streamEntryToFile(
        ZipArchive $zip,
        string $name,
        string $target,
        int $maxBytes,
        ?int $expectedBytes,
    ): array
    {
        if ($maxBytes < 0 || ($expectedBytes !== null && $expectedBytes < 0)) {
            throw new RuntimeException('Некорректный лимит ZIP entry: ' . $name);
        }
        $input = $zip->getStream($name);
        if (!is_resource($input)) {
            throw new RuntimeException('Не удалось открыть ZIP entry ' . $name);
        }
        $previousUmask = umask(0077);
        try {
            $output = fopen($target, 'xb');
        } finally {
            umask($previousUmask);
        }
        if ($output === false) {
            fclose($input);
            throw new RuntimeException('Не удалось создать staged файл ' . $name);
        }
        $hash = hash_init('sha256');
        $bytes = 0;
        try {
            while (!feof($input)) {
                $remaining = $maxBytes - $bytes;
                $readBytes = $remaining >= 65536 ? 65536 : $remaining + 1;
                $chunk = fread($input, $readBytes);
                if ($chunk === false) {
                    throw new RuntimeException('Ошибка чтения ZIP entry ' . $name);
                }
                if ($chunk === '') {
                    continue;
                }
                $bytes += strlen($chunk);
                if ($bytes > $maxBytes) {
                    throw new RuntimeException('ZIP entry превышает лимит: ' . $name);
                }
                hash_update($hash, $chunk);
                $written = 0;
                while ($written < strlen($chunk)) {
                    $count = fwrite($output, substr($chunk, $written));
                    if ($count === false || $count === 0) {
                        throw new RuntimeException('Ошибка записи staged файла ' . $name);
                    }
                    $written += $count;
                }
            }
            if (!fflush($output) || (function_exists('fsync') && !fsync($output))) {
                throw new RuntimeException('Не удалось синхронизировать staged файл ' . $name);
            }
        } catch (Throwable $exception) {
            fclose($input);
            fclose($output);
            @unlink($target);
            throw $exception;
        }
        fclose($input);
        fclose($output);
        if ($expectedBytes !== null && $bytes !== $expectedBytes) {
            @unlink($target);
            throw new UpdateValidationException(
                UpdateValidationException::PAYLOAD_SIZE_MISMATCH,
                'Размер staged файла не совпадает с manifest: ' . $name,
            );
        }
        return ['sha256' => hash_final($hash), 'bytes' => $bytes];
    }

    private function copyFileChecked(string $source, string $target, int $mode, bool $exclusive = false): void
    {
        if (is_link($source) || !is_file($source)) {
            throw new RuntimeException('Source file небезопасен: ' . $source);
        }
        $input = fopen($source, 'rb');
        if ($input === false) {
            throw new RuntimeException('Не удалось открыть source file');
        }
        $previousUmask = umask(0077);
        try {
            $output = fopen($target, $exclusive ? 'xb' : 'wb');
        } finally {
            umask($previousUmask);
        }
        if ($output === false) {
            fclose($input);
            throw new RuntimeException('Не удалось создать target file');
        }
        try {
            while (!feof($input)) {
                $chunk = fread($input, 65536);
                if ($chunk === false) {
                    throw new RuntimeException('Ошибка чтения source file');
                }
                $offset = 0;
                while ($offset < strlen($chunk)) {
                    $written = fwrite($output, substr($chunk, $offset));
                    if ($written === false || $written === 0) {
                        throw new RuntimeException('Ошибка записи target file');
                    }
                    $offset += $written;
                }
            }
            if (!fflush($output) || (function_exists('fsync') && !fsync($output)) || !chmod($target, $mode)) {
                throw new RuntimeException('Не удалось синхронизировать target file');
            }
        } catch (Throwable $exception) {
            fclose($input);
            fclose($output);
            @unlink($target);
            throw $exception;
        }
        fclose($input);
        fclose($output);
        if (!hash_equals($this->fileHash($source), $this->fileHash($target))) {
            @unlink($target);
            throw new RuntimeException('Copy verification failed');
        }
    }

    private function temporaryFile(string $prefix): string
    {
        $path = tempnam(sys_get_temp_dir(), $prefix);
        if ($path === false || is_link($path) || !chmod($path, 0600)) {
            if (is_string($path)) {
                @unlink($path);
            }
            throw new RuntimeException('Не удалось создать private temporary file');
        }
        if (!unlink($path)) {
            throw new RuntimeException('Не удалось подготовить exclusive temporary path');
        }
        return $path;
    }

    private function fileHash(string $path): string
    {
        $hash = hash_file('sha256', $path);
        if ($hash === false) {
            throw new RuntimeException('Не удалось вычислить SHA-256: ' . $path);
        }
        return $hash;
    }

    private function prepareMigrationSql(string $sql): string
    {
        if (!Database::isSqlite()) {
            $sql = MysqlMigrationNormalizer::normalize(
                Database::connection(),
                $sql,
                $this->basePath . '/database/schema.sql',
            );
        }
        if (str_contains($sql, '-- vpn-cabinet: schema-parity-repair-v1')) {
            SchemaParityRepair::apply(
                Database::connection(),
                $this->basePath . '/database/schema.sqlite.sql',
                $this->basePath . '/database/schema.sql',
                function (string $point): void {
                    $this->injectFault($point);
                },
            );
            return '';
        }
        $prepared = preg_replace_callback(
            '/CREATE\s+(UNIQUE\s+)?INDEX\s+`?([A-Za-z0-9_]+)`?\s+ON\s+`?([A-Za-z0-9_]+)`?\s*\(([^;]+)\)\s*;?/i',
            function (array $match): string {
                $unique = trim((string) $match[1]) !== '';
                $table = (string) $match[3];
                return $this->indexExists($table, (string) $match[2])
                    || $this->equivalentMysqlIndexExists($table, (string) $match[4], $unique)
                    ? ''
                    : (string) $match[0];
            },
            $sql,
        );
        $prepared = preg_replace_callback(
            '/ALTER\s+TABLE\s+([A-Za-z0-9_]+)\s+ADD\s+COLUMN\s+([A-Za-z0-9_]+)\s+[^;]+;?/i',
            function (array $match): string {
                return $this->columnExists((string) $match[1], (string) $match[2]) ? '' : (string) $match[0];
            },
            $prepared ?? $sql,
        );
        return $prepared ?? $sql;
    }

    private function indexExists(string $table, string $index): bool
    {
        $pdo = Database::connection();
        if (Database::isSqlite()) {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM sqlite_master WHERE type="index" AND tbl_name=? AND name=?');
            $stmt->execute([$table, $index]);
            return (int) $stmt->fetchColumn() > 0;
        }
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.statistics
             WHERE table_schema=DATABASE() AND table_name=? AND index_name=?'
        );
        $stmt->execute([$table, $index]);
        return (int) $stmt->fetchColumn() > 0;
    }

    private function equivalentMysqlIndexExists(string $table, string $columnsSql, bool $unique): bool
    {
        if (Database::isSqlite()) {
            return false;
        }
        $wanted = $this->simpleIndexColumns($columnsSql);
        if ($wanted === null) {
            return false;
        }
        $stmt = Database::connection()->prepare(
            'SELECT index_name,non_unique,column_name,seq_in_index
             FROM information_schema.statistics
             WHERE table_schema=DATABASE() AND table_name=?
             ORDER BY index_name,seq_in_index'
        );
        $stmt->execute([$table]);
        $indexes = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $name = (string) $row['index_name'];
            $indexes[$name]['unique'] = (int) $row['non_unique'] === 0;
            $indexes[$name]['columns'][] = strtolower((string) $row['column_name']);
        }
        foreach ($indexes as $index) {
            if ($index['unique'] === $unique && $index['columns'] === $wanted) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string>|null */
    private function simpleIndexColumns(string $columnsSql): ?array
    {
        $columns = [];
        foreach (explode(',', $columnsSql) as $part) {
            if (preg_match('/^\s*`?([A-Za-z_][A-Za-z0-9_]*)`?(?:\s+(?:ASC|DESC))?\s*$/i', $part, $match) !== 1) {
                return null;
            }
            $columns[] = strtolower((string) $match[1]);
        }
        return $columns;
    }

    private function columnExists(string $table, string $column): bool
    {
        $pdo = Database::connection();
        if (Database::isSqlite()) {
            foreach ($pdo->query('PRAGMA table_info("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (strcasecmp((string) ($row['name'] ?? ''), $column) === 0) {
                    return true;
                }
            }
            return false;
        }
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema=DATABASE() AND table_name=? AND column_name=?'
        );
        $stmt->execute([$table, $column]);
        return (int) $stmt->fetchColumn() > 0;
    }

    private function tableExists(string $table): bool
    {
        $pdo = Database::connection();
        if (Database::isSqlite()) {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM sqlite_master WHERE type="table" AND name=?');
            $stmt->execute([$table]);
            return (int) $stmt->fetchColumn() > 0;
        }
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema=DATABASE() AND table_name=?'
        );
        $stmt->execute([$table]);
        return (int) $stmt->fetchColumn() > 0;
    }

    private function injectFault(string $point): void
    {
        if ($this->faultInjector !== null) {
            ($this->faultInjector)($point);
        }
    }

    private function maxPackageBytes(): int
    {
        return max(1, (int) Config::get('updates.max_zip_mb', 50)) * 1024 * 1024;
    }

    private function maxFileBytes(): int
    {
        return max(1, (int) Config::get('updates.max_file_mb', 16)) * 1024 * 1024;
    }

    private static function phaseRank(string $phase): int
    {
        if (str_starts_with($phase, 'migration_applied:')) {
            return 80;
        }
        return self::PHASE_RANK[$phase] ?? 0;
    }

    private function unlinkChecked(string $path, bool $required): void
    {
        if (!file_exists($path)) {
            if ($required) {
                throw new RuntimeException('Не найден файл для удаления: ' . $path);
            }
            return;
        }
        if (is_link($path) || !is_file($path) || !unlink($path)) {
            if ($required) {
                throw new RuntimeException('Не удалось безопасно удалить файл: ' . $path);
            }
            return;
        }
    }

    private function removeTree(string $path): void
    {
        if (!file_exists($path)) {
            return;
        }
        if (is_link($path) || !is_dir($path)) {
            throw new RuntimeException('Небезопасный staged path для cleanup');
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            $pathname = $entry->getPathname();
            if ($entry->isLink() || $entry->isFile()) {
                if (!unlink($pathname)) {
                    throw new RuntimeException('Не удалось удалить staged file');
                }
            } elseif (!rmdir($pathname)) {
                throw new RuntimeException('Не удалось удалить staged directory');
            }
        }
        if (!rmdir($path)) {
            throw new RuntimeException('Не удалось удалить staged release');
        }
    }

    private static function ensureDir(string $path): void
    {
        if (is_link($path)) {
            throw new RuntimeException('Каталог не должен быть symlink: ' . $path);
        }
        if (!is_dir($path) && !mkdir($path, 0770, true) && !is_dir($path)) {
            throw new RuntimeException('Не удалось создать каталог ' . $path);
        }
    }
}
