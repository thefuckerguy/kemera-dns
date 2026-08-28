<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Vpn\Subscription;

final class NormalizedEndpoint
{
    /** @param list<string> $alpn */
    public function __construct(
        public readonly string $protocol,
        public readonly string $name,
        public readonly string $server,
        public readonly int $port,
        public readonly ?string $userId = null,
        public readonly ?string $password = null,
        public readonly string $encryption = 'none',
        public readonly int $alterId = 0,
        public readonly string $flow = '',
        public readonly string $network = 'tcp',
        public readonly string $security = 'none',
        public readonly string $serverName = '',
        public readonly string $fingerprint = '',
        public readonly string $publicKey = '',
        public readonly string $shortId = '',
        public readonly string $path = '',
        public readonly string $host = '',
        public readonly string $serviceName = '',
        public readonly array $alpn = [],
        public readonly bool $allowInsecure = false,
    ) {
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'protocol' => $this->protocol,
            'name' => $this->name,
            'server' => $this->server,
            'port' => $this->port,
            'user_id' => $this->userId,
            'password' => $this->password,
            'encryption' => $this->encryption,
            'alter_id' => $this->alterId,
            'flow' => $this->flow,
            'network' => $this->network,
            'security' => $this->security,
            'server_name' => $this->serverName,
            'fingerprint' => $this->fingerprint,
            'public_key' => $this->publicKey,
            'short_id' => $this->shortId,
            'path' => $this->path,
            'host' => $this->host,
            'service_name' => $this->serviceName,
            'alpn' => $this->alpn,
            'allow_insecure' => $this->allowInsecure,
        ];
    }
}
