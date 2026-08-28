<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Install;

final class InstallerAccessPolicy
{
    public const FRESH_ANONYMOUS_STATUS = 403;
    public const PERMANENTLY_DISABLED_STATUS = 404;

    public static function isPermanentlyDisabled(
        bool $configuredInstalled,
        bool $envExists,
        bool $markerExists = false,
        bool $databaseExists = false,
    ): bool
    {
        return $configuredInstalled || $envExists || $markerExists || $databaseExists;
    }

    public static function responseStatus(
        bool $configuredInstalled,
        bool $envExists,
        bool $markerExists = false,
        bool $databaseExists = false,
    ): int
    {
        return self::isPermanentlyDisabled($configuredInstalled, $envExists, $markerExists, $databaseExists)
            ? self::PERMANENTLY_DISABLED_STATUS
            : self::FRESH_ANONYMOUS_STATUS;
    }
}
