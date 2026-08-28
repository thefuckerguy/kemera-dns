<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Vpn;

use RuntimeException;

final class SubscriptionAccessException extends RuntimeException
{
    public const DEVICE_LIMIT = 'device_limit';
    public const HWID_MISSING = 'hwid_missing';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
