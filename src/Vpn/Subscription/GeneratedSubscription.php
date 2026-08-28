<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Vpn\Subscription;

final class GeneratedSubscription
{
    public function __construct(
        public readonly string $format,
        public readonly string $body,
        public readonly string $contentType,
        public readonly string $filename,
        public readonly ?string $templateKey = null,
        public readonly ?int $templateVersion = null,
    ) {
    }
}
