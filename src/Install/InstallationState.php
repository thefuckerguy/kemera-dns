<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Install;

use RuntimeException;
use Vpn\Cabinet\Core\Config;

final class InstallationState
{
    public function __construct(
        private readonly string $markerPath = BASE_PATH . '/storage/install-complete.marker',
        private readonly string $envPath = BASE_PATH . '/.env',
        private readonly string $sqlitePath = BASE_PATH . '/storage/database.sqlite',
    ) {
    }

    public function isSealed(): bool
    {
        return InstallerAccessPolicy::isPermanentlyDisabled(
            Config::get('system.installed', false) === true,
            is_file($this->envPath) || is_link($this->envPath),
            is_file($this->markerPath) || is_link($this->markerPath),
            is_file($this->sqlitePath) || is_link($this->sqlitePath),
        );
    }

    public function seal(): void
    {
        if (is_link($this->markerPath)) {
            throw new RuntimeException('Маркер завершённой установки не должен быть символической ссылкой.');
        }
        if (is_file($this->markerPath)) {
            clearstatcache(true, $this->markerPath);
            if ((((int) fileperms($this->markerPath)) & 0077) !== 0 && !chmod($this->markerPath, 0600)) {
                throw new RuntimeException('Не удалось ограничить права маркера установки.');
            }
            return;
        }

        $directory = dirname($this->markerPath);
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('Не удалось создать каталог маркера установки.');
        }
        $previousUmask = umask(0077);
        try {
            $handle = fopen($this->markerPath, 'xb');
        } finally {
            umask($previousUmask);
        }
        if ($handle === false) {
            if (is_file($this->markerPath)) {
                return;
            }
            throw new RuntimeException('Не удалось создать маркер завершённой установки.');
        }
        try {
            if (!chmod($this->markerPath, 0600)
                || fwrite($handle, "installed\n") !== strlen("installed\n")
                || !fflush($handle)
                || (function_exists('fsync') && !fsync($handle))) {
                throw new RuntimeException('Не удалось сохранить маркер завершённой установки.');
            }
        } finally {
            fclose($handle);
        }
    }
}
