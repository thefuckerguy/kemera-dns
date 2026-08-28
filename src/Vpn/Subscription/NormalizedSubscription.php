<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Vpn\Subscription;

final class NormalizedSubscription
{
    /** @param list<NormalizedEndpoint> $endpoints */
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly string $expiresAt,
        public readonly int $trafficBytes,
        public readonly array $endpoints,
    ) {
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'expires_at' => $this->expiresAt,
            'traffic_bytes' => $this->trafficBytes,
            'endpoints' => array_map(static fn (NormalizedEndpoint $endpoint): array => $endpoint->toArray(), $this->endpoints),
        ];
    }
}
