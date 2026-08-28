<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Core;

final class PreparedOutboundUrl
{
    /** @param list<string> $resolvedIps */
    public function __construct(
        public readonly string $url,
        public readonly string $scheme,
        public readonly string $host,
        public readonly int $port,
        public readonly string $authority,
        public readonly array $resolvedIps,
        public readonly string $pinnedIp,
        public readonly ?string $caFile,
    ) {
    }

    /** @return list<string> */
    public function curlResolveEntries(): array
    {
        if (filter_var($this->host, FILTER_VALIDATE_IP) !== false) {
            return [];
        }
        $ip = str_contains($this->pinnedIp, ':') ? '[' . $this->pinnedIp . ']' : $this->pinnedIp;
        return [$this->host . ':' . $this->port . ':' . $ip];
    }
}
