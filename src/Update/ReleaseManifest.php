<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Update;

use Vpn\Cabinet\Release\ReleaseIdentity;

final class ReleaseManifest
{
    public const DIGEST_FORMAT = 'vpn-cabinet-file-manifest-v1';

    /** @param array<string,mixed> $files */
    public static function digest(array $files, string $appVersion, string $schemaVersion): string
    {
        unset($files[ReleaseIdentity::METADATA_FILE]);
        ksort($files, SORT_STRING);
        return hash('sha256', CanonicalJson::encode([
            'format' => self::DIGEST_FORMAT,
            'product' => ReleaseIdentity::PRODUCT,
            'app_version' => $appVersion,
            'schema_version' => $schemaVersion,
            'files' => $files,
        ]));
    }
}
