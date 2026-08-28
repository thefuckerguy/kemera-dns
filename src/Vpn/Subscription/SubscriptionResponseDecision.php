<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Vpn\Subscription;

final class SubscriptionResponseDecision
{
    /** @param array<string,string> $headers @param array<string,mixed>|null $template */
    public function __construct(
        public readonly string $format = 'legacy',
        public readonly ?string $templateKey = null,
        public readonly ?int $templateVersion = null,
        public readonly ?array $template = null,
        public readonly array $headers = [],
        public readonly int $status = 200,
        public readonly ?string $redirectDestination = null,
        public readonly ?string $ruleId = null,
        public readonly ?string $ruleKey = null,
    ) {
    }
}
