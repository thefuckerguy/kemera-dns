<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Vpn\Subscription;

interface SubscriptionGenerator
{
    /** @param array<string,mixed> $template */
    public function generate(NormalizedSubscription $subscription, array $template): string;
}
