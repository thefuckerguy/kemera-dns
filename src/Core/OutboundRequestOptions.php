<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Core;

final class OutboundRequestOptions
{
    /**
     * @param list<string>|null $allowedSchemes
     * @param list<int>|null $allowedPorts
     */
    public function __construct(
        public readonly bool $verifyTls = true,
        public readonly ?string $caFile = null,
        public readonly int $timeout = 20,
        public readonly int $maxResponseBytes = 2097152,
        public readonly int $maxRedirects = 0,
        public readonly ?string $credentialAuthority = null,
        public readonly ?array $allowedSchemes = null,
        public readonly ?array $allowedPorts = null,
    ) {
    }
}
