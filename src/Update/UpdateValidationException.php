<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Update;

use RuntimeException;
use Throwable;

final class UpdateValidationException extends RuntimeException
{
    public const SIGNATURE_INVALID = 'SIGNATURE_INVALID';
    public const MANIFEST_DIGEST_MISMATCH = 'MANIFEST_DIGEST_MISMATCH';
    public const PAYLOAD_MANIFEST_MISMATCH = 'PAYLOAD_MANIFEST_MISMATCH';
    public const PAYLOAD_DIGEST_MISMATCH = 'PAYLOAD_DIGEST_MISMATCH';
    public const PAYLOAD_SIZE_MISMATCH = 'PAYLOAD_SIZE_MISMATCH';
    public const UNSUPPORTED_LEGACY_PACKAGE = 'UNSUPPORTED_LEGACY_PACKAGE';
    public const PACKAGE_TOO_LARGE = 'PACKAGE_TOO_LARGE';
    public const ANTI_ROLLBACK = 'ANTI_ROLLBACK';

    public function __construct(
        private readonly string $category,
        string $message,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function category(): string
    {
        return $this->category;
    }
}
