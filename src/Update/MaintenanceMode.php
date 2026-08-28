<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Update;

use RuntimeException;
use Throwable;
use Vpn\Cabinet\Core\Database;

final class MaintenanceMode
{
    public function __construct(private readonly ?string $basePath = null)
    {
    }

    public function isEnabled(): bool
    {
        if (is_file($this->path())) {
            return true;
        }
        if ($this->basePath !== null) {
            return false;
        }
        try {
            $claim = Database::connection()->query(
                "SELECT phase,lease_until FROM update_install_claims WHERE lock_name='global'"
            )->fetch(\PDO::FETCH_ASSOC);
            if (is_array($claim)) {
                $active = strtotime((string) ($claim['lease_until'] ?? '')) >= time();
                $phase = (string) ($claim['phase'] ?? '');
                $unsafe = in_array($phase, [
                    'maintenance_enabled',
                    'files_committed',
                    'migrations_started',
                    'smoke_passed',
                    'installed_pending_release',
                    'maintenance_disabled',
                    'manual_recovery_required',
                ], true) || str_starts_with($phase, 'migration_applied:');
                if ($active || $unsafe) {
                    return true;
                }
            }
            $manual = (int) Database::connection()->query(
                "SELECT COUNT(*) FROM app_updates WHERE recovery_state='manual_recovery_required'"
            )->fetchColumn();
            return $manual > 0;
        } catch (Throwable) {
            // An installed node with unknown updater DB state must fail closed.
            return true;
        }
    }

    public function blocks(string $path, string $method, bool $isAdminPath, bool $isHealthPath): bool
    {
        if (!$this->isEnabled() || $isHealthPath) {
            return false;
        }
        if (!in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return true;
        }
        return !$isAdminPath;
    }

    public function enable(int $updateId, string $token, string $phase): void
    {
        $directory = dirname($this->path());
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('Не удалось создать каталог maintenance marker');
        }
        $temporary = $this->path() . '.tmp-' . bin2hex(random_bytes(6));
        $payload = json_encode([
            'update_id' => $updateId,
            'token' => hash('sha256', $token),
            'phase' => $phase,
            'enabled_at' => gmdate(DATE_ATOM),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (file_put_contents($temporary, $payload, LOCK_EX) !== strlen($payload) || !chmod($temporary, 0600) || !rename($temporary, $this->path())) {
            @unlink($temporary);
            throw new RuntimeException('Не удалось включить maintenance mode');
        }
    }

    public function disable(): void
    {
        if (is_file($this->path()) && !unlink($this->path())) {
            throw new RuntimeException('Не удалось выключить maintenance mode');
        }
    }

    public function path(): string
    {
        return ($this->basePath ?? BASE_PATH) . '/storage/maintenance.lock';
    }
}
